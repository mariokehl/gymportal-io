<?php

namespace App\Http\Requests\Widget;

use App\Http\Middleware\WidgetAuthMiddleware;
use App\Models\ContractConsent;
use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\MembershipPlan;
use App\Rules\MaxAge;
use App\Services\WidgetCatalogService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * Validates a contract conclusion through the widget API.
 *
 * Requests with the secret key (REST integration) must confirm the legal
 * texts explicitly in legal_consents, naming the version that was shown.
 * The embedded widget (public key) does not send them; for it the texts are
 * logged as shown in the checkout.
 */
class StoreWidgetContractRequest extends FormRequest
{
    public const ERROR_LEGAL_VERSION_OUTDATED = 'legal_version_outdated';

    /**
     * Flag per consent type: "accepted" for the terms, "acknowledged" for
     * texts that are only taken note of.
     */
    public const CONSENT_FLAGS = [
        GymLegalUrl::TYPE_TERMS_AND_CONDITIONS => 'accepted',
        GymLegalUrl::TYPE_CANCELLATION_POLICY => 'acknowledged',
        GymLegalUrl::TYPE_PRIVACY_POLICY => 'acknowledged',
    ];

    private bool $legalVersionOutdated = false;

    /**
     * Authentication and write access are enforced by the widget middleware;
     * the request only needs the gym it attached.
     *
     * @return bool Whether an authenticated gym is present
     */
    public function authorize(): bool
    {
        return $this->gym() !== null;
    }

    /**
     * The gym authenticated by WidgetAuthMiddleware.
     *
     * @return Gym|null The gym, or null outside the widget middleware
     */
    public function gym(): ?Gym
    {
        return $this->attributes->get('gym');
    }

    /**
     * Whether the request was authenticated with the secret key (REST API).
     *
     * @return bool True for the secret key, false for the public key
     */
    public function usesSecretKey(): bool
    {
        return $this->attributes->get('widget_key_type') === WidgetAuthMiddleware::KEY_TYPE_SECRET;
    }

    /**
     * Validation rules. Plan, add-ons and payment method must belong to the
     * gym; the secret key additionally requires legal_consents.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $gym = $this->gym();
        $catalog = app(WidgetCatalogService::class);

        $requireBirthDate = $gym->widget_settings['features']['require_birth_date'] ?? false;
        $minAge = (int) ($gym->widget_settings['features']['min_age'] ?? 18);
        $birthDateRules = $requireBirthDate
            ? ['required', 'date', 'before_or_equal:'.now()->subYears($minAge)->format('Y-m-d'), new MaxAge]
            : ['nullable', 'date', new MaxAge];

        $paymentMethodKeys = array_column($catalog->paymentMethods($gym), 'key');
        $ibanMethods = 'sepa_direct_debit,mollie_directdebit';

        $rules = [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|indisposable|max:255',
            'phone' => 'required|string|max:20',
            'birth_date' => $birthDateRules,
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'plan_id' => [
                'required',
                'integer',
                Rule::exists('membership_plans', 'id')->where('gym_id', $gym->id),
            ],
            'payment_method' => ['required', 'string', Rule::in($paymentMethodKeys)],
            'iban' => "required_if:payment_method,{$ibanMethods}|nullable|string|min:15|max:34",
            'account_holder' => "required_if:payment_method,{$ibanMethods}|nullable|string",
            'sepa_mandate_acknowledged' => [
                Rule::requiredIf(fn () => $catalog->requiresIban((string) $this->input('payment_method'))),
                'boolean',
                Rule::when($catalog->requiresIban((string) $this->input('payment_method')), ['accepted']),
            ],
            'selected_addons' => 'sometimes|array',
            'selected_addons.*' => [
                'integer',
                Rule::exists('addons', 'id')->where('gym_id', $gym->id),
            ],
        ];

        if ($this->usesSecretKey()) {
            $rules['legal_consents'] = 'required|array';

            foreach (self::CONSENT_FLAGS as $type => $flag) {
                $rules["legal_consents.{$type}"] = 'required|array';
                $rules["legal_consents.{$type}.{$flag}"] = 'required|accepted';
                $rules["legal_consents.{$type}.version"] = 'present|nullable|string|max:50';
            }

            // Server-to-server: the request IP belongs to the integrator, so
            // the customer's browser data can be passed along for the log.
            $rules['customer_ip'] = 'nullable|ip';
            $rules['customer_user_agent'] = 'nullable|string|max:1000';
        }

        return $rules;
    }

    /**
     * Checks, after the regular rules passed, that the confirmed versions of
     * the legal texts are the current ones (secret key only).
     *
     * @return array<int, callable> Validation callbacks
     */
    public function after(): array
    {
        if (! $this->usesSecretKey()) {
            return [];
        }

        return [
            function (\Illuminate\Validation\Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $current = collect(app(WidgetCatalogService::class)->legalDocuments($this->gym()))
                    ->keyBy('type');

                foreach (array_keys(self::CONSENT_FLAGS) as $type) {
                    $sent = $this->input("legal_consents.{$type}.version");

                    if ($sent !== ($current[$type]['version'] ?? null)) {
                        $this->legalVersionOutdated = true;
                        $validator->errors()->add(
                            "legal_consents.{$type}.version",
                            'Die Version entspricht nicht dem aktuellen Stand ('.($current[$type]['version'] ?? 'nicht hinterlegt').'). Bitte zeigen Sie die aktuellen Texte an.'
                        );
                    }
                }
            },
        ];
    }

