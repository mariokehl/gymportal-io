<?php

namespace Tests\Feature\Widget;

use App\Models\Addon;
use App\Models\ContractConsent;
use App\Models\GymLegalUrl;
use App\Models\Member;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Widget\Concerns\InteractsWithWidgetApi;
use Tests\TestCase;

/**
 * Covers POST /api/v1/signup/contracts (REST API, secret key) and
 * POST /api/widget/contracts
 * the consent log of the legal texts for both channels.
 */
class WidgetContractConsentTest extends TestCase
{
    use InteractsWithWidgetApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    #[Test]
    public function the_rest_api_requires_explicit_consents(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan), 'order-0001-abc')
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['legal_consents']]);

        $this->assertSame(0, Member::count());
    }

    #[Test]
    public function an_unconfirmed_text_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $consents = $this->legalConsents();
        $consents['terms_and_conditions']['accepted'] = false;

        $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $consents,
        ]), 'order-0001-abc')
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['legal_consents.terms_and_conditions.accepted']]);
    }

    #[Test]
    public function an_outdated_version_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym, '2026-02');
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents('2026-01'),
        ]), 'order-0001-abc')
            ->assertUnprocessable()
            ->assertJsonPath('error', 'legal_version_outdated')
            ->assertJsonStructure(['errors' => ['legal_consents.privacy_policy.version']]);

        $this->assertSame(0, Member::count());
    }

    #[Test]
    public function a_rest_contract_logs_the_explicit_consent(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $response = $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents(),
            'customer_ip' => '203.0.113.7',
            'customer_user_agent' => 'Mozilla/5.0 Test',
        ]), 'order-0001-abc')->assertCreated();

        $consent = ContractConsent::sole();
        $this->assertSame($gym->id, $consent->gym_id);
        $this->assertSame($response->json('member.id'), $consent->member_id);
        $this->assertSame($response->json('membership.id'), $consent->membership_id);
        $this->assertSame(ContractConsent::CHANNEL_API, $consent->channel);
        $this->assertTrue($consent->explicit);
        $this->assertSame('203.0.113.7', $consent->ip_address);
        $this->assertSame('Mozilla/5.0 Test', $consent->user_agent);

        $documents = collect($consent->documents)->keyBy('type');
        $this->assertSame('accepted', $documents['terms_and_conditions']['confirmation']);
        $this->assertSame('acknowledged', $documents['cancellation_policy']['confirmation']);
        $this->assertSame('acknowledged', $documents['privacy_policy']['confirmation']);
        $this->assertSame('2026-01', $documents['terms_and_conditions']['version']);
        $this->assertSame('https://www.studio.example/terms_and_conditions', $documents['terms_and_conditions']['url']);
    }

    #[Test]
    public function the_embedded_widget_logs_the_texts_as_shown(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->withHeaders($this->publicHeaders($gym))
            ->postJson('/api/widget/contracts', $this->contractPayload($plan))
            ->assertOk()
            ->assertJsonPath('success', true);

        $consent = ContractConsent::sole();
        $this->assertSame(ContractConsent::CHANNEL_WIDGET, $consent->channel);
        $this->assertFalse($consent->explicit);
        $this->assertCount(3, $consent->documents);

        foreach ($consent->documents as $document) {
            $this->assertSame('shown', $document['confirmation']);
            $this->assertSame('2026-01', $document['version']);
        }
    }

    #[Test]
    public function the_embedded_widget_is_not_blocked_by_missing_legal_texts(): void
    {
        $gym = $this->widgetGym();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->withHeaders($this->publicHeaders($gym))
            ->postJson('/api/widget/contracts', $this->contractPayload($plan))
            ->assertOk();

        $documents = collect(ContractConsent::sole()->documents)->keyBy('type');
        $this->assertNull($documents[GymLegalUrl::TYPE_TERMS_AND_CONDITIONS]['url']);
    }

    #[Test]
    public function the_idempotency_key_is_required(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents(),
        ]))
            ->assertStatus(400)
            ->assertJsonPath('error', 'idempotency_key_required');
    }

    #[Test]
    public function a_repeated_idempotency_key_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $secretKey = $gym->generateWidgetSecretKey();
        $payload = $this->contractPayload($plan, ['legal_consents' => $this->legalConsents()]);

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $payload, 'order-0001-abc')->assertCreated();
        $this->secretPost($secretKey, '/api/v1/signup/contracts', $payload, 'order-0001-abc')
            ->assertStatus(409)
            ->assertJsonPath('error', 'duplicate_request');

        $this->assertSame(1, Member::count());
    }

    #[Test]
    public function a_failed_request_can_be_retried_with_the_same_key(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $existing = Member::factory()->create(['gym_id' => $gym->id, 'email' => 'taken@gmail.com']);
        $secretKey = $gym->generateWidgetSecretKey();

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'email' => $existing->email,
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0002-abc')
            ->assertUnprocessable()
            ->assertJsonPath('error', 'email_already_registered');

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0002-abc')->assertCreated();
    }

    #[Test]
    public function a_plan_or_addon_of_another_gym_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $other = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $foreignPlan = MembershipPlan::factory()->create(['gym_id' => $other->id]);
        $foreignAddon = Addon::factory()->create(['gym_id' => $other->id]);
        $secretKey = $gym->generateWidgetSecretKey();

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $this->contractPayload($foreignPlan, [
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0003-abc')
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['plan_id']]);

        $this->secretPost($secretKey, '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'selected_addons' => [$foreignAddon->id],
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0004-abc')
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['selected_addons.0']]);

        $this->assertSame(0, Member::count());
    }

    #[Test]
    public function a_payment_method_the_widget_does_not_offer_is_rejected(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $this->secretPost($gym->generateWidgetSecretKey(), '/api/v1/signup/contracts', $this->contractPayload($plan, [
            'payment_method' => 'invoice',
            'legal_consents' => $this->legalConsents(),
        ]), 'order-0005-abc')
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['payment_method']]);
    }
}
