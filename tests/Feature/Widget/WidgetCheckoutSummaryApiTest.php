<?php

namespace Tests\Feature\Widget;

use App\Models\Addon;
use App\Models\MembershipPlan;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NumberFormatter;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Widget\Concerns\InteractsWithWidgetApi;
use Tests\TestCase;

/**
 * Covers the contract overview of the widget REST API (checkout summary,
 * form settings, mandate text) and that the embedded checkout shows the same
 * start date and total.
 */
class WidgetCheckoutSummaryApiTest extends TestCase
{
    use InteractsWithWidgetApi;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plan(array $gymAttributes = [], array $planAttributes = []): MembershipPlan
    {
        $gym = $this->widgetGym($gymAttributes);

        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'price' => 39.90,
            'setup_fee' => 19.00,
            'commitment_months' => 12,
            'start_date_mode' => 'next_possible',
            'fixed_start_date' => null,
        ], $planAttributes));
    }

    private function summary(MembershipPlan $plan, array $addonIds = []): array
    {
        $query = http_build_query(['plan_id' => $plan->id, 'selected_addons' => $addonIds]);

        return $this->secretGet($plan->gym->generateWidgetSecretKey(), '/api/v1/signup/checkout-summary?'.$query)
            ->assertOk()
            ->json('data');
    }

    /** The embedded checkout for the same selection, as HTML. */
    private function checkoutMarkup(MembershipPlan $plan, array $addonIds = []): string
    {
        // withHeaders() sticks for later requests; the embedded widget rejects the secret key.
        $this->flushHeaders();
        $headers = $this->publicHeaders($plan->gym, null);
        $this->withHeaders($headers)->postJson('/api/widget/save-form-data', [
            'form_data' => [],
            'selected_plan' => $plan->id,
            'selected_addons' => $addonIds,
        ])->assertOk();

        return (string) $this->withHeaders($headers)->getJson('/api/widget/markup/checkout')->assertOk()->json('html');
    }

    #[Test]
    public function without_start_on_the_first_the_contract_starts_today(): void
    {
        Carbon::setTestNow('2026-12-18 10:15:00');
        $plan = $this->plan();

        $data = $this->summary($plan);

        $this->assertSame('2026-12-18', $data['contract_start']);
        $this->assertNull($data['free_period']);
        $this->assertSame(12, $data['commitment_months']);
        $this->assertFalse($data['cancellation_to_month_end']);
        $this->assertSame([], $data['addons']);
    }

    #[Test]
    public function a_gym_starting_on_the_first_puts_a_free_period_before_it(): void
    {
        Carbon::setTestNow('2026-12-18 10:15:00');
        $plan = $this->plan(['contracts_start_first_of_month' => true, 'free_trial_membership_name' => 'Gratis Vorabnutzung']);

        $data = $this->summary($plan);

        $this->assertSame('2027-01-01', $data['contract_start']);
        $this->assertSame(['name' => 'Gratis Vorabnutzung', 'start_date' => '2026-12-18', 'end_date' => '2026-12-31'], $data['free_period']);
        $this->assertTrue($data['cancellation_to_month_end']);
    }

    #[Test]
    public function at_the_end_of_january_the_contract_starts_on_the_first_of_february(): void
    {
        // February is shorter: a month added to 31 January overflows into March.
        // The membership is created on 1 February, and the checkout says so.
        Carbon::setTestNow('2027-01-31 18:00:00');
        $plan = $this->plan(['contracts_start_first_of_month' => true]);

        $data = $this->summary($plan);

        $this->assertSame('2027-02-01', $data['contract_start']);
        $this->assertSame('2027-01-31', $data['free_period']['end_date']);
        $html = $this->checkoutMarkup($plan);
        $this->assertStringContainsString('Dein zahlungspflichtiger Vertrag beginnt am 01.02.2027', $html);
        $this->assertStringNotContainsString('01.03.2027', $html);
    }

    #[Test]
    public function on_the_first_of_a_month_there_is_no_free_period(): void
    {
        Carbon::setTestNow('2027-02-01 09:00:00');
        $plan = $this->plan(['contracts_start_first_of_month' => true]);

        $data = $this->summary($plan);

        $this->assertSame('2027-02-01', $data['contract_start']);
        $this->assertNull($data['free_period']);
    }

    #[Test]
    public function a_fixed_start_in_the_future_wins_until_it_is_reached(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $plan = $this->plan(['contracts_start_first_of_month' => true], ['start_date_mode' => 'fixed', 'fixed_start_date' => '2027-03-01']);

        $data = $this->summary($plan);
        $this->assertSame('2027-03-01', $data['contract_start']);
        $this->assertNull($data['free_period']);

        Carbon::setTestNow('2027-03-05 10:00:00');
        $this->assertSame('2027-04-01', $this->summary($plan)['contract_start']);
    }

    #[Test]
    public function totals_count_paid_addons_per_month_and_skip_included_ones(): void
    {
        $plan = $this->plan();
        $gymId = $plan->gym_id;
        $recurring = Addon::factory()->create(['gym_id' => $gymId, 'price' => 9.90, 'billing_type' => Addon::BILLING_TYPE_RECURRING]);
        $oneTime = Addon::factory()->create(['gym_id' => $gymId, 'price' => 29.00, 'billing_type' => Addon::BILLING_TYPE_ONE_TIME]);
        $included = Addon::factory()->create(['gym_id' => $gymId, 'price' => 5.00, 'billing_type' => Addon::BILLING_TYPE_RECURRING]);
        $notOnThisPlan = Addon::factory()->create(['gym_id' => $gymId, 'price' => 99.00]);
        $plan->addons()->attach([
            $recurring->id => ['mode' => 'optional'],
            $oneTime->id => ['mode' => 'optional'],
            $included->id => ['mode' => 'included'],
        ]);
        $planTotal = $this->secretGet($plan->gym->generateWidgetSecretKey(), '/api/v1/signup/plans')->json('data.0.membership_price.total_price');

        $data = $this->summary($plan, [$recurring->id, $oneTime->id, $notOnThisPlan->id]);

        $this->assertEqualsWithDelta($planTotal, $data['contract_total'], 0.001);
        $this->assertEqualsWithDelta(9.90 * 12 + 29.00, $data['addons_total'], 0.001);
        $this->assertEqualsWithDelta($planTotal + 9.90 * 12 + 29.00, $data['total_over_term'], 0.001);
        $this->assertEqualsCanonicalizing([$recurring->name, $oneTime->name, $included->name], array_column($data['addons'], 'name'));
    }

    #[Test]
    public function the_summary_shows_what_the_embedded_checkout_shows(): void
    {
        Carbon::setTestNow('2026-12-18 10:15:00');
        $plan = $this->plan(['contracts_start_first_of_month' => true]);
        $addon = Addon::factory()->create(['gym_id' => $plan->gym_id, 'price' => 8.62, 'billing_type' => Addon::BILLING_TYPE_RECURRING]);
        $plan->addons()->attach([$addon->id => ['mode' => 'optional']]);

        $data = $this->summary($plan, [$addon->id]);
        $html = $this->checkoutMarkup($plan, [$addon->id]);

        $euro = new NumberFormatter('de_DE', NumberFormatter::CURRENCY);
        $this->assertStringContainsString(Carbon::parse($data['contract_start'])->format('d.m.Y'), $html);
        $this->assertStringContainsString($euro->formatCurrency($data['total_over_term'], 'EUR'), $html);
    }

    #[Test]
    public function the_public_key_may_read_the_summary(): void
    {
        $plan = $this->plan();

        $this->flushHeaders()->withHeaders($this->publicHeaders($plan->gym, null))
            ->getJson('/api/v1/signup/checkout-summary?plan_id='.$plan->id)
            ->assertOk()
            ->assertJsonPath('data.plan_id', $plan->id);
    }

    #[Test]
    public function an_unknown_or_foreign_plan_is_rejected(): void
    {
        $plan = $this->plan();
        $foreign = $this->plan();
        $secretKey = $plan->gym->generateWidgetSecretKey();

        $this->secretGet($secretKey, '/api/v1/signup/checkout-summary?plan_id='.$foreign->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->secretGet($secretKey, '/api/v1/signup/checkout-summary')->assertStatus(422);
    }

    #[Test]
    public function payment_methods_carry_the_mandate_text_of_the_form(): void
    {
        $gym = $this->widgetGym();
        $mandate = $this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/payment-methods')->json('sepa_mandate');

        $this->assertStringContainsString("ermächtigen Sie {$gym->name}, Gläubiger-ID DE98ZZZ09999999999, fällige Beiträge", $mandate['text']);
        $this->assertStringContainsString('acht Wochen', $mandate['refund_notice']);
        $this->assertStringStartsWith('Ich erteile hiermit das SEPA-Lastschriftmandat', $mandate['acknowledgment']);

        $this->flushHeaders();
        $html = (string) $this->withHeaders($this->publicHeaders($gym, null))->getJson('/api/widget/markup/form')->assertOk()->json('html');
        foreach (['text', 'refund_notice', 'acknowledgment'] as $part) {
            $this->assertStringContainsString(e($mandate[$part]), $html);
        }

        $this->flushHeaders();
        $withoutId = $this->widgetGym(['creditor_identifier' => null]);
        $text = $this->secretGet($withoutId->generateWidgetSecretKey(), '/api/v1/signup/payment-methods')->json('sepa_mandate.text');
        $this->assertStringContainsString("ermächtigen Sie {$withoutId->name} fällige Beiträge", $text);
    }

    #[Test]
    public function form_settings_give_the_birth_date_rules(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $gym = $this->widgetGym(['widget_settings' => ['features' => ['require_birth_date' => true, 'min_age' => 16]]]);

        $this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/form-settings')
            ->assertOk()
            ->assertJsonPath('data.birth_date', [
                'required' => true,
                'min_age' => 16,
                'earliest' => '1926-12-18',
                'latest' => '2010-12-18',
            ]);
    }
}