    /**
     * Keeps the response format of the widget API ({success, errors}) and adds
     * the error code legal_version_outdated where it applies.
     *
     * @param  Validator  $validator  The failed validator
     *
     * @throws HttpResponseException Always, with the 422 JSON response
     */
    protected function failedValidation(Validator $validator): void
    {
        $body = [
            'success' => false,
            'errors' => $validator->errors(),
        ];

        if ($this->legalVersionOutdated) {
            $body['error'] = self::ERROR_LEGAL_VERSION_OUTDATED;
        }

        throw new HttpResponseException(response()->json($body, 422));
    }

    /**
     * Consent data for the log: null for the embedded widget (texts shown
     * only), otherwise the confirmed flags and versions per type.
     *
     * @return array<string, array{confirmed: bool, version: ?string}>|null
     */
    public function legalConsents(): ?array
    {
        if (! $this->usesSecretKey()) {
            return null;
        }

        $consents = [];

        foreach (self::CONSENT_FLAGS as $type => $flag) {
            $consents[$type] = [
                'confirmed' => $this->boolean("legal_consents.{$type}.{$flag}"),
                'version' => $this->input("legal_consents.{$type}.version"),
            ];
        }

        return $consents;
    }

    /**
     * The active, sellable plan of the authenticated gym that was chosen.
     *
     * @return MembershipPlan The chosen plan
     *
     * @throws ModelNotFoundException When the plan is no longer sellable
     */
    public function plan(): MembershipPlan
    {
        return MembershipPlan::where('gym_id', $this->gym()->id)
            ->where('id', $this->input('plan_id'))
            ->where('is_active', true)
            ->sellable()
            ->firstOrFail();
    }

    /**
     * The data for WidgetService::processRegistration, including the consent
     * log context of the channel (widget or REST API).
     *
     * @param  MembershipPlan  $plan  The chosen plan
     * @param  string  $sessionId  Widget session, or the session derived from the Idempotency-Key
     * @return array<string, mixed> The registration data
     */
    public function registrationData(MembershipPlan $plan, string $sessionId): array
    {
        $isApi = $this->usesSecretKey();

        $data = [
            'plan_id' => $plan->id,
            'salutation' => $this->input('salutation'),
            'first_name' => $this->input('first_name'),
            'last_name' => $this->input('last_name'),
            'email' => $this->input('email'),
            'phone' => $this->input('phone'),
            'birth_date' => $this->input('birth_date'),
            'address' => $this->input('address'),
            'address_addition' => $this->input('address_addition'),
            'city' => $this->input('city'),
            'postal_code' => $this->input('postal_code'),
            'country' => $this->input('country') ?? 'DE',
            'voucher_code' => $this->input('voucher_code'),
            'fitness_goals' => $this->input('fitness_goals'),
            'payment_method' => $this->input('payment_method'),
            'selected_addons' => $this->input('selected_addons', []),
            'widget_session' => $sessionId,
            // Consent log of the legal texts
            'legal_consents' => $this->legalConsents(),
            'consent_channel' => $isApi ? ContractConsent::CHANNEL_API : ContractConsent::CHANNEL_WIDGET,
            'consent_ip_address' => $isApi ? ($this->input('customer_ip') ?: $this->ip()) : $this->ip(),
            'consent_user_agent' => $isApi ? ($this->input('customer_user_agent') ?: $this->userAgent()) : $this->userAgent(),
        ];

        // SEPA-specific data
        if (app(WidgetCatalogService::class)->requiresIban($this->input('payment_method'))) {
            $data['iban'] = $this->input('iban');
            $data['account_holder'] = $this->input('account_holder');
            $data['sepa_mandate_acknowledged'] = $this->boolean('sepa_mandate_acknowledged');
        }

        return $data;
    }
}
