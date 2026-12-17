<?php

namespace Tests\Feature\Widget\Concerns;

use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for tests against the widget API with public and secret key.
 */
trait InteractsWithWidgetApi
{
    protected function widgetGym(array $attributes = []): Gym
    {
        // SEPA is offered as in production; cash is offered as well so that
        // sign-ups run on SQLite (its payment_methods.status check lacks
        // "pending", which the SEPA path writes).
        $paymentMethods = PaymentMethod::getDefaultConfig();
        $paymentMethods['sepa_direct_debit']['enabled'] = true;
        $paymentMethods['cash']['enabled'] = true;
        $paymentMethods['cash']['requires_mandate'] = true;

        return Gym::factory()->create(array_merge([
            'widget_enabled' => true,
            'contracts_start_first_of_month' => false,
            'payment_methods_config' => $paymentMethods,
            'creditor_identifier' => 'DE98ZZZ09999999999',
        ], $attributes));
    }

    protected function legalTexts(Gym $gym, string $version = '2026-01'): void
    {
        foreach (GymLegalUrl::CONTRACT_CONSENT_TYPES as $type) {
            GymLegalUrl::create([
                'gym_id' => $gym->id,
                'type' => $type,
                'url' => "https://www.studio.example/{$type}",
                'version' => $version,
                'valid_from' => '2026-01-01',
            ]);
        }
    }

    protected function secretGet(string $secretKey, string $path): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$secretKey])->getJson($path);
    }

    protected function secretPost(string $secretKey, string $path, array $data, ?string $idempotencyKey = null): TestResponse
    {
        $headers = ['Authorization' => 'Bearer '.$secretKey];

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->withHeaders($headers)->postJson($path, $data);
    }

    protected function publicHeaders(Gym $gym, ?string $origin = 'https://www.studio.example'): array
    {
        $headers = [
            'X-API-Key' => $gym->api_key,
            'X-Studio-ID' => (string) $gym->id,
            'X-Widget-Session' => 'session-'.uniqid(),
        ];

        if ($origin !== null) {
            $headers['Origin'] = $origin;
        }

        return $headers;
    }

    protected function contractPayload(MembershipPlan $plan, array $overrides = []): array
    {
        return array_merge([
            'plan_id' => $plan->id,
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
            'email' => 'max'.uniqid().'@gmail.com',
            'phone' => '0151 1234567',
            'birth_date' => '1990-05-17',
            'address' => 'Musterstraße 1',
            'postal_code' => '12345',
            'city' => 'Musterstadt',
            'payment_method' => 'cash',
        ], $overrides);
    }

    protected function legalConsents(string $version = '2026-01'): array
    {
        return [
            'terms_and_conditions' => ['accepted' => true, 'version' => $version],
            'cancellation_policy' => ['acknowledged' => true, 'version' => $version],
            'privacy_policy' => ['acknowledged' => true, 'version' => $version],
        ];
    }
}
