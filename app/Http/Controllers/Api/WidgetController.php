<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Widget\StoreWidgetContractRequest;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\WidgetAnalytics;
use App\Models\WidgetRegistration;
use App\Services\WidgetCatalogService;
use App\Services\WidgetService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class WidgetController extends Controller
{
    public function __construct(
        private WidgetService $widgetService,
        private WidgetCatalogService $catalog,
    ) {}

    /**
     * Returns the rendered plan selection (step 1 of the embedded widget).
     *
     * Clears the widget session, because a new plan selection starts a new
     * sign-up.
     *
     * @param  Request  $request  Widget request with the X-Widget-Session header
     * @return JsonResponse The HTML and the number of plans
     */
    public function getPlansMarkup(Request $request)
    {
        $gym = $this->gymFromRequest($request);
        $sessionId = $request->header('X-Widget-Session');

        // A new plan selection starts over: clear the session data
        $this->cleanupWidgetSession($sessionId);

        $gymData = [
            'widget_settings' => $gym->widget_settings,
        ];

        $selectedContractIds = $gym->widget_settings['contracts']['selected_ids'] ?? [];
        $plans = $this->catalog->sellablePlans($gym);

        $html = view('widget.plans', compact('plans', 'gymData'))->render();

        return response()->json([
            'html' => $html,
            'success' => true,
            'session_cleaned' => true,
            'plans_count' => $plans->count(),
            'using_configured_plans' => ! empty($selectedContractIds),
        ]);
    }

    /**
     * Returns the rendered form for personal and payment data (step 2).
     *
     * @param  Request  $request  Widget request; the plan comes from the session or the plan_id input
     * @return JsonResponse The HTML, whether saved form data exists and the number of payment methods
     */
    public function getFormMarkup(Request $request)
    {
        $gym = $this->gymFromRequest($request);
        $sessionId = $request->header('X-Widget-Session');

        $paymentMethods = $this->catalog->paymentMethods($gym);

        $gymData = [
            'id' => $gym->id,
            'name' => $gym->name,
            'mandate_name' => $this->catalog->mandateName($gym, $paymentMethods),
            'creditor_identifier' => $gym->creditor_identifier,
            'mandate' => $this->catalog->mandateText($this->catalog->mandateName($gym, $paymentMethods), $gym->creditor_identifier),
            'widget_settings' => $gym->widget_settings,
            'payment_methods' => $paymentMethods,
        ];

        // Restore what the visitor already entered
        $savedFormData = $this->getWidgetSessionData($sessionId, 'form_data');
        $selectedPlan = $this->getWidgetSessionData($sessionId, 'selected_plan');

        $selectedPlan = $selectedPlan ?: $request->input('plan_id');
        $plan = null;

        if ($selectedPlan) {
            $plan = MembershipPlan::where('gym_id', $gym->id)
                ->where('id', $selectedPlan)
                ->sellable()
                ->first();
        }

        $html = view('widget.form', compact('plan', 'savedFormData', 'gymData'))->render();

        return response()->json([
            'html' => $html,
            'success' => true,
            'has_saved_data' => ! empty($savedFormData),
            'payment_methods_count' => count($paymentMethods),
        ]);
    }

    /**
     * Returns the rendered checkout summary (step 3) and its data.
     *
     * @param  Request  $request  Widget request with the X-Widget-Session header
     * @return JsonResponse The HTML and checkout_data (plan, add-ons, member, gym)
     */
    public function getCheckoutMarkup(Request $request)
    {
        $gym = $this->gymFromRequest($request);
        $sessionId = $request->header('X-Widget-Session');

        // Current session data
        $formData = $this->getWidgetSessionData($sessionId, 'form_data') ?: [];
        $selectedPlan = $this->getWidgetSessionData($sessionId, 'selected_plan');
        $selectedAddonIds = $this->getWidgetSessionData($sessionId, 'selected_addons') ?: [];

        $planData = [];
        $addons = [];
        if ($selectedPlan) {
            $plan = MembershipPlan::where('gym_id', $gym->id)
                ->where('id', $selectedPlan)
                ->sellable()
                ->with([
                    'addons' => fn ($query) => $query->where('is_active', true),
                    'discountPhases',
                ])
                ->first();

            if ($plan) {
                $planData = $this->catalog->planData($plan) + ['selected_at' => now()->toISOString()];
                $addons = $this->catalog->checkoutAddons($plan, $selectedAddonIds);
            }
        }

        $gymData = [
            'id' => $gym->id,
            'name' => $gym->name,
            'widget_settings' => $gym->widget_settings,
            'contracts_start_first_of_month' => $gym->contracts_start_first_of_month,
            'free_trial_membership_name' => $gym->free_trial_membership_name,
            'legal_urls' => $gym->getLegalUrlsArray(),
        ];

        $html = view('widget.checkout', compact('formData', 'planData', 'gymData', 'addons'))->render();

        return response()->json([
            'html' => $html,
            'success' => true,
            'checkout_data' => [
                'plan' => $planData,
                'addons' => $addons,
                'member' => $this->sanitizeFormDataForDisplay($formData),
                'gym' => $gymData,
            ],
        ]);
    }

    /**
     * Stores the form data of the embedded widget in the session cache.
     *
     * Sensitive fields such as the IBAN are never cached.
     *
     * @param  Request  $request  Request with form_data, selected_plan and selected_addons
     * @return JsonResponse The number of stored fields and the session id
     */
    public function saveFormData(Request $request)
    {
        $sessionId = $request->header('X-Widget-Session');

        if (! $sessionId) {
            return response()->json(['success' => false, 'error' => 'No session ID']);
        }

        $formData = $request->input('form_data', []);
        $selectedPlan = $request->input('selected_plan');

        // Never cache sensitive data
        $sanitizedData = $this->sanitizeFormDataForStorage($formData);

        // Store the session data (30 minutes TTL)
        $this->setWidgetSessionData($sessionId, 'form_data', $sanitizedData);

        if ($selectedPlan) {
            $this->setWidgetSessionData($sessionId, 'selected_plan', $selectedPlan);
        }

        $selectedAddons = array_map('intval', $request->input('selected_addons', []));
        $this->setWidgetSessionData($sessionId, 'selected_addons', $selectedAddons);

        return response()->json([
            'success' => true,
            'saved_fields' => count($sanitizedData),
            'session_id' => $sessionId,
        ]);
    }

    /**
     * Concludes a membership from the embedded widget: creates member,
     * membership, payment method and the consent log of the legal texts.
     * Mollie redirect methods return a checkout URL instead of completing the
     * payment. Deduplicated by the X-Widget-Session header.
     *
     * The REST API counterpart is Api\V1\MembershipSignupController::createContract.
     *
     * @param  StoreWidgetContractRequest  $request  Validated contract data
     * @return JsonResponse 200 with member, membership and next steps; 400, 422, 429 or 500 on errors
     */
    public function createContract(StoreWidgetContractRequest $request)
    {
        $gym = $request->gym();
        $sessionId = (string) $request->header('X-Widget-Session');

        if ($sessionId === '') {
            return response()->json([
                'success' => false,
                'error' => 'No session ID',
            ], 400);
        }

        $lockKey = "widget_session:{$sessionId}:submission_lock";

        // Cache::add is atomic - only one request can acquire the lock
        if (! $this->acquireSubmissionLock($lockKey, now()->addMinutes(5))) {
            return response()->json([
                'success' => false,
                'error' => 'Duplicate submission detected',
            ], 429);
        }

        try {
            $plan = $request->plan();

            // Reject an e-mail address that is already registered at this gym
            $existingMember = $this->widgetService->validateEmail($gym, $request->email);

            if (! $existingMember['valid']) {
                $this->clearSubmissionLock($lockKey);

                return response()->json([
                    'success' => false,
                    'error' => 'Diese E-Mail-Adresse ist bereits registriert.',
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

            // Clear the session after a completed sign-up (not for Mollie, the payment is still open)
            if (! isset($result['requires_payment']) || ! $result['requires_payment']) {
                $this->cleanupWidgetSession($sessionId);
            }

            // Release the submission lock
            $this->clearSubmissionLock($lockKey);

            return response()->json($result);

        } catch (\Exception $e) {
            // Release the submission lock so the sign-up can be retried
            $this->clearSubmissionLock($lockKey);

            logger()->error('Widget contract creation failed', [
                'gym_id' => $gym->id,
                'session_id' => $sessionId,
                'channel' => 'widget',
                'error' => $e->getMessage(),
                'request_data' => $request->except(['iban', 'account_holder', 'password', 'birth_date']),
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
     * Handles the return from the Mollie checkout and renders the result page.
     *
     * @param  Request  $request  The redirect request from Mollie
     * @param  int  $gymId  ID of the gym the payment belongs to
     * @param  string  $widgetSession  Widget session of the sign-up
     * @return Response The rendered result page
     */
    public function handleMollieReturn(Request $request, int $gymId, string $widgetSession)
    {
        try {
            $gym = Gym::findOrFail($gymId);
            $widgetRegistration = WidgetRegistration::where('form_data', 'like', '%"widget_session":"'.$widgetSession.'"%')->latest()->first();
            $paymentId = $widgetRegistration->payment_data['mollie_payment_id'] ?? false;

            if (! $paymentId) {
                return $this->renderMollieResult([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Fehlende Payment-ID.',
                ], $gym);
            }

            // Let the WidgetService process the payment status
            $result = $this->widgetService->processMollieReturn($gym, $widgetSession, $paymentId);

            // Track analytics
            $this->widgetService->trackEvent($gym, 'mollie_return_processed', 'payment_return', [
                'session_id' => $widgetSession,
                'payment_id' => $paymentId,
                'status' => $result['status'],
                'success' => $result['success'],
            ]);

            // Clear the session once the payment succeeded
            if ($result['success'] && $result['status'] === 'paid') {
                $this->cleanupWidgetSession($widgetSession);
            }

            return $this->renderMollieResult($result, $gym);

        } catch (\Exception $e) {
            Log::error('Mollie return handling failed', [
                'gym_id' => $gymId,
                'session_id' => $widgetSession,
                'error' => $e->getMessage(),
                'request' => $request->all(),
            ]);

            return $this->renderMollieResult([
                'success' => false,
                'status' => 'error',
                'message' => 'Fehler bei der Zahlungsverarbeitung.',
            ], Gym::find($gymId));
        }
    }

    /**
     * Renders the result page shown after the Mollie checkout.
     *
     * @param  array<string, mixed>  $result  Result of the payment processing (success, status, message)
     * @param  Gym|null  $gym  The gym, if it could be resolved
     * @return Response The rendered HTML page
     */
    private function renderMollieResult(array $result, ?Gym $gym): Response
    {
        $gymData = $gym ? [
            'id' => $gym->id,
            'name' => $gym->name,
            'widget_settings' => $gym->widget_settings ?? [],
        ] : null;

        $html = view('widget.mollie-result', compact('result', 'gymData'))->render();

        return response($html);
    }

    /**
     * Returns the status of a Mollie payment (polled by the embedded widget).
     *
     * @param  Request  $request  Request with payment_id and the X-Widget-Session header
     * @return JsonResponse The processed payment status
     */
    public function checkMolliePaymentStatus(Request $request)
    {
        try {
            $gym = $this->gymFromRequest($request);
            $widgetSession = $request->header('X-Widget-Session');
            $paymentId = $request->input('payment_id');

            if (! $paymentId) {
                return response()->json(['error' => 'Payment ID required'], 400);
            }

            $widgetRegistration = WidgetRegistration::where('form_data', 'like', '%"widget_session":"'.$widgetSession.'"%')->select('session_id')->latest()->first();
            $sessionId = $widgetRegistration->session_id ?? 'unknown';

            $result = $this->widgetService->processMollieReturn($gym, $sessionId, $paymentId, sendNotifications: false);

            return response()->json($result);

        } catch (\Exception $e) {
            Log::error('Mollie payment status check failed', [
                'error' => $e->getMessage(),
                'payment_id' => $request->input('payment_id'),
            ]);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Status konnte nicht abgerufen werden.',
            ], 500);
        }
    }

    /**
     * The gym authenticated by WidgetAuthMiddleware (public key).
     *
     * @param  Request  $request  Request that passed WidgetAuthMiddleware
     * @return Gym The authenticated gym
     */
    private function gymFromRequest(Request $request): Gym
    {
        return $request->attributes->get('gym');
    }

    /**
     * ID of the gym authenticated by WidgetAuthMiddleware.
     *
     * @param  Request  $request  Request that passed WidgetAuthMiddleware
     * @return int The gym id
     */
    private function getGymIdFromRequest(Request $request): int
    {
        return $this->gymFromRequest($request)->id;
    }

    /**
     * Clears all data of a widget session under an atomic lock, so that it
     * is removed consistently.
     *
     * @param  string|null  $sessionId  Widget session id; nothing happens without one
     * @return bool Whether the data was cleared
     */
    private function cleanupWidgetSession(?string $sessionId): bool
    {
        if (! $sessionId) {
            return false;
        }

        $lockKey = "lock:widget_session:{$sessionId}:cleanup";
        $lock = Cache::lock($lockKey, 10);

        try {
            if ($lock->block(5)) {
                $keys = [
                    "widget_session:{$sessionId}:form_data",
                    "widget_session:{$sessionId}:selected_plan",
                    "widget_session:{$sessionId}:step",
                    "widget_session:{$sessionId}:validation_errors",
                    "widget_session:{$sessionId}:submission_lock",
                ];

                foreach ($keys as $key) {
                    Cache::forget($key);
                }

                logger()->debug('Widget session cleaned up', ['session_id' => $sessionId]);

                return true;
            }

            Log::warning('Failed to acquire cleanup lock for widget session', [
                'session_id' => $sessionId,
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Stores a value of a widget session under an atomic lock, which prevents
     * race conditions between concurrent writes.
     *
     * @param  string  $sessionId  Widget session id
     * @param  string  $key  Name of the value, e.g. form_data
     * @param  mixed  $value  Value to store (30 minutes TTL)
     * @return bool Whether the lock was acquired and the value stored
     */
    private function setWidgetSessionData(string $sessionId, string $key, $value): bool
    {
        $cacheKey = "widget_session:{$sessionId}:{$key}";
        $lock = Cache::lock("lock:{$cacheKey}", 10); // 10 second lock timeout

        try {
            // Block for up to 5 seconds waiting for lock
            if ($lock->block(5)) {
                Cache::put($cacheKey, $value, now()->addMinutes(30));

                return true;
            }

            Log::warning('Failed to acquire cache lock for widget session', [
                'session_id' => $sessionId,
                'key' => $key,
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Reads a value of a widget session.
     *
     * @param  string|null  $sessionId  Widget session id; null without one
     * @param  string  $key  Name of the value, e.g. form_data
     * @return mixed The stored value or null
     */
    private function getWidgetSessionData(?string $sessionId, string $key)
    {
        if (! $sessionId) {
            return null;
        }

        return Cache::get("widget_session:{$sessionId}:{$key}");
    }

    /**
     * Atomically update widget session data using a callback.
     * Useful for read-modify-write operations.
     *
     * @param  string  $sessionId  Widget session id
     * @param  string  $key  Name of the value
     * @param  callable  $callback  Receives the current value and returns the new one
     * @return bool Whether the lock was acquired and the value stored
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.41')]
    private function updateWidgetSessionData(string $sessionId, string $key, callable $callback): bool
    {
        $cacheKey = "widget_session:{$sessionId}:{$key}";
        $lock = Cache::lock("lock:{$cacheKey}", 10);

        try {
            if ($lock->block(5)) {
                $currentValue = Cache::get($cacheKey);
                $newValue = $callback($currentValue);
                Cache::put($cacheKey, $newValue, now()->addMinutes(30));

                return true;
            }

            Log::warning('Failed to acquire cache lock for widget session update', [
                'session_id' => $sessionId,
                'key' => $key,
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Atomically acquire submission lock to prevent duplicate submissions.
     * Uses Cache::add() which only sets the value if the key doesn't exist (atomic operation).
     *
     * @param  string  $lockKey  Cache key of the lock of the widget session
     * @param  \DateTimeInterface  $ttl  When the lock expires
     * @return bool True if lock was acquired (no duplicate), false if already locked (duplicate)
     */
    private function acquireSubmissionLock(string $lockKey, \DateTimeInterface $ttl): bool
    {
        // Cache::add is atomic - returns true only if key didn't exist and was set
        return Cache::add(
            $lockKey,
            [
                'locked_at' => now()->toISOString(),
                'pid' => getmypid(),
            ],
            $ttl
        );
    }

    /**
     * Releases a submission lock.
     *
     * @param  string  $lockKey  Cache key of the lock
     */
    private function clearSubmissionLock(string $lockKey): void
    {
        Cache::forget($lockKey);
    }

    /**
     * Reduces form data to the fields that may be cached.
     *
     * @param  array<string, mixed>  $data  Form data from the widget
     * @return array<string, mixed> The non-empty allowed fields
     */
    private function sanitizeFormDataForStorage(array $data): array
    {
        // Never cache sensitive data
        $allowedFields = [
            'first_name',
            'last_name',
            'email',
            'phone',
            'address',
            'address_addition',
            'city',
            'postal_code',
            'country',
            'birth_date',
            'payment_method',
        ];

        $sanitized = [];
        foreach ($allowedFields as $field) {
            if (isset($data[$field]) && ! empty($data[$field])) {
                $sanitized[$field] = $data[$field];
            }
        }

        return $sanitized;
    }

    /**
     * Prepares form data for display in the checkout; the IBAN is masked.
     *
     * @param  array<string, mixed>  $data  Form data from the session
     * @return array<string, mixed> The fields to display
     */
    private function sanitizeFormDataForDisplay(array $data): array
    {
        $displayData = [];

        // Standard fields
        $fields = [
            'first_name', 'last_name', 'email', 'phone',
            'address', 'address_addition', 'city', 'postal_code',
            'salutation', 'fitness_goals',
        ];

        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $displayData[$field] = $data[$field];
            }
        }

        // Mask the IBAN for display
        if (isset($data['iban'])) {
            $iban = $data['iban'];
            $displayData['iban'] = strlen($iban) > 8 ?
                substr($iban, 0, 4).'****'.substr($iban, -4) :
                '****';
        }

        return $displayData;
    }

    /**
     * Records an analytics event of the embedded widget.
     *
     * @param  Request  $request  Request with event_type, step, data and session_id
     * @return JsonResponse Always success, so that the widget keeps working when tracking fails
     */
    public function trackAnalytics(Request $request)
    {
        $gymId = $this->getGymIdFromRequest($request);

        if (! $gymId) {
            return response()->json([
                'success' => false,
                'error' => 'Gym not found',
            ], 400);
        }

        // Validate the analytics data
        $validator = Validator::make($request->all(), [
            'event_type' => 'required|string|max:50',
            'step' => 'nullable|string|max:50',
            'data' => 'nullable|array',
            'session_id' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Create the analytics event
            $analytics = WidgetAnalytics::create([
                'gym_id' => $gymId,
                'event_type' => $request->input('event_type'),
                'step' => $request->input('step'),
                'data' => $request->input('data', []),
                'session_id' => $request->input('session_id'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'referrer' => $request->header('referer'),
                'created_at' => Carbon::now(),
            ]);

            return response()->json([
                'success' => true,
                'event_id' => $analytics->id,
            ]);

        } catch (\Exception $e) {
            // Log the error, but do not pass it to the client
            logger()->error('Widget Analytics Error: '.$e->getMessage(), [
                'gym_id' => $gymId,
                'event_type' => $request->input('event_type'),
                'ip' => $request->ip(),
            ]);

            // Always return success=true so the widget keeps working
            return response()->json(['success' => true]);
        }
    }

    /**
     * Returns analytics statistics of the widget.
     *
     * @param  Request  $request  Request authenticated by WidgetAuthMiddleware
     * @param  int|null  $gymId  Gym id; defaults to the authenticated gym
     * @return JsonResponse The statistics
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function getAnalyticsStats(Request $request, $gymId = null)
    {
        $gymId = $gymId ?: $this->getGymIdFromRequest($request);

        if (! $gymId) {
            return response()->json(['error' => 'Gym not found'], 400);
        }

        $days = $request->input('days', 30);
        $startDate = Carbon::now()->subDays($days);

        try {
            $stats = [
                'events' => WidgetAnalytics::where('gym_id', $gymId)
                    ->where('created_at', '>=', $startDate)
                    ->selectRaw('event_type, COUNT(*) as count')
                    ->groupBy('event_type')
                    ->get()
                    ->pluck('count', 'event_type'),

                'daily_events' => WidgetAnalytics::where('gym_id', $gymId)
                    ->where('created_at', '>=', $startDate)
                    ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
                    ->groupBy('date')
                    ->orderBy('date')
                    ->get(),

                'conversion_funnel' => $this->getConversionFunnel($gymId, $startDate),

                'popular_plans' => $this->getPopularPlans($gymId, $startDate),

                // Mollie-specific statistics
                'mollie_stats' => $this->getMollieStats($gymId, $startDate),
            ];

            return response()->json([
                'success' => true,
                'stats' => $stats,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Could not retrieve analytics',
            ], 500);
        }
    }

    /**
     * Calculates the conversion funnel (unique sessions per step).
     *
     * @param  int  $gymId  Gym id
     * @param  \DateTimeInterface|string  $startDate  Start of the period
     * @return array<string, int> Number of sessions per funnel step
     */
    private function getConversionFunnel($gymId, $startDate)
    {
        $events = WidgetAnalytics::where('gym_id', $gymId)
            ->where('created_at', '>=', $startDate)
            ->whereIn('event_type', ['view', 'plan_selected', 'form_started', 'form_completed', 'registration_completed', 'mollie_payment_completed'])
            ->selectRaw('event_type, COUNT(DISTINCT session_id) as unique_sessions')
            ->groupBy('event_type')
            ->get()
            ->pluck('unique_sessions', 'event_type');

        return [
            'views' => $events->get('view', 0),
            'plan_selections' => $events->get('plan_selected', 0),
            'form_starts' => $events->get('form_started', 0),
            'form_completions' => $events->get('form_completed', 0),
            'registrations' => $events->get('registration_completed', 0),
            'mollie_payments' => $events->get('mollie_payment_completed', 0),
        ];
    }

    /**
     * Determines the most often selected plans.
     *
     * @param  int  $gymId  Gym id
     * @param  \DateTimeInterface|string  $startDate  Start of the period
     * @return Collection<int, WidgetAnalytics> Up to 10 plans with their number of selections
     */
    private function getPopularPlans($gymId, $startDate)
    {
        return WidgetAnalytics::where('gym_id', $gymId)
            ->where('created_at', '>=', $startDate)
            ->where('event_type', 'plan_selected')
            ->whereNotNull('data->plan_id')
            ->selectRaw('JSON_UNQUOTE(JSON_EXTRACT(data, "$.plan_id")) as plan_id, COUNT(*) as selections')
            ->groupBy('plan_id')
            ->orderBy('selections', 'desc')
            ->limit(10)
            ->get();
    }

    /**
     * Mollie-specific statistics per payment method.
     *
     * @param  int  $gymId  Gym id
     * @param  \DateTimeInterface|string  $startDate  Start of the period
     * @return array<string, mixed> Statistics per payment method
     */
    private function getMollieStats($gymId, $startDate)
    {
        $molliePayments = Payment::where('gym_id', $gymId)
            ->where('created_at', '>=', $startDate)
            ->selectRaw('
                method,
                status,
                COUNT(*) as count,
                SUM(amount) as total_amount,
                AVG(amount) as avg_amount
            ')
            ->groupBy('method', 'status')
            ->get();

        // Performance per payment method
        $methodStats = $molliePayments->groupBy('method')->map(function ($payments, $method) {
            $total = $payments->sum('count');
            $paid = $payments->where('status', 'paid')->sum('count');
            $pending = $payments->where('status', 'pending')->sum('count');
            $failed = $payments->where('status', 'failed')->sum('count');

            return [
                'method' => $method,
                'total_payments' => $total,
                'paid' => $paid,
                'pending' => $pending,
                'failed' => $failed,
                'success_rate' => $total > 0 ? round(($paid / $total) * 100, 2) : 0,
                'total_amount' => $payments->sum('total_amount'),
                'avg_amount' => $payments->avg('avg_amount'),
            ];
        });

        return [
            'total_payments' => $molliePayments->sum('count'),
            'total_amount' => $molliePayments->sum('total_amount'),
            'avg_amount' => $molliePayments->avg('avg_amount'),
            'method_breakdown' => $methodStats->values(),
            'overall_success_rate' => $molliePayments->sum('count') > 0
                ? round(($molliePayments->where('status', 'paid')->sum('count') / $molliePayments->sum('count')) * 100, 2)
                : 0,
        ];
    }
}
