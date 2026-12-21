<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Widget\StoreWidgetContractRequest;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Services\WidgetCatalogService;
use App\Services\WidgetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Online membership sign-up through the REST API (/api/v1/signup): the
 * catalog a sign-up needs (plans, payment methods, legal documents) and the
 * contract conclusion that creates the new member. It is the technical base
 * for server-side widget integrations.
 *
 * Reading endpoints accept the public or the secret key, concluding a
 * contract needs the secret key. The embedded widget keeps using the
 * unversioned /api/widget routes (Api\WidgetController).
 */
class MembershipSignupController extends Controller
{
    /**
     * How long an Idempotency-Key blocks a repeated request.
     */
    private const IDEMPOTENCY_TTL_HOURS = 24;

    public function __construct(
        private WidgetService $widgetService,
        private WidgetCatalogService $catalog,
    ) {}

    /**
     * Sellable plans with their add-ons.
     *
     * @param  Request  $request  Request authenticated by WidgetAuthMiddleware
     * @return JsonResponse {success, data: plans with addons}
     */
    public function plans(Request $request): JsonResponse
    {
        $plans = $this->catalog->sellablePlans($this->gym($request))
            ->map(fn (MembershipPlan $plan) => $this->catalog->planData($plan) + [
                'addons' => $this->catalog->planAddons($plan),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $plans,
        ]);
    }

    /**
     * Payment methods offered for online contracts.
     *
     * @param  Request  $request  Request authenticated by WidgetAuthMiddleware
     * @return JsonResponse {success, data: payment methods, sepa_mandate: creditor data}
     */
    public function paymentMethods(Request $request): JsonResponse
    {
        $gym = $this->gym($request);
        $methods = $this->catalog->paymentMethods($gym);

        return response()->json([
            'success' => true,
            'data' => array_map(fn (array $method) => [
                'key' => $method['key'],
                'name' => $method['name'],
                'description' => $method['description'],
                'type' => $method['type'],
                'requires_iban' => $this->catalog->requiresIban($method['key']),
                'mollie_method_id' => $method['mollie_method_id'] ?? null,
            ], $methods),
            'sepa_mandate' => [
                'creditor_name' => $this->catalog->mandateName($gym, $methods),
                'creditor_identifier' => $gym->creditor_identifier,
            ] + $this->catalog->mandateText($this->catalog->mandateName($gym, $methods), $gym->creditor_identifier),
        ]);
    }

    /**
     * The contract overview for a sign-up today, as the checkout shows it:
     * contract start, free period, term and renewal, notice period and the
     * total cost over the initial term for the chosen add-ons.
     *
     * @param  Request  $request  Request with plan_id and optional selected_addons[]
     * @return JsonResponse {success, data: contract overview}, 422 for an unknown plan
     */
    public function checkoutSummary(Request $request): JsonResponse
    {
        $gym = $this->gym($request);
        $validated = $request->validate([
            'plan_id' => 'required|integer',
            'selected_addons' => 'sometimes|array',
            'selected_addons.*' => 'integer',
        ]);

        // The same plans a contract may be concluded for (StoreWidgetContractRequest::plan()).
        $plan = MembershipPlan::where('gym_id', $gym->id)
            ->where('id', (int) $validated['plan_id'])
            ->where('is_active', true)
            ->sellable()
            ->with(['addons' => fn ($query) => $query->where('is_active', true), 'discountPhases'])
            ->first();
        if (! $plan) {
            return response()->json([
                'success' => false,
                'errors' => ['plan_id' => ['Dieser Tarif ist nicht buchbar.']],
            ], 422);
        }

        $planData = $this->catalog->planData($plan);
        $addons = $this->catalog->checkoutAddons($plan, $validated['selected_addons'] ?? []);
        $start = $this->catalog->contractStart($plan, $gym);

        return response()->json([
            'success' => true,
            'data' => [
                'plan_id' => $plan->id,
                'contract_start' => $start['contract_start']->format('Y-m-d'),
                'free_period' => $start['free_period'] ? [
                    'name' => $start['free_period']['name'],
                    'start_date' => $start['free_period']['start_date']->format('Y-m-d'),
                    'end_date' => $start['free_period']['end_date']->format('Y-m-d'),
                ] : null,
                'commitment_months' => $plan->commitment_months,
                'auto_renew_type' => $plan->auto_renew_type,
                'cancellation_period' => $plan->cancellation_period,
                'cancellation_period_unit' => $plan->cancellation_period_unit,
                'cancellation_to_month_end' => (bool) $gym->contracts_start_first_of_month,
                'addons' => $addons,
            ] + $this->catalog->contractTotals($planData, $addons),
        ]);
    }

