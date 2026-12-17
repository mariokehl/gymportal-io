<?php

namespace App\Services;

use App\Dto\PaymentCreationResult;
use App\Events\MemberRegistered;
use App\Events\MembershipActivated;
use App\Mail\Dispatching\MemberMailDispatcher;
use App\Mail\SepaMandateRequiredMail;
use App\Models\ContractConsent;
use App\Models\FraudCheck;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\WidgetAnalytics;
use App\Models\WidgetRegistration;
use App\Services\Fraud\FraudDetectionService;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WidgetService
{
    public function __construct(
        private readonly MemberMailDispatcher $mailDispatcher,
    ) {}

    /**
     * Starts a widget registration: stores a pending WidgetRegistration and
     * tracks the start of the sign-up.
     *
     * @param  Gym  $gym  The gym the visitor signs up with
     * @param  array<string, mixed>  $data  plan_id, first_name, last_name, widget_session and optional session_id/referrer
     * @return WidgetRegistration The pending registration
     */
    public function initializeRegistration(Gym $gym, array $data): WidgetRegistration
    {
        $registration = WidgetRegistration::create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $data['plan_id'],
            'session_id' => $data['session_id'] ?? session()->getId(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'referrer' => $data['referrer'] ?? null,
            'form_data' => $data,
            'status' => 'pending',
            'started_at' => Carbon::now(),
        ]);

        $this->trackEvent($gym, 'registration_started', 'form', [
            'plan_id' => $data['plan_id'],
            'registration_id' => $registration->id,
        ]);

        return $registration;
    }

    /**
     * Processes a complete registration: fraud check, member, payment method,
     * membership (with an optional free period), consent log, payments and
     * add-ons. For Mollie redirect methods a payment is created and its
     * checkout URL returned instead.
     *
     * @param  Gym  $gym  The gym the member signs up with
     * @param  array<string, mixed>  $data  Validated registration data incl. payment_method, widget_session,
     *                                      legal_consents and consent_* context
     * @return array<string, mixed> The response for the widget API (member, membership, plan, next steps)
     *                              or ['error' => …] when the sign-up was rejected
     *
     * @throws \Exception When creating the records fails; the transaction is rolled back
     */
    public function processRegistration(Gym $gym, array $data): array
    {
        DB::beginTransaction();

        try {
            $requiresMollieCheckout = $this->requiresMollieCheckout($data['payment_method']);

            $birthDate = null;

            if (! empty($data['birth_date'])) {
                try {
                    $birthDate = Carbon::parse($data['birth_date']);
                } catch (InvalidFormatException $e) {
                    return [
                        'error' => 'Ungültiges Datumsformat',
                        'data' => $data,
                    ];
                }
            }

            // Fraud prevention: check the registration data against the blocklist
            $fraudResult = app(FraudDetectionService::class)->checkRegistration($gym->id, $data);

            if ($fraudResult->isBlocked()) {
                DB::rollBack();

                Log::warning('Widget-Registrierung durch Fraud Detection blockiert', [
                    'gym_id' => $gym->id,
                    'email' => $data['email'] ?? null,
                    'score' => $fraudResult->score,
                ]);

                return [
                    'error' => 'Die Registrierung konnte leider nicht abgeschlossen werden. '
                             .'Bitte wende dich direkt an das Studio.',
                ];
            }

            $member = Member::create([
                'gym_id' => $gym->id,
                'member_number' => MemberService::generateMemberNumber($gym, 'W'),
                'salutation' => $data['salutation'] ?? null,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'birth_date' => $birthDate ?? null,
                'address' => $data['address'] ?? null,
                'address_addition' => $data['address_addition'] ?? null,
                'city' => $data['city'] ?? null,
                'postal_code' => $data['postal_code'] ?? null,
                'country' => $data['country'] ?? 'DE',
                'voucher_code' => $data['voucher_code'] ?? null,
                'fitness_goals' => $data['fitness_goals'] ?? null,
                'status' => $this->determineMemberStatus($data['payment_method']),
                'joined_date' => now(),
                'registration_source' => 'widget',
                'widget_data' => [
                    'session_id' => $data['widget_session'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'registration_ip' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                    'registered_at' => now()->toISOString(),
                ],
            ]);

            // Link the fraud check to the member (audit trail)
            if ($fraudResult->fraudCheckId) {
                FraudCheck::where('id', $fraudResult->fraudCheckId)
                    ->update(['member_id' => $member->id]);
            }

            // Flagged: keep the member pending until staff review it
            if ($fraudResult->isFlagged()) {
                $member->update(['status' => 'pending']);
            }

            $plan = MembershipPlan::findOrFail($data['plan_id']);

            $paymentMethod = $this->createPaymentMethod($member, $data);

            // Create the membership (with an optional free period)
            $membershipResult = $this->createMembershipWithOptionalFreePeriod($member, $plan, $data['payment_method']);
            $membership = $membershipResult['membership'];
            $freeMembership = $membershipResult['free_membership'];

            $registration = WidgetRegistration::where('gym_id', $gym->id)
                ->where('session_id', session()->getId())
                ->where('status', 'pending')
                ->latest()
                ->first();

            if ($registration) {
                $registrationUpdate = [
                    'member_id' => $member->id,
                    'status' => $requiresMollieCheckout ? 'pending' : 'completed',
                    'completed_at' => $requiresMollieCheckout ? null : Carbon::now(),
                ];

                // Persist the selected add-ons for the Mollie checkout so they can
                // be billed in processMollieReturn() once the payment succeeds.
                if ($requiresMollieCheckout) {
                    $registrationUpdate['form_data'] = array_merge(
                        $registration->form_data ?? [],
                        ['selected_addons' => array_map('intval', $data['selected_addons'] ?? [])]
                    );
                }

                $registration->update($registrationUpdate);
            }

            // Consent log of the legal texts (both payment paths)
            app(ContractConsentService::class)->record($gym, $member, $membership, $data['legal_consents'] ?? null, [
                'channel' => $data['consent_channel'] ?? ContractConsent::CHANNEL_WIDGET,
                'ip_address' => $data['consent_ip_address'] ?? request()->ip(),
                'user_agent' => $data['consent_user_agent'] ?? request()->userAgent(),
                'plan_id' => $plan->id,
                'widget_registration_id' => $registration?->id,
            ]);

            if ($requiresMollieCheckout) {
                $mollieResult = $this->createMolliePayment($member, $plan, $membership, $data);

                DB::commit();

                return [
                    'success' => true,
                    'requires_payment' => true,
                    'session_id' => session()->getId(),
                    'payment_provider' => 'mollie',
                    'checkout_url' => $mollieResult['checkout_url'],
                    'payment_id' => $mollieResult['payment_id'],
                    'member' => [
                        'id' => $member->id,
                        'member_number' => $member->member_number,
                        'first_name' => $member->first_name,
                        'last_name' => $member->last_name,
                        'email' => $member->email,
                        'status' => $member->status,
                    ],
                    'membership' => [
                        'id' => $membership->id,
                        'status' => $membership->status,
                        'start_date' => $membership->start_date->format('d.m.Y'),
                        'payment_method' => $membership->payment_method,
                    ],
                    'plan' => [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'price' => $plan->price,
                    ],
                    'next_steps' => [
                        'title' => 'Zahlung abschließen',
                        'description' => 'Sie werden zur sicheren Zahlung weitergeleitet.',
                        'action_required' => true,
                        'payment_method' => $data['payment_method'],
                    ],
                ];
            }

            $paymentResult = $this->createPayment($member, $plan, $membership, $paymentMethod);

            // Bill add-ons once at the start of the contract term
            $this->attachAndBillAddons($member, $plan, $membership, $data, $paymentMethod);

            $this->trackEvent($gym, 'registration_completed', 'checkout', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'plan_id' => $plan->id,
                'registration_id' => $registration?->id,
                'payment_method' => $data['payment_method'],
            ]);

            DB::commit();

            MemberRegistered::dispatch(
                $member,
                $membership,
                $gym,
                'widget',
                [
                    'payment_method' => $paymentMethod,
                    'session_id' => $data['session_id'] ?? null,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]
            );

            $membership->refresh();
            app(MemberService::class)->sendWelcomeEmail($member, $gym, $membership->contract_file_path);

            // The SEPA mandate is currently not sent automatically.
            // Later: for standard SEPA direct debit, staff will send the mandate manually from the
            // backend via the "Mandat versenden" button (the button has no function yet).
            if ($paymentMethod && $paymentMethod->requiresSepaMandate()) {
                $this->handleSepaMandate($member, $paymentMethod, $gym);
            }

            $response = [
                'success' => true,
                'requires_payment' => false,
                'session_id' => session()->getId(),
                'member' => [
                    'id' => $member->id,
                    'member_number' => $member->member_number,
                    'first_name' => $member->first_name,
                    'last_name' => $member->last_name,
                    'email' => $member->email,
                    'status' => $member->status,
                ],
                'membership' => [
                    'id' => $membership->id,
                    'status' => $membership->status,
                    'start_date' => $membership->start_date->format('d.m.Y'),
                    'payment_method' => $membership->payment_method,
                ],
                'plan' => [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'price' => $plan->price,
                ],
                'payments' => $paymentResult->toArray(),
                'next_steps' => $this->getNextSteps($data['payment_method'], $member, $paymentMethod),
            ];

            if ($paymentMethod) {
                $response['payment_method_id'] = $paymentMethod->id;
            }

            if ($paymentMethod && $paymentMethod->requiresSepaMandate()) {
                $response['sepa_mandate'] = [
                    'reference' => $paymentMethod->sepa_mandate_reference,
                    'status' => $paymentMethod->sepa_mandate_status,
                    'acknowledged_online' => $paymentMethod->sepa_mandate_acknowledged,
                    'next_steps' => [
                        'signature_required' => true,
                        'method' => 'paper',
                        'deadline' => now()->addDays(14)->format('d.m.Y'),
                    ],
                ];
            }

            // Add the free period, if there is one
            if ($freeMembership) {
                $response['free_period'] = [
                    'membership_id' => $freeMembership->id,
                    'name' => $freeMembership->membershipPlan->name,
                    'start_date' => $freeMembership->start_date->format('d.m.Y'),
                    'end_date' => $freeMembership->end_date->format('d.m.Y'),
                    'paid_membership_start' => $membership->start_date->format('d.m.Y'),
                ];
            }

            return $response;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Widget-Registrierung fehlgeschlagen', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
                'data' => $data,
            ]);

            $this->trackEvent($gym, 'registration_failed', 'form', [
                'error' => $e->getMessage(),
                'data' => $data,
            ]);

            throw $e;
        }
    }

    /**
     * Whether the payment method needs a Mollie checkout (redirect).
     * Mollie direct debit works without one.
     *
     * @param  string  $paymentMethod  Payment method key, e.g. mollie_creditcard
     * @return bool True for Mollie methods other than direct debit
     */
    private function requiresMollieCheckout(string $paymentMethod): bool
    {
        return str_starts_with($paymentMethod, 'mollie_') && $paymentMethod !== 'mollie_directdebit';
    }

    /**
     * Creates the first Mollie payment (first fee plus setup fee) and returns
     * its checkout URL.
     *
     * @param  Member  $member  The new member
     * @param  MembershipPlan  $plan  The chosen plan
     * @param  Membership  $membership  The new membership
     * @param  array<string, mixed>  $data  Registration data incl. payment_method and widget_session
     * @return array{checkout_url: string, payment_id: string, amount: float}
     */
    private function createMolliePayment(Member $member, MembershipPlan $plan, Membership $membership, array $data): array
    {
        $mollieService = app(MollieService::class);
        $gym = $member->gym;

        $mollieCustomer = $mollieService->createCustomer($gym, $member->fullName(), $member->email);

        $mollieService->storeMolliePaymentMethod($member, $data['payment_method'], $mollieCustomer->id, null);

        // The membership fee follows the discount frozen onto this contract;
        // the setup fee is a one-off and is never discounted.
        $discountedPrice = app(MembershipDiscountService::class)
            ->priceFor($membership, $membership->start_date);

        $amount = (float) ($discountedPrice ?? $plan->price);
        $description = "1. Mitgliedsbeitrag: {$plan->name}";

        if ($plan->setup_fee > 0) {
            $amount += (float) $plan->setup_fee;
            $description = 'Aktivierungsgebühr + '.$description;
        }

        $paymentData = [
            'amount' => number_format($amount, 2, '.', ''),
            'description' => $description,
            'redirectUrl' => route('widget.mollie.return', [
                'gym' => $gym->id,
                'session' => $data['widget_session'],
            ]),
            'method' => $data['payment_method'],
            'metadata' => [
                'gym_id' => $gym->id,
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'plan_id' => $plan->id,
                'widget_session' => $data['widget_session'],
                'source' => 'widget',
            ],
        ];
        $molliePayment = $mollieService->createFirstPayment($gym, $mollieCustomer->id, $paymentData);

        $widgetRegistration = WidgetRegistration::where('form_data', 'like', '%"widget_session":"'.$data['widget_session'].'"%')->latest()->first();

        WidgetRegistration::where('id', $widgetRegistration->id)
            ->update([
                'payment_data' => [
                    'mollie_customer_id' => $mollieCustomer->id,
                    'mollie_payment_id' => $molliePayment->id,
                ],
                'updated_at' => now(),
            ]);

        $this->trackEvent($gym, 'mollie_payment_created', 'payment', [
            'member_id' => $member->id,
            'membership_id' => $membership->id,
            'plan_id' => $plan->id,
            'payment_method' => $data['payment_method'],
            'amount' => $amount,
            'mollie_payment_id' => $molliePayment->id,
        ]);

        return [
            'checkout_url' => $molliePayment->getCheckoutUrl(),
            'payment_id' => $molliePayment->id,
            'amount' => $amount,
        ];
    }

    /**
     * Processes the status of a Mollie payment after the checkout: activates
     * the membership when it was paid and bills the selected add-ons.
     *
     * @param  Gym  $gym  The gym the payment belongs to
     * @param  string  $sessionId  Session id of the widget registration
     * @param  string  $paymentId  Mollie payment id
     * @param  bool  $sendNotifications  Whether to send the welcome e-mail and dispatch MemberRegistered
     * @return array<string, mixed> success, status and message for the widget
     */
    public function processMollieReturn(Gym $gym, string $sessionId, string $paymentId, bool $sendNotifications = true): array
    {
        $mollieService = app(MollieService::class);

        try {
            $molliePayment = $mollieService->getPayment($gym, $paymentId);

            $localPayment = Payment::where('mollie_payment_id', $paymentId)
                ->where('gym_id', $gym->id)
                ->first();

            if (! $localPayment) {
                throw new \Exception('Payment reference not found');
            }

            $member = $localPayment->member;
            $membership = $localPayment->membership;

            $localPayment->update([
                'mollie_status' => $molliePayment->status,
                'paid_date' => $molliePayment->isPaid() ? now() : null,
            ]);

            if ($molliePayment->isPaid()) {
                // Do not activate a member flagged by fraud detection; staff must approve manually
                $hasFraudFlag = FraudCheck::where('member_id', $member->id)
                    ->where('action', 'flagged')
                    ->exists();

                if (! $hasFraudFlag) {
                    $member->update(['status' => 'active']);
                    $membership->update(['status' => 'active']);
                }

                WidgetRegistration::where('gym_id', $gym->id)
                    ->where('session_id', $sessionId)
                    ->update([
                        'status' => 'completed',
                        'completed_at' => now(),
                    ]);

                $paymentMethod = $mollieService->activateMolliePaymentMethod($gym, $member->id, $localPayment->payment_method);

                // The membership was activated: dispatch the event (contract creation etc.)
                MembershipActivated::dispatch($membership);

                // Bill add-ons once, unless this has already happened
                if ($membership->addons()->count() === 0) {
                    $registration = WidgetRegistration::where('gym_id', $gym->id)
                        ->where('session_id', $sessionId)
                        ->latest()
                        ->first();

                    $selectedAddons = $registration->form_data['selected_addons'] ?? [];

                    $this->attachAndBillAddons(
                        $member,
                        $membership->membershipPlan,
                        $membership,
                        ['selected_addons' => $selectedAddons],
                        $member->defaultPaymentMethod
                    );
                }

                if ($sendNotifications) {
                    $contractPath = null;
                    if ($gym->isOnlineContractEnabled()) {
                        $membership->refresh();
                        $contractPath = $membership->contract_file_path;
                    }

                    MemberRegistered::dispatch(
                        $member,
                        $membership,
                        $gym,
                        'widget',
                        [
                            'payment_method' => $paymentMethod,
                            'session_id' => $sessionId,
                            'ip_address' => request()->ip(),
                            'user_agent' => request()->userAgent(),
                        ]
                    );

                    app(MemberService::class)->sendWelcomeEmail($member, $gym, $contractPath);
                }

                $this->trackEvent($gym, 'mollie_payment_completed', 'payment_success', [
                    'member_id' => $member->id,
                    'membership_id' => $membership->id,
                    'payment_method' => $localPayment->method,
                    'amount' => $localPayment->amount,
                    'mollie_payment_id' => $paymentId,
                ]);

                return [
                    'success' => true,
                    'status' => 'paid',
                    'message' => 'Zahlung erfolgreich! Ihre Mitgliedschaft ist jetzt aktiv.',
                    'member' => [
                        'id' => $member->id,
                        'member_number' => $member->member_number,
                        'status' => $member->status,
                    ],
                    'membership' => [
                        'id' => $membership->id,
                        'status' => $membership->status,
                    ],
                    'next_steps' => [
                        'title' => 'Willkommen im Studio!',
                        'description' => 'Sie erhalten eine Bestätigungs-E-Mail.',
                        'action_required' => false,
                    ],
                ];

            } elseif ($molliePayment->isCanceled() || $molliePayment->isExpired()) {
                $this->trackEvent($gym, 'mollie_payment_failed', 'payment_failed', [
                    'member_id' => $member->id,
                    'reason' => $molliePayment->status,
                    'mollie_payment_id' => $paymentId,
                ]);

                return [
                    'success' => false,
                    'status' => $molliePayment->status,
                    'message' => 'Die Zahlung wurde abgebrochen oder ist abgelaufen.',
                    'retry_possible' => true,
                ];

            } else {
                return [
                    'success' => true,
                    'status' => 'pending',
                    'message' => 'Ihre Zahlung wird noch verarbeitet.',
                    'check_again' => true,
                ];
            }

        } catch (\Exception $e) {
            Log::error('Mollie payment return processing failed', [
                'gym_id' => $gym->id,
                'session_id' => $sessionId,
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status' => 'error',
                'message' => 'Fehler bei der Zahlungsverarbeitung.',
                'retry_possible' => true,
            ];
        }
    }

    /**
     * Creates the payment method record for the chosen payment method.
     * Mollie redirect methods get theirs after the checkout.
     *
     * @param  Member  $member  The new member
     * @param  array<string, mixed>  $data  Registration data incl. payment_method, iban, account_holder
     *                                      and sepa_mandate_acknowledged
     * @return PaymentMethod|null The created payment method, or null for Mollie redirect and unknown methods
     */
    private function createPaymentMethod(Member $member, array $data): ?PaymentMethod
    {
        $paymentMethod = $data['payment_method'];
        $createdPaymentMethod = null;

        if ($this->requiresMollieCheckout($paymentMethod)) {
            return null;
        }

        switch ($paymentMethod) {
            case 'sepa_direct_debit':
                $createdPaymentMethod = PaymentMethod::createSepaPaymentMethod(
                    $member,
                    $data['sepa_mandate_acknowledged'] ?? false,
                    $paymentMethod,
                    $data['iban'] ?? null,
                    $data['account_holder'] ?? null
                );
                if ($data['sepa_mandate_acknowledged']) {
                    $createdPaymentMethod->markSepaMandateAsSigned();
                    $createdPaymentMethod->activateSepaMandate();
                }
                break;

            case 'mollie_directdebit':
                $createdPaymentMethod = PaymentMethod::createSepaPaymentMethod(
                    $member,
                    $data['sepa_mandate_acknowledged'] ?? false,
                    $paymentMethod,
                    $data['iban'] ?? null,
                    $data['account_holder'] ?? null
                );
                break;

            case 'cash':
            case 'banktransfer':
            case 'invoice':
            case 'standingorder':
                $createdPaymentMethod = PaymentMethod::create([
                    'member_id' => $member->id,
                    'type' => $paymentMethod,
                    'status' => 'active',
                    'is_default' => true,
                ]);
                break;

            default:
                break;
        }

        if ($createdPaymentMethod) {
            $this->trackPaymentMethodCreation($data['widget_session'], $createdPaymentMethod, $member->gym);
        }

        return $createdPaymentMethod;
    }

    /**
     * Creates the membership, with an optional free period before it.
     *
     * @param  Member  $member  The new member
     * @param  MembershipPlan  $plan  The chosen plan
     * @param  string  $paymentMethod  Payment method key; determines the initial status
     * @return array{membership: Membership, free_membership: ?Membership}
     */
    private function createMembershipWithOptionalFreePeriod(Member $member, MembershipPlan $plan, string $paymentMethod): array
    {
        $memberService = app(MemberService::class);
        $startDate = Carbon::parse($member->joined_date);

        // Create the membership with an optional free period
        $result = $memberService->createMembershipWithFreePeriod(
            $member,
            $plan,
            $startDate,
            $this->determineMembershipStatus($paymentMethod, null),
            false // The widget never starts immediately; it always uses the free period when that option is enabled
        );

        return $result;
    }

    /**
     * Creates the pending first payment and, if the plan has one, the setup
     * fee payment.
     *
     * @param  Member  $member  The new member
     * @param  MembershipPlan  $plan  The chosen plan
     * @param  Membership  $membership  The new membership
     * @param  PaymentMethod|null  $paymentMethod  Payment method the payments are collected with
     * @return PaymentCreationResult The created setup fee and first payment
     */
    private function createPayment(
        Member $member,
        MembershipPlan $plan,
        Membership $membership,
        ?PaymentMethod $paymentMethod = null
    ): PaymentCreationResult {
        $paymentService = app(PaymentService::class);

        $setupPayment = null;
        if ($plan->setup_fee > 0) {
            $setupPayment = $paymentService->createSetupFeePayment(
                $member,
                $membership,
                $paymentMethod
            );
        }

        $initialPayment = $paymentService->createPendingPayment(
            $member,
            $membership,
            $paymentMethod
        );

        return new PaymentCreationResult(
            setupPayment: $setupPayment,
            initialPayment: $initialPayment
        );
    }

    /**
     * Resolves the add-ons that apply to the membership and links them to the
     * membership (price snapshot).
     *
     * Optional add-ons are billed with a one-time payment at the start of the
     * contract term, but only when they were selected by the customer and are
     * actually assigned to the plan as optional (server-side whitelist).
     *
     * Included add-ons are part of the plan and therefore NOT billed: they are
     * attached with a price snapshot of 0 and without a payment.
     *
     * @param  Member  $member  The new member
     * @param  MembershipPlan  $plan  The chosen plan with its add-ons
     * @param  Membership  $membership  The membership the add-ons are linked to
     * @param  array<int, mixed>  $data  Registration data incl. selected_addons
     * @param  PaymentMethod|null  $memberDefaultPaymentMethod  Payment method the add-on payments are collected with
     */
    private function attachAndBillAddons(
        Member $member,
        MembershipPlan $plan,
        Membership $membership,
        array $data,
        ?PaymentMethod $memberDefaultPaymentMethod = null
    ): void {
        $selectedAddonIds = array_map('intval', $data['selected_addons'] ?? []);

        // Load the plan's assigned, active add-ons including the pivot mode
        $addons = $plan->addons()->where('is_active', true)->get();

        $paymentService = app(PaymentService::class);

        foreach ($addons as $addon) {
            $mode = $addon->pivot->mode;

            // Only bill optional add-ons when selected; included ones are free
            if ($mode === 'optional' && ! in_array($addon->id, $selectedAddonIds, true)) {
                continue;
            }

            $isIncluded = $mode === 'included';

            // This creates the charge for the first period only. Every further
            // period is created by ProcessMembershipPayments, which bills
            // recurring add-ons in sync with the membership fee.
            $payment = $isIncluded
                ? null
                : $paymentService->createAddonPayment(
                    $member,
                    $membership,
                    $addon,
                    $memberDefaultPaymentMethod
                );

            $membership->addons()->attach($addon->id, [
                'mode' => $mode,
                // Included add-ons are part of the plan, so the billed price is 0.
                'price' => $isIncluded ? 0 : $addon->price,
                'payment_id' => $payment?->id,
            ]);
        }
    }

    /**
     * Initial member status for the payment method.
     *
     * @param  string  $paymentMethod  Payment method key
     * @return string The member status
     */
    private function determineMemberStatus(string $paymentMethod): string
    {
        return match ($paymentMethod) {
            'sepa_direct_debit', 'mollie_directdebit' => 'pending',
            'banktransfer', 'invoice', 'standingorder' => 'pending',
            'cash' => 'active',
            default => $this->requiresMollieCheckout($paymentMethod) ? 'pending' : 'active',
        };
    }

    /**
     * Initial membership status for the payment method.
     *
     * @param  string  $paymentMethod  Payment method key
     * @param  PaymentMethod|null  $paymentMethodModel  The created payment method, if any
     * @return string The membership status
     */
    private function determineMembershipStatus(string $paymentMethod, ?PaymentMethod $paymentMethodModel): string
    {
        return match ($paymentMethod) {
            'sepa_direct_debit', 'mollie_directdebit' => 'pending',
            'cash' => 'active',
            'banktransfer', 'invoice', 'standingorder' => 'pending',
            default => $this->requiresMollieCheckout($paymentMethod) ? 'pending' : 'active',
        };
    }

    /**
     * Next steps shown to the new member, depending on the payment method.
     *
     * @param  string  $paymentMethod  Payment method key
     * @param  Member  $member  The new member
     * @param  PaymentMethod|null  $paymentMethodModel  The created payment method, if any
     * @return array<string, mixed> Title, description and further hints
     */
    private function getNextSteps(string $paymentMethod, Member $member, ?PaymentMethod $paymentMethodModel): array
    {
        if ($this->requiresMollieCheckout($paymentMethod)) {
            return [
                'title' => 'Zahlung abschließen',
                'description' => 'Schließen Sie die Zahlung über Mollie ab.',
                'action_required' => true,
                'payment_provider' => 'mollie',
                'payment_method' => $paymentMethod,
            ];
        }

        return match ($paymentMethod) {
            'sepa_direct_debit' => [
                'title' => 'SEPA-Lastschriftmandat unterschreiben',
                'description' => 'Sie erhalten in Kürze eine E-Mail mit dem SEPA-Lastschriftmandat.',
                'action_required' => true,
                'deadline' => now()->addDays(14)->format('d.m.Y'),
                'mandate_reference' => $paymentMethodModel?->sepa_mandate_reference,
                'steps' => [
                    'E-Mail mit SEPA-Formular prüfen',
                    'Formular ausdrucken und unterschreiben',
                    'Unterschriebenes Mandat an das Studio senden',
                ],
            ],
            'mollie_directdebit' => [
                'title' => 'SEPA-Lastschrift über Mollie',
                'description' => 'Ihre SEPA-Lastschrift wurde über Mollie eingerichtet und ist sofort aktiv.',
                'action_required' => false,
                'mandate_reference' => $paymentMethodModel?->sepa_mandate_reference,
                'provider' => 'mollie',
                'info' => [
                    'Die Lastschrift erfolgt automatisch zum Fälligkeitsdatum',
                    'Sie können die Lastschrift jederzeit in Ihrem Banking widerrufen',
                    'Eine Bestätigung erhalten Sie per E-Mail',
                ],
            ],
            'cash' => [
                'title' => 'Zahlung vor Ort',
                'description' => 'Ihre Mitgliedschaft ist sofort aktiv. Zahlung erfolgt beim nächsten Besuch.',
                'action_required' => false,
            ],
            'banktransfer' => [
                'title' => 'Überweisung tätigen',
                'description' => 'Sie erhalten die Bankverbindung per E-Mail.',
                'action_required' => true,
                'deadline' => now()->addDays(7)->format('d.m.Y'),
            ],
            'invoice' => [
                'title' => 'Rechnung abwarten',
                'description' => 'Sie erhalten eine Rechnung per E-Mail.',
                'action_required' => false,
            ],
            'standingorder' => [
                'title' => 'Dauerauftrag einrichten',
                'description' => 'Richten Sie einen Dauerauftrag mit den mitgeteilten Daten ein.',
                'action_required' => true,
                'deadline' => now()->addDays(30)->format('d.m.Y'),
            ],
            default => [
                'title' => 'Willkommen!',
                'description' => 'Ihre Registrierung war erfolgreich.',
                'action_required' => false,
            ]
        };
    }

    /**
     * Records an analytics event of the widget. Errors are logged, never thrown.
     *
     * @param  Gym  $gym  The gym
     * @param  string  $eventType  Event type, e.g. registration_completed
     * @param  string|null  $step  Widget step the event belongs to
     * @param  array<string, mixed>  $data  Additional event data
     */
    public function trackEvent(Gym $gym, string $eventType, ?string $step = null, array $data = []): void
    {
        try {
            WidgetAnalytics::create([
                'gym_id' => $gym->id,
                'event_type' => $eventType,
                'step' => $step,
                'data' => $data,
                'session_id' => request()->header('X-Widget-Session'),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'referrer' => request()->header('referer'),
                'created_at' => Carbon::now(),
            ]);
        } catch (\Exception $e) {
            Log::error('Widget-Analytics-Event fehlgeschlagen', [
                'gym_id' => $gym->id,
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Records the creation of a payment method for the widget analytics.
     *
     * @param  string  $sessionId  Widget session id
     * @param  PaymentMethod  $paymentMethod  The created payment method
     * @param  Gym  $gym  The gym
     */
    private function trackPaymentMethodCreation(string $sessionId, PaymentMethod $paymentMethod, Gym $gym): void
    {
        try {
            $analyticsData = [
                'payment_method_id' => $paymentMethod->id,
                'type' => $paymentMethod->type,
                'member_id' => $paymentMethod->member_id,
                'provider' => $paymentMethod->provider ?? 'standard',
            ];

            if ($paymentMethod->requiresSepaMandate()) {
                $analyticsData['sepa_mandate_reference'] = $paymentMethod->sepa_mandate_reference;
                $analyticsData['sepa_mandate_status'] = $paymentMethod->sepa_mandate_status;
                $analyticsData['sepa_mandate_acknowledged'] = $paymentMethod->sepa_mandate_acknowledged;
                $analyticsData['account_holder'] = $paymentMethod->account_holder;
                $analyticsData['iban'] = substr($paymentMethod->iban ?? '', 0, 8).'***';
            }

            WidgetAnalytics::create([
                'gym_id' => $gym->id,
                'event_type' => 'payment_method_created',
                'step' => 'contract_creation',
                'data' => $analyticsData,
                'session_id' => $sessionId,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            logger()->warning('Payment method analytics tracking failed', [
                'error' => $e->getMessage(),
                'payment_method_id' => $paymentMethod->id,
            ]);
        }
    }

    /**
     * Handles the SEPA direct debit mandate: sends it to the member and
     * notifies the gym.
     *
     * @internal Currently unused. Will be used for sending the mandate manually from the backend
     *            ("Mandat versenden" button).
     *
     * @param  Member  $member  The member
     * @param  PaymentMethod  $paymentMethod  The SEPA payment method
     * @param  Gym  $gym  The gym
     */
    private function handleSepaMandate(Member $member, PaymentMethod $paymentMethod, Gym $gym): void
    {
        return; // Intentionally a no-op!

        $this->sendSepaMandateEmail($member, $paymentMethod, $gym);
        $this->notifyGymAboutSepaMandate($member, $paymentMethod, $gym);
    }

    /**
     * Sends the SEPA mandate e-mail to the member.
     *
     * @internal Currently unused, see handleSepaMandate().
     *
     * @param  Member  $member  The member
     * @param  PaymentMethod  $paymentMethod  The SEPA payment method
     * @param  Gym  $gym  The gym
     */
    private function sendSepaMandateEmail(Member $member, PaymentMethod $paymentMethod, Gym $gym): void
    {
        $this->mailDispatcher->sendToMember(
            $member,
            new SepaMandateRequiredMail($member, $paymentMethod, $gym),
        );
    }

    /**
     * Notifies the gym about a new SEPA mandate.
     *
     * @internal Currently unused, see handleSepaMandate().
     *
     * @param  Member  $member  The member
     * @param  PaymentMethod  $paymentMethod  The SEPA payment method
     * @param  Gym  $gym  The gym
     */
    private function notifyGymAboutSepaMandate(Member $member, PaymentMethod $paymentMethod, Gym $gym): void
    {
        logger()->info('New SEPA mandate requires processing', [
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'payment_method_id' => $paymentMethod->id,
            'mandate_reference' => $paymentMethod->sepa_mandate_reference,
            'member_name' => $member->full_name,
            'member_email' => $member->email,
            'provider' => $paymentMethod->provider ?? 'standard',
        ]);
    }

    /**
     * Checks whether an e-mail address is still free at the gym.
     *
     * @param  Gym  $gym  The gym
     * @param  string  $email  E-mail address to check
     * @return array{valid: bool, message?: string, existing_member?: Member}
     */
    public function validateEmail(Gym $gym, string $email): array
    {
        $existingMember = Member::where('gym_id', $gym->id)
            ->where('email', $email)
            ->first();

        if ($existingMember) {
            return [
                'valid' => false,
                'message' => 'Diese E-Mail-Adresse ist bereits registriert.',
                'existing_member' => $existingMember,
            ];
        }

        return ['valid' => true];
    }

    /**
     * Returns widget statistics.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @return array<string, mixed> Registration and analytics figures
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function getWidgetStats(Gym $gym): array
    {
        $totalRegistrations = Member::where('gym_id', $gym->id)
            ->where('registration_source', 'widget')
            ->count();

        $thisMonthRegistrations = Member::where('gym_id', $gym->id)
            ->where('registration_source', 'widget')
            ->whereMonth('created_at', Carbon::now()->month)
            ->whereYear('created_at', Carbon::now()->year)
            ->count();

        $totalViews = WidgetAnalytics::where('gym_id', $gym->id)
            ->where('event_type', 'view')
            ->whereMonth('created_at', Carbon::now()->month)
            ->count();

        $conversionRate = $totalViews > 0
            ? round(($thisMonthRegistrations / $totalViews) * 100, 2)
            : 0;

        $popularPlan = DB::table('members')
            ->join('memberships', 'members.id', '=', 'memberships.member_id')
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->where('members.gym_id', $gym->id)
            ->where('members.registration_source', 'widget')
            ->groupBy('membership_plans.id', 'membership_plans.name')
            ->orderBy('count', 'desc')
            ->selectRaw('membership_plans.name, COUNT(*) as count')
            ->first();

        return [
            'total_registrations' => $totalRegistrations,
            'registrations_this_month' => $thisMonthRegistrations,
            'conversion_rate' => $conversionRate,
            'popular_plan' => $popularPlan->name ?? 'N/A',
        ];
    }

    /**
     * Validates the widget configuration.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @return array<int, string> Error messages; empty when the configuration is valid
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function validateWidgetConfig(Gym $gym): array
    {
        $errors = [];

        $activePlans = $gym->membershipPlans()->where('is_active', true)->count();
        if ($activePlans === 0) {
            $errors[] = 'Mindestens ein aktiver Mitgliedschaftsplan ist erforderlich.';
        }

        if (! $gym->api_key) {
            $errors[] = 'API-Key ist erforderlich.';
        }

        $settings = $gym->widget_settings;

        if (empty($settings['texts']['title'])) {
            $errors[] = 'Widget-Titel ist erforderlich.';
        }

        if (empty($settings['colors']['primary'])) {
            $errors[] = 'Primärfarbe ist erforderlich.';
        }

        return $errors;
    }

    /**
     * Generates a widget preview.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @return string The rendered preview HTML
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function generatePreview(Gym $gym): string
    {
        $plans = $gym->membershipPlans()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get();

        return view('widget.preview', compact('gym', 'plans'))->render();
    }

    /**
     * Validates a plan selection.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @param  int  $planId  ID of the selected plan
     * @return bool Whether the plan is an active plan of the gym
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function validatePlanSelection(Gym $gym, int $planId): bool
    {
        return $gym->membershipPlans()
            ->where('id', $planId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Validates a voucher code.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @param  string  $code  The voucher code
     * @return array<string, mixed> valid, plus discount data or a message
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function validateVoucherCode(Gym $gym, string $code): array
    {
        if (empty($code)) {
            return ['valid' => true, 'discount' => 0];
        }

        $validCodes = [
            'WELCOME2024' => ['discount' => 10, 'type' => 'percent'],
            'STUDENT' => ['discount' => 5, 'type' => 'euro'],
            'FRIEND' => ['discount' => 15, 'type' => 'percent'],
        ];

        if (isset($validCodes[$code])) {
            return [
                'valid' => true,
                'discount' => $validCodes[$code]['discount'],
                'type' => $validCodes[$code]['type'],
                'message' => 'Gutschein erfolgreich eingelöst!',
            ];
        }

        return [
            'valid' => false,
            'message' => 'Ungültiger Gutschein-Code.',
        ];
    }

    /**
     * Validates an IBAN for the SEPA mandate.
     *
     * @deprecated No longer used.
     *
     * @param  string  $iban  The IBAN to check
     * @return array{valid: bool, message?: string}
     */
    public function validateIban(string $iban): array
    {
        $iban = strtoupper(str_replace(' ', '', $iban));

        if (strlen($iban) < 15 || strlen($iban) > 34) {
            return [
                'valid' => false,
                'message' => 'IBAN hat eine ungültige Länge.',
            ];
        }

        if (! preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/', $iban)) {
            return [
                'valid' => false,
                'message' => 'IBAN hat ein ungültiges Format.',
            ];
        }

        return ['valid' => true];
    }

    /**
     * Returns widget performance metrics.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @param  int  $days  Length of the period in days
     * @return array<string, mixed> Counts per funnel step and conversion rates
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function getPerformanceMetrics(Gym $gym, int $days = 30): array
    {
        $startDate = Carbon::now()->subDays($days);

        $metrics = [
            'page_views' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('event_type', 'view')
                ->where('created_at', '>=', $startDate)
                ->count(),

            'plan_selections' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('event_type', 'plan_selected')
                ->where('created_at', '>=', $startDate)
                ->count(),

            'form_starts' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('event_type', 'form_started')
                ->where('created_at', '>=', $startDate)
                ->count(),

            'form_completions' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('event_type', 'form_completed')
                ->where('created_at', '>=', $startDate)
                ->count(),

            'registrations' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('event_type', 'registration_completed')
                ->where('created_at', '>=', $startDate)
                ->count(),
        ];

        $metrics['plan_to_form_rate'] = $metrics['plan_selections'] > 0
            ? round(($metrics['form_starts'] / $metrics['plan_selections']) * 100, 2)
            : 0;

        $metrics['form_completion_rate'] = $metrics['form_starts'] > 0
            ? round(($metrics['form_completions'] / $metrics['form_starts']) * 100, 2)
            : 0;

        $metrics['overall_conversion_rate'] = $metrics['page_views'] > 0
            ? round(($metrics['registrations'] / $metrics['page_views']) * 100, 2)
            : 0;

        return $metrics;
    }

    /**
     * Exports the widget configuration.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @return array<string, mixed> The exportable configuration
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function exportConfig(Gym $gym): array
    {
        return [
            'gym_id' => $gym->id,
            'gym_name' => $gym->name,
            'widget_enabled' => $gym->widget_enabled,
            'widget_settings' => $gym->widget_settings,
            'membership_plans' => $gym->membershipPlans()
                ->where('is_active', true)
                ->select(['id', 'name', 'description', 'price', 'billing_cycle', 'features'])
                ->get()
                ->toArray(),
            'export_date' => Carbon::now()->toISOString(),
        ];
    }

    /**
     * Imports a widget configuration.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @param  array<string, mixed>  $config  Configuration as returned by exportConfig()
     * @return bool Whether the import succeeded
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function importConfig(Gym $gym, array $config): bool
    {
        try {
            DB::beginTransaction();

            $gym->update([
                'widget_enabled' => $config['widget_enabled'] ?? false,
                'widget_settings' => $config['widget_settings'] ?? [],
            ]);

            if (isset($config['membership_plans'])) {
                foreach ($config['membership_plans'] as $planData) {
                    $plan = $gym->membershipPlans()->find($planData['id']);
                    if ($plan) {
                        $plan->update($planData);
                    }
                }
            }

            DB::commit();

            return true;

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Widget-Konfiguration Import fehlgeschlagen', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Returns the widget logs.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @param  int  $limit  Maximum number of entries per log
     * @return array<string, mixed> Recent registrations and analytics events
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function getWidgetLogs(Gym $gym, int $limit = 100): array
    {
        $registrations = WidgetRegistration::where('gym_id', $gym->id)
            ->with(['member', 'membershipPlan'])
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();

        $analytics = WidgetAnalytics::where('gym_id', $gym->id)
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();

        return [
            'registrations' => $registrations,
            'analytics' => $analytics,
        ];
    }

    /**
     * Runs a health check of the widget setup.
     *
     * @deprecated No longer used.
     *
     * @param  Gym  $gym  The gym
     * @return array<string, bool> Result per check
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function healthCheck(Gym $gym): array
    {
        $checks = [
            'widget_enabled' => $gym->widget_enabled,
            'api_key_present' => ! empty($gym->api_key),
            'active_plans' => $gym->membershipPlans()->where('is_active', true)->count() > 0,
            'recent_activity' => WidgetAnalytics::where('gym_id', $gym->id)
                ->where('created_at', '>=', Carbon::now()->subDays(7))
                ->exists(),
        ];

        $checks['overall_health'] = array_sum($checks) === count($checks);

        return $checks;
    }
}
