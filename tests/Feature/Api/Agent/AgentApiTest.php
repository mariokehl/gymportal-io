<?php

namespace Tests\Feature\Api\Agent;

use App\Events\ContractCancelled;
use App\Mail\CancellationConfirmationMail;
use App\Mail\PauseConfirmationMail;
use App\Models\Addon;
use App\Models\AgentApiLog;
use App\Models\CheckIn;
use App\Models\EmailTemplate;
use App\Models\Gym;
use App\Models\GymApiClient;
use App\Models\GymLegalUrl;
use App\Models\GymScanner;
use App\Models\Member;
use App\Models\MemberAccessConfig;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipPlanDiscountPhase;
use App\Models\PaymentMethod;
use App\Models\ScannerAccessLog;
use App\Models\User;
use App\Notifications\AgentWriteLimitReachedNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The Agent API lets an automation act for one gym. These tests pin down the
 * three promises it makes: the tenant comes from the token, a token can only do
 * what its abilities say, and a write changes nothing until it is confirmed.
 */
class AgentApiTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private Gym $otherGym;

    private MembershipPlan $plan;

    private Member $member;

    private Membership $membership;

    private Member $stranger;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Event::fake([ContractCancelled::class]);

        $this->gym = Gym::factory()->create();
        $this->otherGym = Gym::factory()->create();

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Flex 12',
            'price' => 29.90,
            'commitment_months' => 12,
            'cancellation_period' => 1,
            'cancellation_period_unit' => 'months',
        ]);

        $this->member = Member::factory()->create([
            'gym_id' => $this->gym->id,
            'status' => 'active',
            'email' => 'mia@example.org',
            'phone' => '0171 2345678',
            'member_number' => 'M-1001',
        ]);

        $this->membership = Membership::factory()->create([
            'member_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => now()->subMonths(2)->toDateString(),
            'status' => 'active',
        ]);

        MemberAccessConfig::create(['member_id' => $this->member->id, 'qr_code_enabled' => true]);

        $this->stranger = Member::factory()->create([
            'gym_id' => $this->otherGym->id,
            'status' => 'active',
            'email' => 'fremd@example.org',
        ]);

        $this->token = $this->issue(GymApiClient::ABILITIES);
    }

    private function issue(array $abilities, ?Gym $gym = null): string
    {
        return GymApiClient::issue($gym ?? $this->gym, 'Testagent', 'Tests', $abilities)[1];
    }

    private function agent(?string $token = null): static
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.($token ?? $this->token),
            'Accept' => 'application/json',
        ]);
    }

    private function url(string $path): string
    {
        return '/api/v1/agent/'.ltrim($path, '/');
    }

    // --- authentication -------------------------------------------------

    #[Test]
    public function it_rejects_requests_without_or_with_an_unknown_token(): void
    {
        $this->getJson($this->url('health'))->assertStatus(401);
        $this->agent('gpa_'.str_repeat('x', 48))->getJson($this->url('health'))->assertStatus(401);
        $this->agent('not-even-the-prefix')->getJson($this->url('health'))->assertStatus(401);
    }

    #[Test]
    public function it_rejects_revoked_and_expired_tokens(): void
    {
        [$revoked, $revokedToken] = GymApiClient::issue($this->gym, 'Alt', 'Tests', ['plans.read']);
        $revoked->revoke();

        [, $expiredToken] = GymApiClient::issue($this->gym, 'Abgelaufen', 'Tests', ['plans.read'], now()->subDay());

        $this->agent($revokedToken)->getJson($this->url('plans'))->assertStatus(401);
        $this->agent($expiredToken)->getJson($this->url('plans'))->assertStatus(401);
    }

    #[Test]
    public function the_token_is_stored_hashed_only(): void
    {
        $client = GymApiClient::where('gym_id', $this->gym->id)->first();

        $this->assertSame(hash('sha256', $this->token), $client->token_hash);
        $this->assertStringNotContainsString($this->token, json_encode($client->getAttributes()));
    }

    #[Test]
    public function a_token_without_the_ability_gets_403_and_changes_nothing(): void
    {
        $readOnly = $this->issue(GymApiClient::READ_ABILITIES);

        $this->agent($readOnly)
            ->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true])
            ->assertStatus(403)
            ->assertJsonPath('error.required_ability', 'contracts.write');

        $this->assertNull($this->membership->fresh()->cancellation_date);

        $plansOnly = $this->issue(['plans.read']);
        $this->agent($plansOnly)->getJson($this->url('members'))->assertStatus(403);
        $this->agent($plansOnly)->getJson($this->url('plans'))->assertOk();
    }

    #[Test]
    public function a_gym_without_access_or_removed_ends_the_token(): void
    {
        $this->agent()->getJson($this->url('health'))->assertOk();

        $this->gym->update(['subscription_status' => 'inactive', 'subscription_ends_at' => null, 'trial_ends_at' => now()->subDay()]);
        $this->agent()->getJson($this->url('health'))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'gym_without_access');

        $this->gym->delete();
        $this->agent()->getJson($this->url('health'))->assertStatus(401);
    }

    #[Test]
    public function issuing_refuses_unknown_abilities_and_an_empty_purpose(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GymApiClient::issue($this->gym, 'X', 'Tests', ['members.delete']);
    }

    // --- tenancy --------------------------------------------------------

    #[Test]
    public function a_member_of_another_gym_does_not_exist_for_this_token(): void
    {
        $id = $this->stranger->id;

        $this->agent()->getJson($this->url("members/{$id}"))->assertStatus(404);
        $this->agent()->getJson($this->url("members/{$id}/contract"))->assertStatus(404);
        $this->agent()->getJson($this->url("members/{$id}/access"))->assertStatus(404);
        $this->agent()->getJson($this->url("members/{$id}/payments"))->assertStatus(404);
        $this->agent()->patchJson($this->url("members/{$id}"), ['phone' => '030 123456', 'confirm' => true])->assertStatus(404);
        $this->agent()->postJson($this->url("members/{$id}/contract/cancellation"), ['confirm' => true])->assertStatus(404);

        $this->agent()->getJson($this->url('members/lookup?email=fremd@example.org'))
            ->assertOk()->assertJsonPath('data.match', 'none');

        $list = $this->agent()->getJson($this->url('members'))->assertOk()->json('data.members');
        $this->assertSame([$this->member->id], array_column($list, 'id'));
    }

    #[Test]
    public function plans_of_another_gym_are_not_listed(): void
    {
        MembershipPlan::factory()->create(['gym_id' => $this->otherGym->id, 'name' => 'Fremdtarif']);

        $names = array_column($this->agent()->getJson($this->url('plans'))->assertOk()->json('data.plans'), 'name');

        $this->assertSame(['Flex 12'], $names);
    }

    #[Test]
    public function plans_carry_current_promotional_phases_and_active_add_ons(): void
    {
        $old = MembershipPlanDiscountPhase::create(['membership_plan_id' => $this->plan->id, 'sort_order' => 0, 'duration_months' => 1, 'price' => 0, 'original_price' => 29.90]);
        $old->delete();
        MembershipPlanDiscountPhase::create(['membership_plan_id' => $this->plan->id, 'sort_order' => 1, 'duration_months' => 6, 'price' => 24.95, 'original_price' => 29.90]);
        MembershipPlanDiscountPhase::create(['membership_plan_id' => $this->plan->id, 'sort_order' => 0, 'duration_months' => 2, 'price' => 19.95, 'original_price' => 29.90]);

        $drinks = Addon::factory()->create(['gym_id' => $this->gym->id, 'name' => 'Getränke-Flatrate', 'price' => 9.90, 'sort_order' => 2]);
        $towel = Addon::factory()->create(['gym_id' => $this->gym->id, 'name' => 'Handtuch', 'price' => 3.00, 'sort_order' => 1]);
        $retired = Addon::factory()->create(['gym_id' => $this->gym->id, 'name' => 'Solarium', 'is_active' => false]);
        $this->plan->addons()->attach($drinks->id, ['mode' => 'optional']);
        $this->plan->addons()->attach($towel->id, ['mode' => 'included']);
        $this->plan->addons()->attach($retired->id, ['mode' => 'optional']);

        $plan = $this->agent($this->issue(['plans.read']))->getJson($this->url('plans'))->assertOk()->json('data.plans.0');

        // Only the current phases, in the order they run from contract start.
        $this->assertSame([[2, 19.95], [6, 24.95]], array_map(fn ($p) => [$p['duration_months'], $p['price']], $plan['discount_phases']));
        $this->assertEquals(29.90, $plan['discount_phases'][0]['original_price']);

        // Inactive add-ons are not offered; an included one costs the member nothing.
        $this->assertSame(['Handtuch', 'Getränke-Flatrate'], array_column($plan['addons'], 'name'));
        $this->assertSame(['included', 'optional'], array_column($plan['addons'], 'mode'));
        $this->assertEquals(0.0, $plan['addons'][0]['price']);
        $this->assertEquals(3.00, $plan['addons'][0]['list_price']);
        $this->assertEquals(9.90, $plan['addons'][1]['price']);
    }

    #[Test]
    public function settings_name_accepted_payment_methods_and_legal_links_of_this_gym_only(): void
    {
        $config = PaymentMethod::getDefaultConfig();
        $config['sepa_direct_debit']['enabled'] = true;
        $config['cash']['enabled'] = false;
        $config['banktransfer']['enabled'] = true;
        $this->gym->update(['payment_methods_config' => $config]);

        GymLegalUrl::create(['gym_id' => $this->gym->id, 'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS, 'url' => 'https://studio.example/agb']);
        GymLegalUrl::create(['gym_id' => $this->gym->id, 'type' => GymLegalUrl::TYPE_PRIVACY_POLICY, 'url' => 'https://studio.example/datenschutz']);
        GymLegalUrl::create(['gym_id' => $this->otherGym->id, 'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS, 'url' => 'https://fremd.example/agb']);

        $data = $this->agent($this->issue(['plans.read']))->getJson($this->url('settings'))->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['banktransfer', 'sepa_direct_debit'], array_column($data['payment_methods'], 'key'));
        $sepa = collect($data['payment_methods'])->firstWhere('key', 'sepa_direct_debit');
        $this->assertTrue($sepa['requires_mandate']);
        $this->assertSame(['key', 'name', 'via', 'requires_mandate'], array_keys($sepa));

        $this->assertSame(
            ['privacy_policy' => 'https://studio.example/datenschutz', 'terms_and_conditions' => 'https://studio.example/agb'],
            array_column($data['legal_urls'], 'url', 'type')
        );
        $this->assertSame('Allgemeine Geschäftsbedingungen', collect($data['legal_urls'])->firstWhere('type', 'terms_and_conditions')['label']);

        // Members are not part of it, and a token without plans.read gets nothing.
        $this->assertStringNotContainsString('@example.org', json_encode($data));
        $this->agent($this->issue(['stats.read']))->getJson($this->url('settings'))->assertStatus(403);
    }

    // --- reading --------------------------------------------------------

    #[Test]
    public function health_names_the_gym_and_the_abilities(): void
    {
        $this->agent()->getJson($this->url('health'))
            ->assertOk()
            ->assertJsonPath('data.gym.id', $this->gym->id)
            ->assertJsonPath('data.client.name', 'Testagent');
    }

    #[Test]
    public function health_says_until_when_the_gym_has_access(): void
    {
        $trialEnd = now()->addDays(10)->startOfSecond();
        $this->gym->update(['subscription_status' => 'inactive', 'subscription_ends_at' => null, 'trial_ends_at' => $trialEnd]);

        $this->agent()->getJson($this->url('health'))
            ->assertOk()
            ->assertJsonPath('data.access.in_trial', true)
            ->assertJsonPath('data.access.trial_ends_at', $trialEnd->toIso8601String())
            ->assertJsonPath('data.access.subscription_active', false)
            ->assertJsonPath('data.access.subscription_ends_at', null);

        $subscriptionEnd = now()->addMonth()->startOfSecond();
        $this->gym->update(['subscription_status' => 'active', 'subscription_ends_at' => $subscriptionEnd, 'trial_ends_at' => now()->subDay()]);

        $this->agent()->getJson($this->url('health'))
            ->assertOk()
            ->assertJsonPath('data.access.in_trial', false)
            ->assertJsonPath('data.access.subscription_active', true)
            ->assertJsonPath('data.access.subscription_ends_at', $subscriptionEnd->toIso8601String());
    }

    #[Test]
    public function lookup_finds_a_member_by_email_number_and_phone(): void
    {
        $this->agent()->getJson($this->url('members/lookup?email=MIA@example.org'))
            ->assertOk()->assertJsonPath('data.match', 'unique')
            ->assertJsonPath('data.members.0.id', $this->member->id);

        $this->agent()->getJson($this->url('members/lookup?member_number=M-1001'))
            ->assertOk()->assertJsonPath('data.match', 'unique');

        $this->agent()->getJson($this->url('members/lookup?phone='.urlencode('+49 171 2345678')))
            ->assertOk()->assertJsonPath('data.match', 'unique');

        $this->agent()->getJson($this->url('members/lookup?email=niemand@example.org'))
            ->assertOk()->assertJsonPath('data.match', 'none');

        $this->agent()->getJson($this->url('members/lookup'))->assertStatus(422);
    }

    #[Test]
    public function lookup_by_phone_finds_every_member_not_only_the_first_results(): void
    {
        // More members than any page size, each with its own number. Without an
        // ORDER BY a database returns some subset first, so every one is looked up.
        $members = Member::factory()->count(30)
            ->sequence(fn ($sequence) => ['phone' => sprintf('0170 %07d', $sequence->index + 1)])
            ->create(['gym_id' => $this->gym->id]);

        foreach ($members as $member) {
            $this->agent()->getJson($this->url('members/lookup?phone='.urlencode('+49 170 '.substr($member->phone, 5))))
                ->assertOk()
                ->assertJsonPath('data.match', 'unique')
                ->assertJsonPath('data.members.0.id', $member->id);
        }

        $this->assertSame($members->last()->id, AgentApiLog::latest('id')->first()->member_id);
    }

    #[Test]
    public function a_foreign_number_does_not_match_a_german_area_code(): void
    {
        Member::factory()->create(['gym_id' => $this->gym->id, 'phone' => '04366 4123456']);

        foreach (['0043 664 123456', '+43 664 123456'] as $phone) {
            $this->agent()->getJson($this->url('members/lookup?phone='.urlencode($phone)))
                ->assertOk()
                ->assertJsonPath('data.match', 'none');
        }

        $this->agent()->getJson($this->url('members/lookup?phone='.urlencode('0049 4366 4123456')))
            ->assertOk()
            ->assertJsonPath('data.match', 'unique');
    }

    #[Test]
    public function the_contract_carries_the_dates_the_portal_itself_computes(): void
    {
        $data = $this->agent()->getJson($this->url("members/{$this->member->id}/contract"))
            ->assertOk()->json('data');

        $fresh = $this->membership->fresh();

        $this->assertSame($this->membership->id, $data['active_membership']['id']);
        $this->assertSame('Flex 12', $data['active_membership']['plan']['name']);
        $this->assertSame(12, $data['active_membership']['plan']['commitment_months']);
        $this->assertFalse($data['active_membership']['cancellation']['is_cancelled']);
        $this->assertNotNull($data['active_membership']['cancellation']['next_possible_date']);
        $this->assertSame(
            $fresh->nextPossibleCancellationDate(),
            $data['active_membership']['cancellation']['next_possible_date'],
        );
    }

    #[Test]
    public function access_explains_why_a_member_cannot_get_in(): void
    {
        $this->agent()->getJson($this->url("members/{$this->member->id}/access"))
            ->assertOk()->assertJsonPath('data.should_have_access', true);

        $this->member->update(['status' => 'inactive']);
        $this->membership->update(['status' => 'expired']);

        $data = $this->agent()->getJson($this->url("members/{$this->member->id}/access"))->assertOk()->json('data');

        $this->assertFalse($data['should_have_access']);
        $this->assertEqualsCanonicalizing(
            ['member_not_active', 'no_active_membership'],
            array_column($data['blockers'], 'code'),
        );
    }

    #[Test]
    public function access_follows_the_scanner_for_guests_future_starts_and_a_missing_configuration(): void
    {
        $access = fn (Member $member) => $this->agent()->getJson($this->url("members/{$member->id}/access"))->assertOk()->json('data');

        // Without a configuration the QR code is on by default.
        MemberAccessConfig::where('member_id', $this->member->id)->delete();
        $data = $access($this->member);
        $this->assertTrue($data['should_have_access']);
        $this->assertSame([], $data['blockers']);

        // A contract that has not started: the scanner refuses it until then.
        $start = now()->addMonth()->toDateString();
        $this->membership->update(['start_date' => $start]);
        $data = $access($this->member);
        $this->assertSame(['membership_not_started'], array_column($data['blockers'], 'code'));
        $this->assertStringContainsString($start, $data['blockers'][0]['detail']);

        // A guest has status "extern" and no contract, and still gets in at the door.
        $guest = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'extern', 'guest_access' => true]);
        $data = $access($guest);
        $this->assertTrue($data['should_have_access']);
        $this->assertTrue($data['member']['guest_access']);
        $this->assertNotSame([], $data['notes']);

        // With both media switched off nobody gets in.
        MemberAccessConfig::updateOrCreate(['member_id' => $guest->id], ['qr_code_enabled' => false, 'nfc_enabled' => false]);
        $this->assertSame(['no_access_medium_enabled'], array_column($access($guest)['blockers'], 'code'));
    }

    #[Test]
    public function access_attempts_carry_the_reason_the_portal_stored(): void
    {
        $sibling = Gym::factory()->create();
        GymScanner::forceCreate(['gym_id' => $this->gym->id, 'device_number' => '0815', 'device_name' => 'Eingang', 'api_token' => Str::random(40)]);
        // Same device number at another gym: the name must not leak across.
        GymScanner::forceCreate(['gym_id' => $this->otherGym->id, 'device_number' => '0815', 'device_name' => 'Fremdgerät', 'api_token' => Str::random(40)]);

        $log = fn (array $attributes) => ScannerAccessLog::create($attributes + [
            'device_number' => '0815',
            'scan_type' => 'qr_code',
            'metadata' => ['nfc_card_id' => '04A1B2C3'],
        ]);
        $mine = ['member_id' => (string) $this->member->id, 'home_gym_id' => $this->gym->id];

        $log(['gym_id' => $this->gym->id, 'access_granted' => true] + $mine);
        $log(['gym_id' => $this->gym->id, 'access_granted' => false, 'denial_reason' => 'Keine aktive Mitgliedschaft'] + $mine);
        // The same member id scanned in an unrelated studio carries no home location.
        $log(['gym_id' => $this->otherGym->id, 'member_id' => (string) $this->member->id, 'home_gym_id' => null, 'access_granted' => false, 'denial_reason' => 'Mitglied nicht gefunden']);
        $log(['gym_id' => $this->gym->id, 'member_id' => (string) $this->stranger->id, 'home_gym_id' => $this->otherGym->id, 'access_granted' => false, 'denial_reason' => 'Standort nicht freigegeben']);
        // Newest: refused at a sibling location because the contract does not cover it.
        $log(['gym_id' => $sibling->id, 'access_granted' => false, 'denial_reason' => 'Vertrag „Flex 12“ gilt nicht für diesen Standort.', 'metadata' => ['denial_kind' => 'contract']] + $mine);

        $response = $this->agent()->getJson($this->url("members/{$this->member->id}/access"))->assertOk();
        $data = $response->json('data');

        // The rules at home still hold; the refusal happened at the other location.
        $this->assertTrue($data['should_have_access']);
        $this->assertSame('Vertrag „Flex 12“ gilt nicht für diesen Standort.', $data['last_denied_attempt']['reason']);
        $this->assertSame('contract', $data['last_denied_attempt']['denial_kind']);
        $this->assertSame(['gym_id' => $sibling->id, 'name' => $sibling->name, 'own' => false], $data['last_denied_attempt']['location']);
        $this->assertSame('Scanner #0815', $data['last_denied_attempt']['device']);
        $this->assertSame([false, false, true], array_column($data['recent_attempts'], 'granted'));
        $this->assertSame('Eingang', $data['recent_attempts'][1]['device']);
        $this->assertNull($data['recent_attempts'][2]['reason']);

        $attempts = $this->agent()->getJson($this->url("members/{$this->member->id}/access-attempts?result=denied"))->assertOk();
        $this->assertSame(3, $attempts->json('data.total'));
        $this->assertSame(2, $attempts->json('data.denied'));
        $this->assertSame(
            ['Vertrag „Flex 12“ gilt nicht für diesen Standort.', 'Keine aktive Mitgliedschaft'],
            array_column($attempts->json('data.attempts'), 'reason'),
        );
        $this->assertSame([true], array_column(
            $this->agent()->getJson($this->url("members/{$this->member->id}/access-attempts?result=granted"))->assertOk()->json('data.attempts'),
            'granted',
        ));

        // Neither request data from the log nor entries of other members or studios.
        foreach ([$response->getContent(), $attempts->getContent()] as $json) {
            $this->assertStringNotContainsString('04A1B2C3', $json);
            $this->assertStringNotContainsString('"ip"', $json);
            $this->assertStringNotContainsString('user_agent', $json);
            $this->assertStringNotContainsString('Mitglied nicht gefunden', $json);
            $this->assertStringNotContainsString('Standort nicht freigegeben', $json);
            $this->assertStringNotContainsString('Fremdger', $json);
        }

        $this->agent()->getJson($this->url("members/{$this->stranger->id}/access-attempts"))->assertNotFound();
        $this->agent()->getJson($this->url("members/{$this->member->id}/access-attempts?result=maybe"))->assertStatus(422);
        $this->agent($this->issue(['members.read']))->getJson($this->url("members/{$this->member->id}/access-attempts"))->assertForbidden();

        // A denial older than the latest scans is still the one reported.
        foreach (range(1, 6) as $ignored) {
            $log(['gym_id' => $this->gym->id, 'access_granted' => true] + $mine);
        }
        $data = $this->agent()->getJson($this->url("members/{$this->member->id}/access"))->assertOk()->json('data');
        $this->assertSame([true, true, true, true, true], array_column($data['recent_attempts'], 'granted'));
        $this->assertSame('contract', $data['last_denied_attempt']['denial_kind']);
    }

    #[Test]
    public function occupancy_gives_no_recommendation_without_enough_visits(): void
    {
        CheckIn::factory()->count(3)->create(['gym_id' => $this->gym->id, 'member_id' => $this->member->id, 'check_in_time' => now()->subDay()]);
        CheckIn::factory()->count(5)->create(['gym_id' => $this->otherGym->id, 'member_id' => $this->stranger->id, 'check_in_time' => now()->subDay()]);

        $this->agent()->getJson($this->url('occupancy'))
            ->assertOk()
            ->assertJsonPath('data.visits', 3)
            ->assertJsonPath('data.data_quality', 'insufficient_data')
            ->assertJsonPath('data.quietest_hour_by_weekday', null);
    }

    #[Test]
    public function inactive_members_lists_who_has_not_shown_up(): void
    {
        $regular = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);
        Membership::factory()->create(['member_id' => $regular->id, 'membership_plan_id' => $this->plan->id]);
        CheckIn::factory()->create(['gym_id' => $this->gym->id, 'member_id' => $regular->id, 'check_in_time' => now()->subDays(2)]);
        CheckIn::factory()->create(['gym_id' => $this->gym->id, 'member_id' => $this->member->id, 'check_in_time' => now()->subDays(45)]);

        $data = $this->agent()->getJson($this->url('insights/inactive-members?days=30'))->assertOk()->json('data');

        $this->assertSame([$this->member->id], array_column($data['members'], 'id'));
        $this->assertSame(45, $data['members'][0]['days_since_last_visit']);
    }

    #[Test]
    public function stats_hide_money_without_the_payments_ability(): void
    {
        $this->agent()->getJson($this->url('stats'))->assertOk()->assertJsonStructure(['data' => ['main_stats', 'financial_stats']]);

        $full = json_encode($this->agent()->getJson($this->url('stats'))->json('data'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('revenue', $full);

        $noMoney = $this->issue(['stats.read']);
        $data = $this->agent($noMoney)->getJson($this->url('stats'))->assertOk()->json('data');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);

        $this->assertArrayNotHasKey('financial_stats', $data);
        $this->assertStringNotContainsString('revenue', $json);
        // The only amounts left are the list prices of the plans, which plans.read shows anyway.
        $this->assertSame(count($data['plan_stats']), substr_count($json, '€'));
        $this->assertNotEmpty($data['main_stats']);
    }

    #[Test]
    public function during_a_free_period_the_contract_is_the_paid_membership(): void
    {
        $freePlan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_free_trial_plan' => true]);
        $member = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);
        $free = Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => $freePlan->id,
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
        $paid = Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => now()->addDays(11)->toDateString(),
            'status' => 'active',
            'linked_free_membership_id' => $free->id,
        ]);

        $data = $this->agent()->getJson($this->url("members/{$member->id}/contract"))->assertOk()->json('data');

        $this->assertSame($free->id, $data['active_membership']['id']);
        $this->assertSame($paid->id, $data['contract_membership']['id']);
    }

    // --- writing --------------------------------------------------------

    #[Test]
    public function a_cancellation_is_only_a_preview_until_confirmed(): void
    {
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['reason' => 'move'])
            ->assertOk()
            ->assertJsonPath('data.preview', true)
            ->assertJsonPath('data.cancellation.effective_date', $expected);

        $this->assertNull($this->membership->fresh()->cancellation_date);
        Event::assertNotDispatched(ContractCancelled::class);

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['reason' => 'move', 'confirm' => true, 'expected_effective_date' => $expected])
            ->assertOk()
            ->assertJsonPath('data.preview', false)
            ->assertJsonPath('data.membership.cancellation.is_cancelled', true)
            ->assertJsonPath('data.membership.cancellation.effective_date', $expected);

        $fresh = $this->membership->fresh();
        $this->assertSame($expected, substr((string) $fresh->getRawOriginal('cancellation_date'), 0, 10));
        $this->assertNotNull($fresh->cancellation_received_at);
        $this->assertStringContainsString('Umzug', $fresh->cancellation_reason);
        Event::assertDispatched(ContractCancelled::class, 1);

        // A second cancellation must not move the date or the receipt.
        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'already_cancelled');
    }

    #[Test]
    public function a_cancellation_cannot_be_revoked_through_the_agent_api(): void
    {
        // Revoking keeps the member bound and the direct debits running. It is
        // the declaration of the member and stays with the staff in the portal.
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();
        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true, 'expected_effective_date' => $expected])->assertOk();

        $this->agent()->deleteJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true])
            ->assertStatus(405);

        $fresh = $this->membership->fresh();
        $this->assertSame($expected, substr((string) $fresh->getRawOriginal('cancellation_date'), 0, 10));
        $this->assertNotNull($fresh->cancellation_received_at);
    }

    #[Test]
    public function pause_and_resume_follow_the_portal_rules(): void
    {
        $body = ['start_date' => today()->toDateString(), 'end_date' => today()->addWeeks(4)->toDateString()];

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/pause"), $body)
            ->assertOk()->assertJsonPath('data.preview', true);
        $this->assertSame('active', $this->membership->fresh()->status);

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/pause"), $body + ['confirm' => true])
            ->assertOk()->assertJsonPath('data.membership.pause.is_paused', true);
        $this->assertSame('paused', $this->membership->fresh()->status);

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/pause"), ['start_date' => '2020-01-01', 'end_date' => '2020-02-01'])
            ->assertStatus(422);

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/resume"), ['confirm' => true])
            ->assertOk()->assertJsonPath('data.membership.status', 'active');
        $this->assertSame('active', $this->membership->fresh()->status);
    }

    #[Test]
    public function a_second_pause_or_a_pause_of_a_cancelled_contract_is_a_conflict(): void
    {
        $this->membership->update(['end_date' => today()->addMonths(10)->toDateString()]);
        $url = $this->url("members/{$this->member->id}/contract/pause");
        $body = ['start_date' => today()->addWeek()->toDateString(), 'end_date' => today()->addWeek()->addMonth()->toDateString()];

        $newEnd = $this->agent()->postJson($url, $body)->assertOk()->json('data.pause.contract_end_date.to');
        $this->agent()->postJson($url, $body + ['confirm' => true, 'expected_end_date' => $newEnd])->assertOk();

        $endOf = fn (Membership $m) => substr((string) $m->fresh()->getRawOriginal('end_date'), 0, 10);
        $this->assertSame($newEnd, $endOf($this->membership));
        $this->assertSame('active', $this->membership->fresh()->status);

        // A retry of the same confirmation must not extend the contract twice.
        $this->agent()->postJson($url, $body + ['confirm' => true, 'expected_end_date' => $newEnd])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'pause_already_scheduled')
            ->assertJsonPath('error.pause.start_date', $body['start_date']);
        $this->assertSame($newEnd, $endOf($this->membership));

        $cancelled = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);
        $contract = Membership::factory()->create([
            'member_id' => $cancelled->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => today()->addMonths(2)->toDateString(),
            'cancellation_date' => today()->addMonths(2)->toDateString(),
            'status' => 'active',
        ]);

        $this->agent()->postJson($this->url("members/{$cancelled->id}/contract/pause"), $body + ['confirm' => true])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'cancellation_pending');
        $this->assertSame(today()->addMonths(2)->toDateString(), $endOf($contract));
        $this->assertNull($contract->fresh()->pause_start_date);
    }

    #[Test]
    public function an_agent_pause_is_capped_and_bound_to_the_preview(): void
    {
        $this->membership->update(['end_date' => today()->addMonths(10)->toDateString()]);
        $url = $this->url("members/{$this->member->id}/contract/pause");
        $start = today()->addDay();

        $this->agent()->postJson($url, ['start_date' => $start->toDateString(), 'end_date' => '2099-12-31', 'confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'pause_too_long')
            ->assertJsonPath('error.max_months', 3);

        $body = ['start_date' => $start->toDateString(), 'end_date' => $start->copy()->addMonths(3)->toDateString()];
        $newEnd = $this->agent()->postJson($url, $body)->assertOk()->json('data.pause.contract_end_date.to');
        $this->assertSame(today()->addMonths(10)->toDateString(), $this->agent()->postJson($url, $body)->json('data.pause.contract_end_date.from'));

        $this->agent()->postJson($url, $body + ['confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'expected_end_date_required');

        $this->agent()->postJson($url, $body + ['confirm' => true, 'expected_end_date' => today()->addMonths(10)->toDateString()])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'end_date_changed')
            ->assertJsonPath('error.pause.contract_end_date.to', $newEnd);

        $this->assertNull($this->membership->fresh()->pause_start_date);
        $this->assertSame(today()->addMonths(10)->toDateString(), substr((string) $this->membership->fresh()->getRawOriginal('end_date'), 0, 10));

        $this->agent()->postJson($url, $body + ['confirm' => true, 'expected_end_date' => $newEnd])->assertOk();
        $this->assertSame($newEnd, substr((string) $this->membership->fresh()->getRawOriginal('end_date'), 0, 10));
    }

    #[Test]
    public function the_member_is_always_told_about_a_cancellation_or_a_pause(): void
    {
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();
        $cancel = $this->url("members/{$this->member->id}/contract/cancellation");

        $this->agent()->postJson($cancel, ['reason' => 'move'])->assertOk()->assertJsonPath('data.cancellation.confirmation_mail', true);
        Mail::assertNothingSent();

        $this->agent()->postJson($cancel, ['confirm' => true, 'expected_effective_date' => $expected, 'send_confirmation' => false])->assertOk();
        Mail::assertSent(CancellationConfirmationMail::class, fn ($mail) => $mail->member->is($this->member));

        $other = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active', 'first_name' => 'Lea']);
        $contract = Membership::factory()->create([
            'member_id' => $other->id,
            'membership_plan_id' => $this->plan->id,
            'status' => 'active',
            'end_date' => today()->addMonths(6)->toDateString(),
        ]);
        $pause = $this->url("members/{$other->id}/contract/pause");
        $body = ['start_date' => today()->addDay()->toDateString(), 'end_date' => today()->addDay()->addMonth()->toDateString()];

        $newEnd = $this->agent()->postJson($pause, $body)->assertOk()->json('data.pause.contract_end_date.to');
        Mail::assertNotSent(PauseConfirmationMail::class);

        $this->agent()->postJson($pause, $body + ['confirm' => true, 'expected_end_date' => $newEnd])->assertOk();
        Mail::assertSent(PauseConfirmationMail::class, function (PauseConfirmationMail $mail) use ($contract, $newEnd) {
            $html = $mail->render();

            return $mail->membership->is($contract)
                && str_contains($html, 'Hallo Lea')
                && str_contains($html, today()->addDay()->format('d.m.Y'))
                && str_contains($html, Carbon::parse($newEnd)->format('d.m.Y'));
        });
    }

    #[Test]
    public function the_pause_mail_follows_the_gyms_own_template(): void
    {
        EmailTemplate::create([
            'gym_id' => $this->gym->id,
            'name' => 'Pause',
            'type' => 'pause',
            'subject' => 'Pause für [Vorname]',
            'body' => '<p>[Pausenbeginn] bis [Pausenende], Vertrag [Tarif-Name] bis [Vertragsende]</p>',
            'is_active' => true,
            'is_default' => true,
        ]);
        $this->membership->update([
            'pause_start_date' => '2027-02-01',
            'pause_end_date' => '2027-03-01',
            'end_date' => '2027-12-31',
        ]);

        $mail = new PauseConfirmationMail($this->member, $this->membership->fresh(), $this->gym);

        $this->assertSame('Pause für '.$this->member->first_name, $mail->envelope()->subject);
        $this->assertStringContainsString('01.02.2027 bis 01.03.2027, Vertrag Flex 12 bis 31.12.2027', $mail->render());
        $this->assertArrayHasKey('pause', EmailTemplate::TYPES);
    }

    #[Test]
    public function contact_data_changes_are_previewed_then_stored(): void
    {
        $url = $this->url("members/{$this->member->id}");

        $this->agent()->patchJson($url, ['city' => 'Potsdam', 'postal_code' => '14467'])
            ->assertOk()->assertJsonPath('data.preview', true)->assertJsonPath('data.changes.city.to', 'Potsdam');
        $this->assertNotSame('Potsdam', $this->member->fresh()->city);

        $this->agent()->patchJson($url, ['city' => 'Potsdam', 'postal_code' => '14467', 'confirm' => true])
            ->assertOk()->assertJsonPath('data.member.city', 'Potsdam');
        $this->assertSame('Potsdam', $this->member->fresh()->city);

        // Fields outside the list are ignored, never written.
        $this->agent()->patchJson($url, ['status' => 'inactive', 'member_number' => 'X', 'confirm' => true])->assertStatus(422);
        $this->assertSame('active', $this->member->fresh()->status);
        $this->assertSame('M-1001', $this->member->fresh()->member_number);
    }

    #[Test]
    public function an_empty_value_never_wipes_contact_data(): void
    {
        $url = $this->url("members/{$this->member->id}");
        $this->member->update(['address' => 'Dorfstraße 1', 'postal_code' => '15827', 'city' => 'Blankenfelde', 'country' => 'DE']);

        foreach ([['phone' => null], ['phone' => ''], ['address' => null], ['city' => ''], ['emergency_contact_phone' => null]] as $body) {
            $this->agent()->patchJson($url, $body + ['confirm' => true])->assertStatus(422)->assertJsonValidationErrors(array_keys($body));
        }

        $fresh = $this->member->fresh();
        $this->assertSame('0171 2345678', $fresh->phone);
        $this->assertSame('Dorfstraße 1', $fresh->address);
        $this->assertSame('Blankenfelde', $fresh->city);

        // Emptying works only by naming an optional field in `clear`.
        $this->agent()->patchJson($url, ['clear' => ['address'], 'confirm' => true])->assertStatus(422)->assertJsonValidationErrors(['clear.0']);
        $this->agent()->patchJson($url, ['clear' => ['phone'], 'phone' => '030 123456', 'confirm' => true])->assertStatus(422)->assertJsonValidationErrors(['clear']);

        $this->agent()->patchJson($url, ['clear' => ['phone']])
            ->assertOk()
            ->assertJsonPath('data.changes.phone.from', '0171 2345678')
            ->assertJsonPath('data.changes.phone.to', null);
        $this->agent()->patchJson($url, ['clear' => ['phone'], 'confirm' => true])->assertOk();
        $this->assertNull($this->member->fresh()->phone);
        $this->assertSame('Dorfstraße 1', $this->member->fresh()->address);
    }

    #[Test]
    public function contact_data_follows_the_formats_of_the_portal(): void
    {
        $url = $this->url("members/{$this->member->id}");

        foreach ([
            ['country' => 'Germany'],
            ['country' => 'XX'],
            ['country' => 'de'],
            ['postal_code' => '1446', 'country' => 'DE'],
            ['postal_code' => '14467', 'country' => 'AT'],
            ['postal_code' => 'ABCDE'],
            ['phone' => 'call me maybe'],
            ['emergency_contact_phone' => '+49 (0) 30 1234567890123'],
        ] as $body) {
            $this->agent()->patchJson($url, $body)->assertStatus(422);
        }

        $this->agent()->patchJson($url, ['postal_code' => '14467', 'country' => 'DE', 'phone' => '+49 (0)331 12-34/5', 'confirm' => true])->assertOk();
        $this->agent()->patchJson($url, ['postal_code' => '6020', 'country' => 'AT', 'confirm' => true])->assertOk();
        $this->assertSame('AT', $this->member->fresh()->country);
    }

    #[Test]
    public function an_email_change_is_refused(): void
    {
        foreach ([[], ['confirm' => true]] as $extra) {
            $this->agent()->patchJson($this->url("members/{$this->member->id}"), ['email' => 'neu@example.org'] + $extra)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'email_change_not_supported');
        }

        $this->assertSame('mia@example.org', $this->member->fresh()->email);
    }

    #[Test]
    public function a_confirm_in_the_query_string_changes_nothing(): void
    {
        $this->agent()->patchJson($this->url("members/{$this->member->id}?confirm=1"), ['city' => 'Potsdam'])
            ->assertOk()
            ->assertJsonPath('data.preview', true);

        $this->assertNotSame('Potsdam', $this->member->fresh()->city);
    }

    #[Test]
    public function a_confirmation_must_name_the_date_of_the_preview(): void
    {
        $url = $this->url("members/{$this->member->id}/contract/cancellation");
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();

        $this->agent()->postJson($url, ['confirm' => true])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'expected_effective_date_required');

        $this->agent()->postJson($url, ['confirm' => true, 'expected_effective_date' => Carbon::parse($expected)->subMonth()->toDateString()])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'effective_date_changed')
            ->assertJsonPath('error.cancellation.effective_date', $expected);

        $this->assertNull($this->membership->fresh()->cancellation_date);
        Event::assertNotDispatched(ContractCancelled::class);
    }

    #[Test]
    public function a_pause_during_a_free_period_is_refused(): void
    {
        $freePlan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_free_trial_plan' => true]);
        $member = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);
        $free = Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => $freePlan->id,
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
        Membership::factory()->create([
            'member_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'start_date' => now()->addDays(11)->toDateString(),
            'status' => 'active',
            'linked_free_membership_id' => $free->id,
        ]);

        $this->agent()->postJson($this->url("members/{$member->id}/contract/pause"), [
            'start_date' => today()->toDateString(),
            'end_date' => today()->addWeeks(8)->toDateString(),
            'confirm' => true,
        ])->assertStatus(422)->assertJsonPath('error.code', 'free_period_running');

        $this->assertSame('active', $free->fresh()->status);
        $this->assertSame(now()->addDays(10)->toDateString(), substr((string) $free->fresh()->getRawOriginal('end_date'), 0, 10));
    }

    #[Test]
    public function a_note_is_previewed_then_appended(): void
    {
        $this->member->update(['notes' => 'Alt']);
        $url = $this->url("members/{$this->member->id}/notes");

        $this->agent()->postJson($url, ['text' => 'Ruft wegen Umzug an'])->assertOk()->assertJsonPath('data.preview', true);
        $this->assertSame('Alt', $this->member->fresh()->notes);

        $this->agent()->postJson($url, ['text' => 'Ruft wegen Umzug an', 'confirm' => true])->assertOk();
        $notes = $this->member->fresh()->notes;
        $this->assertStringStartsWith("Alt\n", $notes);
        $this->assertStringContainsString('(Testagent): Ruft wegen Umzug an', $notes);

        $this->agent($this->issue(GymApiClient::READ_ABILITIES))->postJson($url, ['text' => 'x', 'confirm' => true])->assertStatus(403);
    }

    #[Test]
    public function a_note_does_not_overwrite_a_portal_edit_made_in_between(): void
    {
        $this->member->update(['notes' => 'Alt']);
        $edited = false;

        // Staff saves a note in the portal right after the agent request loaded the member.
        Member::retrieved(function (Member $loaded) use (&$edited) {
            if (! $edited && $loaded->id === $this->member->id) {
                $edited = true;
                Member::whereKey($loaded->id)->update(['notes' => "Alt\nPortal: Rückruf vereinbart"]);
            }
        });

        $this->agent()->postJson($this->url("members/{$this->member->id}/notes"), ['text' => 'Agent-Notiz', 'confirm' => true])->assertOk();

        $notes = $this->member->fresh()->notes;
        $this->assertStringContainsString('Portal: Rückruf vereinbart', $notes);
        $this->assertStringEndsWith('(Testagent): Agent-Notiz', $notes);
    }

    #[Test]
    public function a_repeated_note_with_the_same_idempotency_key_is_stored_once(): void
    {
        $url = $this->url("members/{$this->member->id}/notes");
        $body = ['text' => 'Ruft zurück', 'confirm' => true];

        $first = $this->agent()->withHeaders(['Idempotency-Key' => 'call-42'])->postJson($url, $body)->assertOk()->json('data.note');
        $this->travel(2)->minutes();

        $this->agent()->withHeaders(['Idempotency-Key' => 'call-42'])->postJson($url, $body)
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.note', $first);
        $this->assertSame(1, substr_count((string) $this->member->fresh()->notes, 'Ruft zurück'));

        $this->agent()->withHeaders(['Idempotency-Key' => 'call-43'])->postJson($url, $body)->assertOk();
        $this->assertSame(2, substr_count((string) $this->member->fresh()->notes, 'Ruft zurück'));
        $this->assertSame(2, AgentApiLog::where('changed_data', true)->count());
    }

    #[Test]
    public function an_executed_write_keeps_the_old_and_the_new_value(): void
    {
        $old = $this->member->city;

        $this->agent()->patchJson($this->url("members/{$this->member->id}"), ['city' => 'Potsdam'])->assertOk();
        $response = $this->agent()->patchJson($this->url("members/{$this->member->id}"), ['city' => 'Potsdam', 'confirm' => true])->assertOk();

        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));

        [$preview, $write] = AgentApiLog::orderBy('id')->get()->all();

        $this->assertNull($preview->changes);
        $this->assertSame(['city' => ['from' => $old, 'to' => 'Potsdam']], $write->changes);
    }

    // --- audit ----------------------------------------------------------

    #[Test]
    public function every_request_is_logged_and_only_real_writes_count_as_changes(): void
    {
        $this->agent()->getJson($this->url("members/{$this->member->id}/contract"))->assertOk();
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();
        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), [])->assertOk();
        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true, 'expected_effective_date' => $expected])->assertOk();
        $this->agent($this->issue(['plans.read']))->getJson($this->url('members'))->assertStatus(403);

        $logs = AgentApiLog::orderBy('id')->get();

        $this->assertCount(4, $logs);
        $this->assertSame([false, false, true, false], $logs->pluck('changed_data')->all());
        $this->assertSame([200, 200, 200, 403], $logs->pluck('status')->all());
        $this->assertSame($this->member->id, $logs[2]->member_id);
        $this->assertSame('contracts.write', $logs[2]->ability);
        $this->assertTrue($logs->every(fn ($log) => $log->gym_id === $this->gym->id));
    }

    #[Test]
    public function validation_errors_are_json_even_without_an_accept_header(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->post($this->url("members/{$this->member->id}/contract/pause"), ['start_date' => 'soon'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date', 'end_date']);
    }

    #[Test]
    public function a_write_is_not_stored_without_its_audit_line(): void
    {
        AgentApiLog::creating(function (AgentApiLog $line) {
            if ($line->changed_data) {
                throw new \RuntimeException('audit store unavailable');
            }
        });

        $this->agent()->patchJson($this->url("members/{$this->member->id}"), ['city' => 'Potsdam', 'confirm' => true])
            ->assertStatus(500);

        $this->assertNotSame('Potsdam', $this->member->fresh()->city);
    }

    #[Test]
    public function an_executed_write_stays_logged_when_something_fails_after_the_commit(): void
    {
        // A listener of ContractCancelled fails after the cancellation is committed.
        $events = Event::getFacadeRoot()->dispatcher;
        $events->listen(ContractCancelled::class, fn () => throw new \RuntimeException('listener failed'));
        Event::swap($events);
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();

        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), [
            'confirm' => true,
            'expected_effective_date' => $expected,
            'send_confirmation' => true,
        ])->assertStatus(500);

        $this->assertNotNull($this->membership->fresh()->cancellation_date);

        $line = AgentApiLog::orderByDesc('id')->first();
        $this->assertTrue($line->changed_data);
        $this->assertSame(500, $line->status);
        $this->assertSame(['cancellation_date' => ['from' => null, 'to' => $expected]], $line->changes);
        $this->assertSame(1, AgentApiLog::count());
    }

    #[Test]
    public function a_note_is_logged_without_the_earlier_notes(): void
    {
        $this->member->update(['notes' => 'Knie-OP im März, bitte kein Beinprogramm']);

        $this->agent()->postJson($this->url("members/{$this->member->id}/notes"), ['text' => 'Ruft zurück', 'confirm' => true])->assertOk();

        $line = AgentApiLog::where('changed_data', true)->sole();
        $this->assertSame(['notes'], array_keys($line->changes));
        $this->assertSame(['appended'], array_keys($line->changes['notes']));
        $this->assertStringEndsWith('(Testagent): Ruft zurück', $line->changes['notes']['appended']);
        $this->assertStringNotContainsString('Knie', json_encode($line->changes));
    }

    #[Test]
    public function the_audit_log_is_pruned_after_the_retention_period(): void
    {
        $this->agent()->getJson($this->url('health'))->assertOk();
        $this->agent()->getJson($this->url('plans'))->assertOk();
        [$old, $recent] = AgentApiLog::orderBy('id')->get()->all();
        $old->forceFill(['created_at' => now()->subDays(181)])->save();
        $recent->forceFill(['created_at' => now()->subDays(179)])->save();

        $this->artisan('model:prune', ['--model' => [AgentApiLog::class]])->assertSuccessful();

        $this->assertSame([$recent->id], AgentApiLog::pluck('id')->all());

        $this->artisan('schedule:list')->expectsOutputToContain('AgentApiLog');
    }

    #[Test]
    public function deleting_a_member_removes_the_values_from_the_audit_log(): void
    {
        $this->agent()->patchJson($this->url("members/{$this->member->id}"), ['city' => 'Potsdam', 'confirm' => true])->assertOk();
        $this->assertNotNull(AgentApiLog::where('changed_data', true)->sole()->changes);

        $this->member->delete();

        $line = AgentApiLog::where('changed_data', true)->sole();
        $this->assertNull($line->changes);
        $this->assertSame($this->member->id, $line->member_id);
    }

    #[Test]
    public function a_runaway_agent_hits_the_write_limit_and_the_gym_is_told_once(): void
    {
        Notification::fake();
        config(['gymportal.agent.writes_per_minute' => 2]);
        $staff = User::factory()->create(['current_gym_id' => $this->gym->id]);
        $url = $this->url("members/{$this->member->id}");

        $this->agent()->patchJson($url, ['city' => 'Potsdam', 'confirm' => true])->assertOk();
        $this->agent()->patchJson($url, ['city' => 'Teltow', 'confirm' => true])->assertOk();

        $this->agent()->patchJson($url, ['city' => 'Mahlow', 'confirm' => true])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'write_limit_reached')
            ->assertJsonPath('error.max', 2);
        $this->agent()->postJson($this->url("members/{$this->member->id}/notes"), ['text' => 'x', 'confirm' => true])->assertStatus(429);

        $this->assertSame('Teltow', $this->member->fresh()->city);
        Notification::assertSentToTimes($staff, AgentWriteLimitReachedNotification::class, 1);

        // Previews and reads keep working.
        $this->agent()->patchJson($url, ['city' => 'Mahlow'])->assertOk()->assertJsonPath('data.preview', true);
        $this->agent()->getJson($url)->assertOk();
    }

    #[Test]
    public function contract_changes_are_capped_per_day(): void
    {
        Notification::fake();
        config(['gymportal.agent.contract_changes_per_day' => 1]);
        $expected = $this->membership->fresh()->nextPossibleCancellationDate();
        $this->agent()->postJson($this->url("members/{$this->member->id}/contract/cancellation"), ['confirm' => true, 'expected_effective_date' => $expected])->assertOk();

        $other = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);
        $contract = Membership::factory()->create(['member_id' => $other->id, 'membership_plan_id' => $this->plan->id, 'status' => 'active']);

        $this->agent()->postJson($this->url("members/{$other->id}/contract/pause"), [
            'start_date' => today()->toDateString(),
            'end_date' => today()->addWeeks(2)->toDateString(),
            'confirm' => true,
        ])->assertStatus(429)->assertJsonPath('error.code', 'daily_contract_limit_reached');

        $this->assertSame('active', $contract->fresh()->status);
        $this->assertNull($contract->fresh()->pause_start_date);

        // Contact data is not a contract change.
        $this->agent()->patchJson($this->url("members/{$other->id}"), ['city' => 'Potsdam', 'confirm' => true])->assertOk();
    }

    #[Test]
    public function the_artisan_command_issues_a_working_token(): void
    {
        $this->artisan('agent:token', [
            'action' => 'create',
            '--gym' => (string) $this->gym->id,
            '--name' => 'Kommandozeile',
            '--purpose' => 'Test',
            '--abilities' => 'read',
        ])->assertSuccessful();

        $client = GymApiClient::where('name', 'Kommandozeile')->firstOrFail();

        $this->assertSame(GymApiClient::READ_ABILITIES, $client->abilities);
        $this->assertFalse($client->can('contracts.write'));

        $this->artisan('agent:token', ['action' => 'create', '--gym' => (string) $this->gym->id, '--name' => 'Ohne Zweck'])
            ->assertFailed();
    }

    #[Test]
    public function write_abilities_must_be_named_when_issuing_a_token(): void
    {
        $base = ['action' => 'create', '--gym' => (string) $this->gym->id, '--purpose' => 'Test'];

        $this->artisan('agent:token', $base + ['--name' => 'Alles', '--abilities' => 'all'])
            ->expectsOutputToContain('name write abilities explicitly')
            ->assertFailed();
        $this->assertFalse(GymApiClient::where('name', 'Alles')->exists());

        $this->artisan('agent:token', $base + ['--name' => 'Tresen', '--abilities' => 'read,members.write'])
            ->expectsOutputToContain('This token can change data: members.write')
            ->assertSuccessful();

        $client = GymApiClient::where('name', 'Tresen')->sole();
        $this->assertEqualsCanonicalizing([...GymApiClient::READ_ABILITIES, 'members.write'], $client->abilities);
        $this->assertFalse($client->can('contracts.write'));
    }

    // --- description -----------------------------------------------------

    #[Test]
    public function the_openapi_description_and_the_mcp_server_follow_the_routes(): void
    {
        $prefix = '/api/v1/agent';

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'v1.agent.'))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => $method === 'HEAD')
                ->map(fn (string $method) => strtolower($method).' /'.Str::after('/'.$route->uri(), $prefix.'/')))
            ->sort()->values()->all();

        $spec = Yaml::parseFile(base_path('agent-api/openapi.yaml'));

        $documented = collect($spec['paths'])
            ->flatMap(fn (array $operations, string $path) => collect(array_keys($operations))
                ->intersect(['get', 'post', 'put', 'patch', 'delete'])
                ->map(fn (string $method) => $method.' '.$path))
            ->sort()->values()->all();

        $this->assertNotEmpty($routes);
        $this->assertSame($prefix, parse_url($spec['servers'][0]['url'], PHP_URL_PATH));
        $this->assertSame($routes, $documented);
        $this->assertStringContainsString('${BASE}'.$prefix.'/', file_get_contents(base_path('agent-api/mcp/server.mjs')));
    }
}