    /**
     * Rules of the sign-up form that depend on the gym (birth date).
     *
     * @param  Request  $request  Request authenticated by WidgetAuthMiddleware
     * @return JsonResponse {success, data: {birth_date: {required, min_age, earliest, latest}}}
     */
    public function formSettings(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->catalog->formSettings($this->gym($request)),
        ]);
    }

    /**
     * Legal documents (terms, withdrawal policy, privacy policy) with their
     * current version, to be shown and confirmed before POST /contracts.
     *
     * @param  Request  $request  Request authenticated by WidgetAuthMiddleware
     * @return JsonResponse {success, data: documents with type, label, url, version, valid_from}
     */
    public function legalDocuments(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->catalog->legalDocuments($this->gym($request)),
        ]);
    }

    /**
     * Concludes a membership: creates member, membership, payment method and
     * the consent log of the confirmed legal texts. Mollie redirect methods
     * return a checkout URL instead of completing the payment.
     *
     * Deduplicated by the Idempotency-Key header: a completed request blocks
     * the key for 24 hours, a failed one releases it for a retry.
     *
     * @param  StoreWidgetContractRequest  $request  Validated contract data (secret key)
     * @return JsonResponse 201 with member, membership and next steps; 400, 409, 422 or 500 on errors
     */
    public function createContract(StoreWidgetContractRequest $request): JsonResponse
    {
        $gym = $request->gym();
        $idempotencyKey = (string) $request->header('Idempotency-Key');

        if (! preg_match('/^[A-Za-z0-9_.:\-]{8,255}$/', $idempotencyKey)) {
            return response()->json([
                'success' => false,
                'error' => 'idempotency_key_required',
                'message' => 'Der Header Idempotency-Key (8–255 Zeichen: A–Z, a–z, 0–9, _ . : -) ist erforderlich.',
            ], 400);
        }

        $keyHash = hash('sha256', $gym->id.'|'.$idempotencyKey);
        $lockKey = 'widget_api:idempotency:'.$keyHash;
        $sessionId = 'api-'.substr($keyHash, 0, 32);

        // Cache::add is atomic - only one request can acquire the key
        if (! Cache::add($lockKey, ['locked_at' => now()->toISOString()], now()->addHours(self::IDEMPOTENCY_TTL_HOURS))) {
            return response()->json([
                'success' => false,
                'error' => 'duplicate_request',
                'message' => 'Eine Anfrage mit diesem Idempotency-Key wurde bereits verarbeitet oder läuft noch.',
            ], 409);
        }

        try {
            $plan = $request->plan();

            // Reject an e-mail address that is already registered at this gym
            if (! $this->widgetService->validateEmail($gym, $request->email)['valid']) {
                Cache::forget($lockKey);

                return response()->json([
                    'success' => false,
                    'error' => 'email_already_registered',
                    'message' => 'Diese E-Mail-Adresse ist bereits registriert.',
                    'field' => 'email',
                ], 422);
            }

            $this->widgetService->initializeRegistration($gym, [
                'plan_id' => $plan->id,
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'widget_session' => $sessionId,
            ]);

            $result = $this->widgetService->processRegistration($gym, $request->registrationData($plan, $sessionId));

            // A rejected sign-up may be retried with the same key; a completed
            // one stays blocked for the TTL.
            if (isset($result['error'])) {
                Cache::forget($lockKey);

                return response()->json(['success' => false] + $result, 422);
            }

            return response()->json($result, 201);
        } catch (\Exception $e) {
            Cache::forget($lockKey);

            logger()->error('Widget API contract creation failed', [
                'gym_id' => $gym->id,
                'session_id' => $sessionId,
                'channel' => 'api',
                'error' => $e->getMessage(),
                'request_data' => $request->except(['iban', 'account_holder', 'password', 'birth_date', 'customer_ip']),
                'payment_method' => $request->payment_method,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Ein Fehler ist aufgetreten. Bitte versuche es erneut.',
                'error_code' => 'CREATION_FAILED',
            ], 500);
        }
    }

    /**
     * The gym authenticated by WidgetAuthMiddleware.
     *
     * @param  Request  $request  Request that passed WidgetAuthMiddleware
     * @return Gym The authenticated gym
     */
    private function gym(Request $request): Gym
    {
        return $request->attributes->get('gym');
    }
}
