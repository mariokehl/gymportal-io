<?php

namespace Tests\Feature\Widget;

use App\Models\Addon;
use App\Models\GymLegalUrl;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Widget\Concerns\InteractsWithWidgetApi;
use Tests\TestCase;

/**
 * Covers the JSON catalog endpoints of the widget REST API: plans with
 * add-ons, payment methods and legal documents.
 */
class WidgetCatalogApiTest extends TestCase
{
    use InteractsWithWidgetApi;
    use RefreshDatabase;

    #[Test]
    public function plans_carry_the_checkout_data_and_their_addons(): void
    {
        $gym = $this->widgetGym();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Premium',
            'price' => 39.90,
            'commitment_months' => 12,
        ]);
        $included = Addon::factory()->create(['gym_id' => $gym->id, 'name' => 'Getränke-Flat']);
        $optional = Addon::factory()->create(['gym_id' => $gym->id, 'name' => 'Sauna', 'price' => 9.90]);
        $inactive = Addon::factory()->create(['gym_id' => $gym->id, 'is_active' => false]);
        $plan->addons()->attach([
            $included->id => ['mode' => 'included'],
            $optional->id => ['mode' => 'optional'],
            $inactive->id => ['mode' => 'optional'],
        ]);
        $secretKey = $gym->generateWidgetSecretKey();

        $response = $this->secretGet($secretKey, '/api/v1/signup/plans')->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $plan->id)
            ->assertJsonPath('data.0.name', 'Premium')
            ->assertJsonPath('data.0.commitment_months', 12)
            ->assertJsonPath('data.0.currency', 'EUR')
            ->assertJsonStructure(['data' => [[
                'price', 'billing_cycle', 'setup_fee', 'membership_price',
                'discount_segments', 'entry_price', 'discounted_contract_total',
                'auto_renew_type', 'cancellation_period', 'cancellation_period_unit',
                'start_date_mode', 'fixed_start_date',
                'addons' => [['id', 'name', 'description', 'price', 'mode', 'billing_type', 'is_recurring', 'price_display', 'weekly_price']],
            ]]])
            ->assertJsonCount(2, 'data.0.addons');

        $addons = collect($response->json('data.0.addons'))->keyBy('id');
        $this->assertSame('included', $addons[$included->id]['mode']);
        $this->assertSame('optional', $addons[$optional->id]['mode']);
        $this->assertSame(9.9, $addons[$optional->id]['price']);
    }

    #[Test]
    public function plans_follow_the_widget_selection_and_order(): void
    {
        $gym = $this->widgetGym();
        $first = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $second = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $gym->update(['widget_settings' => ['contracts' => ['selected_ids' => [$second->id, $first->id], 'auto_sort' => false]]]);

        $this->withHeaders($this->publicHeaders($gym))->getJson('/api/v1/signup/plans')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $first->id);
    }

    #[Test]
    public function plans_and_addons_of_other_gyms_never_appear(): void
    {
        $gym = $this->widgetGym();
        $other = $this->widgetGym();
        MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $foreignPlan = MembershipPlan::factory()->create(['gym_id' => $other->id]);
        // Even if another gym's plan id is selected in the settings
        $gym->update(['widget_settings' => ['contracts' => ['selected_ids' => [$foreignPlan->id]]]]);

        $this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/plans')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function payment_methods_list_the_widget_methods_with_mandate_data(): void
    {
        $gym = $this->widgetGym();

        $response = $this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/payment-methods')->assertOk();

        $methods = collect($response->json('data'))->keyBy('key');
        $this->assertTrue($methods['sepa_direct_debit']['requires_iban']);
        $this->assertSame('standard', $methods['sepa_direct_debit']['type']);
        $this->assertFalse($methods['cash']['requires_iban']);
        $response->assertJsonPath('sepa_mandate.creditor_name', $gym->name)
            ->assertJsonPath('sepa_mandate.creditor_identifier', 'DE98ZZZ09999999999');
    }

    #[Test]
    public function legal_documents_carry_url_and_version(): void
    {
        $gym = $this->widgetGym();
        $this->legalTexts($gym, '2026-03');
        // Not part of the contract consent
        GymLegalUrl::create(['gym_id' => $gym->id, 'type' => GymLegalUrl::TYPE_PRICING, 'url' => 'https://www.studio.example/preise']);
        // Another gym's texts must not leak
        $this->legalTexts($this->widgetGym(), 'foreign');

        $response = $this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/legal-documents')->assertOk();

        $response->assertJsonCount(3, 'data');
        foreach ($response->json('data') as $document) {
            $this->assertContains($document['type'], GymLegalUrl::CONTRACT_CONSENT_TYPES);
            $this->assertSame('2026-03', $document['version']);
            $this->assertSame('2026-01-01', $document['valid_from']);
            $this->assertStringStartsWith('https://www.studio.example/', $document['url']);
        }
    }

    #[Test]
    public function a_missing_legal_text_is_listed_without_url(): void
    {
        $gym = $this->widgetGym();
        $legalUrl = GymLegalUrl::create(['gym_id' => $gym->id, 'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS, 'url' => 'https://www.studio.example/agb']);

        $documents = collect($this->secretGet($gym->generateWidgetSecretKey(), '/api/v1/signup/legal-documents')->json('data'))->keyBy('type');

        // Without a label the version falls back to the time of the last change
        $this->assertSame($legalUrl->versionLabel(), $documents['terms_and_conditions']['version']);
        $this->assertStringStartsWith('auto-', $documents['terms_and_conditions']['version']);
        $this->assertNull($documents['privacy_policy']['url']);
        $this->assertNull($documents['privacy_policy']['version']);
    }
}
