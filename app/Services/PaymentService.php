<?php

namespace App\Services;

use App\Models\Addon;
use App\Models\Gym;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    public function __construct(
        private readonly MollieService $mollieService,
        private readonly MembershipDiscountService $discountService,
    ) {}

    /**
     * Creates pending payments for a new membership
     */
    public function createPendingPayment(
        Member $member,
        Membership $membership,
        ?PaymentMethod $paymentMethod,
        ?Carbon $billingAnchorDate = null
    ): ?Payment {
        $plan = $membership->membershipPlan;

        // Keine Zahlung erstellen, wenn Startdatum in der Vergangenheit liegt
        // und kein billing_anchor_date angegeben wurde
        $today = Carbon::today();
        if ($membership->start_date->lt($today) && ! $billingAnchorDate) {
            return null;
        }

        // Specify payment details based on plan and payment method
        $paymentDetails = $this->calculatePaymentDetails($plan, $membership, $paymentMethod, $billingAnchorDate);

        if (! $paymentDetails) {
            return null;
        }

        DB::beginTransaction();

        try {
            // Create payment
            $payment = Payment::create([
                'gym_id' => $member->gym_id,
                'membership_id' => $membership->id,
                'member_id' => $member->id,
                'amount' => $paymentDetails['amount'],
                'currency' => 'EUR',
                'description' => $paymentDetails['description'],
                'status' => $this->determineInitialPaymentStatus($paymentMethod?->type),
                'payment_method' => $paymentMethod?->type,
                'execution_date' => $paymentDetails['execution_date'],
                'due_date' => $paymentDetails['due_date'],
                'notes' => $paymentDetails['notes'],
                'metadata' => [
                    'membership_plan_id' => $plan->id,
                    'payment_type' => $paymentDetails['type'],
                    'billing_cycle' => $plan->billing_cycle,
                    'created_via' => $member->registration_source ?? 'manual',
                    'payment_method_id' => $paymentMethod?->id,
                    'billing_anchor_date' => $billingAnchorDate?->toDateString(),
                    'discount' => $this->discountService->auditFor(
                        $membership,
                        $billingAnchorDate ?? $membership->start_date,
                        $plan->price
                    ),
                ],
            ]);

            // Create invoice if necessary
            if ($this->shouldCreateInvoice($paymentMethod?->type)) {
                $this->createInvoiceForPayment($payment);
            }

            DB::commit();

            // Analytics Event
            $this->trackPaymentCreation($payment, $member->gym);

            // Further actions based on payment method
            $this->handlePaymentMethodSpecificActions($payment, $paymentMethod);

            return $payment;

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Payment creation failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
                'payment_method' => $paymentMethod,
            ]);

            throw $e;
        }
    }

    /**
     * Erstellt Setup-Gebühr als separate Zahlung
     */
    public function createSetupFeePayment(
        Member $member,
        Membership $membership,
        ?PaymentMethod $paymentMethod
    ): ?Payment {
        $plan = $membership->membershipPlan;

        if (! $plan->setup_fee || $plan->setup_fee <= 0) {
            return null;
        }

        // Keine Aktivierungsgebühr berechnen, wenn Startdatum in der Vergangenheit liegt
        $today = Carbon::today();
        if ($membership->start_date->lt($today)) {
            return null;
        }

        try {
            $payment = Payment::create([
                'gym_id' => $member->gym_id,
                'membership_id' => $membership->id,
                'member_id' => $member->id,
                'amount' => $plan->setup_fee,
                'currency' => 'EUR',
                'description' => 'Aktivierungsgebühr',
                'status' => $this->determineInitialPaymentStatus($paymentMethod?->type),
                'payment_method' => $paymentMethod?->type,
                'execution_date' => $this->calculateInitialExecutionDate($membership, $paymentMethod?->type),
                'due_date' => $membership->start_date,
                'notes' => 'Einmalige Aktivierungsgebühr bei Vertragsabschluss',
                'metadata' => [
                    'membership_plan_id' => $plan->id,
                    'payment_type' => 'setup_fee',
                    'created_via' => $member->registration_source ?? 'manual',
                    'payment_method_id' => $paymentMethod?->id,
                ],
            ]);

            if ($this->shouldCreateInvoice($paymentMethod?->type)) {
                $this->createInvoiceForPayment($payment);
            }

            return $payment;

        } catch (\Exception $e) {
            Log::error('Setup fee payment creation failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'setup_fee' => $plan->setup_fee,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Creates a one-time add-on payment at the start of the contract term.
     *
     * The payment method is determined by the payment method configured on the
     * add-on; if none is set, the member's default payment method is used.
     */
    public function createAddonPayment(
        Member $member,
        Membership $membership,
        Addon $addon,
        ?PaymentMethod $memberDefaultPaymentMethod = null
    ): ?Payment {
        // Do not create an add-on payment when the start date is in the past
        $today = Carbon::today();
        if ($membership->start_date->lt($today)) {
            return null;
        }

        // Payment method: the add-on's fixed method, otherwise the member's default
        $paymentMethodType = $addon->payment_method ?? $memberDefaultPaymentMethod?->type;

        // Only set payment_method_id when the method matches the member's default
        $paymentMethodId = ($addon->payment_method === null || $addon->payment_method === $memberDefaultPaymentMethod?->type)
            ? $memberDefaultPaymentMethod?->id
            : null;

        try {
            $payment = Payment::create([
                'gym_id' => $member->gym_id,
                'membership_id' => $membership->id,
                'member_id' => $member->id,
                'amount' => $addon->price,
                'currency' => 'EUR',
                'description' => "Add-on: {$addon->name}",
                'status' => $this->determineInitialPaymentStatus($paymentMethodType),
                'payment_method' => $paymentMethodType,
                'execution_date' => $this->calculateInitialExecutionDate($membership, $paymentMethodType),
                'due_date' => $membership->start_date,
                'notes' => 'Einmalige Add-on-Abrechnung bei Vertragsstart',
                'metadata' => [
                    'membership_plan_id' => $membership->membership_plan_id,
                    'payment_type' => 'addon',
                    'addon_id' => $addon->id,
                    'created_via' => $member->registration_source ?? 'manual',
                    'payment_method_id' => $paymentMethodId,
                ],
            ]);

            if ($this->shouldCreateInvoice($paymentMethodType)) {
                $this->createInvoiceForPayment($payment);
            }

            return $payment;

        } catch (\Exception $e) {
            Log::error('Add-on payment creation failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'addon_id' => $addon->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Creates a recurring charge for a booked add-on.
     *
     * Recurring add-ons are billed in sync with the membership fee, so the
     * caller passes the same due date the plan payment uses for that period.
     * The add-on's fixed payment method wins over the member's default, which
     * mirrors the one-time add-on charge.
     *
     * Note: metadata carries no membership_plan_id on purpose — the plan's own
     * recurring payments are looked up by that key, and an add-on charge must
     * not be mistaken for the plan's charge for the same period.
     */
    public function createRecurringAddonPayment(
        Member $member,
        Membership $membership,
        Addon $addon,
        Carbon $billingDate,
        ?PaymentMethod $memberDefaultPaymentMethod = null
    ): Payment {
        $paymentMethod = $memberDefaultPaymentMethod ?? $member->defaultPaymentMethod;
        $paymentMethodType = $addon->payment_method ?? $paymentMethod?->type;

        // Bill the price snapshot taken when the add-on was booked, so a later
        // price change never alters an existing booking. Falls back to the
        // add-on's current price when it was not loaded through the relation.
        $amount = $addon->pivot?->price ?? $addon->price;

        // Only link the member's payment method when it matches the type used.
        $paymentMethodId = ($addon->payment_method === null || $addon->payment_method === $paymentMethod?->type)
            ? $paymentMethod?->id
            : null;

        $periodEnd = $billingDate->copy()->addMonth()->subDay();

        try {
            return Payment::create([
                'gym_id' => $member->gym_id,
                'membership_id' => $membership->id,
                'member_id' => $member->id,
                'amount' => $amount,
                'currency' => 'EUR',
                'description' => "Add-on: {$addon->name} ({$billingDate->format('d.m.')}–{$periodEnd->format('d.m.Y')})",
                'status' => 'pending',
                'payment_method' => $paymentMethodType,
                'execution_date' => $this->calculateRecurringExecutionDate($billingDate, $paymentMethodType, $member->gym),
                'due_date' => $billingDate->toDateString(),
                'notes' => 'Wiederkehrende Add-on-Abrechnung, synchron zum Mitgliedsbeitrag',
                'metadata' => [
                    'payment_type' => 'addon_recurring',
                    'addon_id' => $addon->id,
                    'billing_period_start' => $billingDate->toDateString(),
                    'billing_period_end' => $periodEnd->toDateString(),
                    'created_via' => 'scheduler',
                    'payment_method_id' => $paymentMethodId,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Recurring add-on payment creation failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'addon_id' => $addon->id,
                'billing_date' => $billingDate->toDateString(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Creates the charge for the rest of the running billing period when an
     * add-on is booked in the middle of it. It is due at once; the following
     * periods are charged by the billing run.
     */
    public function createProratedAddonPayment(
        Member $member,
        Membership $membership,
        Addon $addon,
        float $amount,
        Carbon $from,
        Carbon $until,
        ?PaymentMethod $memberDefaultPaymentMethod = null
    ): Payment {
        $paymentMethod = $memberDefaultPaymentMethod ?? $member->defaultPaymentMethod;
        $paymentMethodType = $addon->payment_method ?? $paymentMethod?->type;

        // Only link the member's payment method when it matches the type used.
        $paymentMethodId = ($addon->payment_method === null || $addon->payment_method === $paymentMethod?->type)
            ? $paymentMethod?->id
            : null;

        return Payment::create([
            'gym_id' => $member->gym_id,
            'membership_id' => $membership->id,
            'member_id' => $member->id,
            'amount' => $amount,
            'currency' => 'EUR',
            'description' => "Add-on: {$addon->name} ({$from->format('d.m.')}–{$until->format('d.m.Y')}, anteilig)",
            'status' => 'pending',
            'payment_method' => $paymentMethodType,
            'execution_date' => $from->toDateString(),
            'due_date' => $from->toDateString(),
            'notes' => 'Anteilige Add-on-Abrechnung bei Buchung in der App',
            'metadata' => [
                'payment_type' => 'addon_prorated',
                'addon_id' => $addon->id,
                'billing_period_start' => $from->toDateString(),
                'billing_period_end' => $until->toDateString(),
                'created_via' => 'member_app',
                'payment_method_id' => $paymentMethodId,
            ],
        ]);
    }

    /**
     * Resolves the member's payment method a payment is collected with.
     *
     * The method stored on the payment wins, so a charge booked with a method
     * other than the member's default (e.g. an add-on with its own method) is
     * collected the way it was booked. The default only steps in when the
     * payment names no method, or when the member has none or several active
     * methods of that type, so the booked one can no longer be told apart.
     */
    public function resolveCollectionPaymentMethod(Payment $payment): ?PaymentMethod
    {
        $member = $payment->member;
        $type = $payment->payment_method;

        // 'credit' only marks a charge settled from the member's credit
        // balance; any remainder is collected over the default method.
        if ($type !== null && $type !== 'credit') {
            // Expired or pending methods (e.g. a replaced mandate) can't be
            // collected and must neither win nor make the booked one ambiguous.
            $matching = $member->paymentMethods
                ->where('type', $type)
                ->where('status', 'active');

            if ($matching->count() === 1) {
                return $matching->first();
            }
        }

        return $member->defaultPaymentMethod;
    }

    /**
     * Erstellt die nächste wiederkehrende Zahlung
     */
    public function createNextRecurringPayment(
        Member $member,
        Membership $membership,
        ?Carbon $nextPaymentDate = null
    ): Payment {
        $payments = $this->createRecurringPayments($member, $membership, 1, $nextPaymentDate);

        return $payments[0];
    }

    /**
     * Erstellt wiederkehrende Zahlungen für die nächsten Monate
     *
     * @param  Member  $member  Das Mitglied für das die Zahlungen erstellt werden
     * @param  Membership  $membership  Die Mitgliedschaft
     * @param  int  $monthsAhead  Anzahl der Monate im Voraus (Standard: 3)
     * @param  Carbon|null  $nextPaymentDate  Optionales Datum für die nächste Zahlung
     * @return Payment[] Array aus Payment Models
     *
     * @throws \Exception Wenn die Erstellung der Zahlungen fehlschlägt
     */
    public function createRecurringPayments(
        Member $member,
        Membership $membership,
        int $monthsAhead = 3,
        ?Carbon $nextPaymentDate = null
    ): array {
        $plan = $membership->membershipPlan;
        $payments = [];

        // Berechne Startdatum für wiederkehrende Zahlungen
        $startDate = $nextPaymentDate ?? $membership->start_date;

        // Berücksichtige Probezeit
        if ($plan->trial_period_days > 0) {
            $startDate = $startDate->copy()->addDays($plan->trial_period_days);
        }

        $currentDate = $startDate->copy();
        $paymentMethod = $member->defaultPaymentMethod;

        try {
            for ($i = 0; $i < $monthsAhead; $i++) {
                // Überspringe wenn Mitgliedschaft bereits beendet ist
                if ($membership->end_date && $currentDate->gt($membership->end_date)) {
                    break;
                }

                $payment = Payment::create([
                    'gym_id' => $member->gym_id,
                    'membership_id' => $membership->id,
                    'member_id' => $member->id,
                    // The frozen discount for this period, or the regular
                    // price once the promotion has run out.
                    'amount' => $this->discountService->priceFor($membership, $currentDate) ?? $plan->price,
                    'currency' => 'EUR',
                    'description' => $this->generateRecurringPaymentDescription($plan, $currentDate),
                    'status' => 'pending',
                    'payment_method' => $paymentMethod?->type,
                    'execution_date' => $this->calculateRecurringExecutionDate($currentDate, $paymentMethod?->type, $member->gym),
                    'due_date' => $currentDate->toDateString(),
                    'notes' => "Wiederkehrende Zahlung für {$plan->billing_cycle_text}",
                    'metadata' => [
                        'membership_plan_id' => $plan->id,
                        'payment_type' => 'recurring',
                        'billing_cycle' => $plan->billing_cycle,
                        'billing_period_start' => $currentDate->toDateString(),
                        'billing_period_end' => $this->calculateBillingPeriodEnd($currentDate, $plan->billing_cycle)->toDateString(),
                        'created_via' => 'scheduler',
                        'payment_method_id' => $paymentMethod?->id,
                        // Present only on a reduced charge; makes the amount
                        // legible to the operator.
                        'discount' => $this->discountService->auditFor($membership, $currentDate, $plan->price),
                    ],
                ]);

                $payments[] = $payment;

                // Nächstes Datum berechnen basierend auf Billing Cycle
                $currentDate = $this->calculateNextBillingDate($currentDate, $plan->billing_cycle);
            }

            return $payments;

        } catch (\Exception $e) {
            Log::error('Recurring payments creation failed', [
                'member_id' => $member->id,
                'membership_id' => $membership->id,
                'months_ahead' => $monthsAhead,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Calculates payment details based on plan and payment type
     */
    private function calculatePaymentDetails(
        MembershipPlan $plan,
        Membership $membership,
        ?PaymentMethod $paymentMethod,
        ?Carbon $billingAnchorDate = null
    ): ?array {
        $paymentMethodType = $paymentMethod?->type ?? 'unknown';

        // Use billing_anchor_date if provided, otherwise use start_date
        $dueDate = $billingAnchorDate ?? $membership->start_date;

        // First payment (may include trial period). Outside a trial the
        // membership's frozen discount phases win over the plan price, so the
        // member is charged the promotion in force when they signed.
        $amount = $plan->trial_period_days > 0 && $plan->trial_price !== null
            ? $plan->trial_price
            : $this->discountService->priceFor($membership, $dueDate) ?? $plan->price;

        $description = $plan->trial_period_days > 0 && $plan->trial_price !== null
            ? "Probezeitraum ({$plan->trial_period_days} Tage): {$plan->name}"
            : "1. Mitgliedsbeitrag: {$plan->name}";

        // If billing anchor date is different from start date, adjust description
        if ($billingAnchorDate && ! $billingAnchorDate->isSameDay($membership->start_date)) {
            $description = '1. Mitgliedsbeitrag (ab '.$billingAnchorDate->format('d.m.Y')."): {$plan->name}";
        }

        $executionDate = $this->calculateInitialExecutionDate($membership, $paymentMethodType, $billingAnchorDate);
        $notes = $this->generatePaymentNotes($membership, $paymentMethod?->type_text);

        return [
            'amount' => $amount,
            'description' => $description,
            'execution_date' => $executionDate,
            'due_date' => $dueDate,
            'notes' => $notes,
            'type' => $plan->trial_period_days > 0 ? 'trial' : 'initial',
        ];
    }

    /**
     * Determines initial payment status based on payment type
     */
    private function determineInitialPaymentStatus(?string $paymentMethod): string
    {
        return match ($paymentMethod) {
            'cash' => 'pending',
            'sepa_direct_debit' => 'pending',
            'banktransfer' => 'pending',
            'invoice' => 'pending',
            'standingorder' => 'pending',
            default => 'pending',
        };
    }

    /**
     * Calculates execution date for initial payment.
     *
     * The offset applied to the due date comes from the gym's execution date
     * settings; without a gym-specific override the system defaults in
     * PaymentMethod::$defaultExecutionOffsets apply.
     */
    private function calculateInitialExecutionDate(Membership $membership, ?string $paymentMethod, ?Carbon $billingAnchorDate = null): Carbon
    {
        // Use billing anchor date if provided, otherwise use start_date
        $baseDate = $billingAnchorDate ?? $membership->start_date;

        $offset = $this->resolveExecutionOffsets($this->resolveGymFor($membership), $paymentMethod)['initial'];

        return $baseDate->copy()->addDays($offset);
    }

    /**
     * Calculates execution date for recurring payments.
     *
     * The gym is passed in explicitly because a recurring payment is derived
     * from a billing date rather than from a membership.
     */
    private function calculateRecurringExecutionDate(Carbon $billingDate, ?string $paymentMethod, ?Gym $gym = null): Carbon
    {
        $offset = $this->resolveExecutionOffsets($gym, $paymentMethod)['recurring'];

        return $billingDate->copy()->addDays($offset);
    }

    /**
     * Resolves the execution offsets for a payment method, preferring the gym's
     * own settings and falling back to the system defaults when no gym is known.
     *
     * @return array{initial: int, recurring: int}
     */
    private function resolveExecutionOffsets(?Gym $gym, ?string $paymentMethod): array
    {
        return $gym
            ? $gym->getPaymentExecutionOffsets($paymentMethod)
            : PaymentMethod::getDefaultExecutionOffsets($paymentMethod);
    }

    /**
     * Resolves the gym owning a membership without forcing an extra query when
     * the relation is already loaded.
     */
    private function resolveGymFor(Membership $membership): ?Gym
    {
        return $membership->member?->gym;
    }

    /**
     * Berechnet nächstes Billing-Datum
     */
    private function calculateNextBillingDate(Carbon $currentDate, string $billingCycle): Carbon
    {
        return match ($billingCycle) {
            'monthly' => $currentDate->copy()->addMonth(),
            'quarterly' => $currentDate->copy()->addMonths(3),
            'biannual' => $currentDate->copy()->addMonths(6),
            'yearly' => $currentDate->copy()->addYear(),
            default => $currentDate->copy()->addMonth(),
        };
    }

    /**
     * Berechnet Ende der Billing-Periode
     */
    private function calculateBillingPeriodEnd(Carbon $startDate, string $billingCycle): Carbon
    {
        return match ($billingCycle) {
            'monthly' => $startDate->copy()->addMonth()->subDay(),
            'quarterly' => $startDate->copy()->addMonths(3)->subDay(),
            'biannual' => $startDate->copy()->addMonths(6)->subDay(),
            'yearly' => $startDate->copy()->addYear()->subDay(),
            default => $startDate->copy()->addMonth()->subDay(),
        };
    }

    /**
     * Generiert Beschreibung für wiederkehrende Zahlungen
     */
    private function generateRecurringPaymentDescription(MembershipPlan $plan, Carbon $billingDate): string
    {
        $periodText = match ($plan->billing_cycle) {
            'monthly' => $billingDate->format('m/Y'),
            'quarterly' => 'Q'.$billingDate->quarter.'/'.$billingDate->year,
            'biannual' => ($billingDate->month <= 6 ? 'H1' : 'H2').'/'.$billingDate->year,
            'yearly' => $billingDate->year,
            default => $billingDate->format('m/Y'),
        };

        return "Mitgliedsbeitrag {$periodText} - {$plan->name}";
    }

    /**
     * Generates notes for payment
     */
    private function generatePaymentNotes(Membership $membership, ?string $paymentMethodTypeText): string
    {
        $notes = [];

        if (isset($paymentMethodTypeText)) {
            $notes[] = "Zahlungsart: {$paymentMethodTypeText}";
        }

        $plan = $membership->membershipPlan;
        if ($plan->trial_period_days > 0) {
            $notes[] = "Probezeit: {$plan->trial_period_days} Tage";
        }

        if ($plan->commitment_months > 0) {
            $notes[] = "Laufzeit: {$plan->commitment_months} Monate";
        }

        return implode(' | ', $notes);
    }

    /**
     * Prüft ob Invoice erstellt werden soll
     */
    private function shouldCreateInvoice(?string $paymentMethod): bool
    {
        return in_array($paymentMethod, ['invoice', 'banktransfer', 'standingorder']);
    }

    /**
     * Erstellt Invoice für Payment
     */
    private function createInvoiceForPayment(Payment $payment): Invoice
    {
        // Dies würde den InvoiceService verwenden
        // Hier vereinfachte Implementierung

        $invoiceNumber = $this->generateInvoiceNumber($payment->gym_id);

        return Invoice::create([
            'gym_id' => $payment->gym_id,
            'member_id' => $payment->member_id,
            'invoice_number' => $invoiceNumber,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => 'draft',
            'invoice_date' => now()->toDateString(),
            'due_date' => $payment->due_date,
            'description' => $payment->description,
        ]);
    }

    /**
     * Generiert Rechnungsnummer
     */
    private function generateInvoiceNumber(int $gymId): string
    {
        $prefix = 'R'.str_pad($gymId, 3, '0', STR_PAD_LEFT);
        $year = date('Y');
        $month = date('m');

        $lastNumber = Invoice::where('gym_id', $gymId)
            ->where('invoice_number', 'like', $prefix.$year.$month.'%')
            ->orderBy('invoice_number', 'desc')
            ->value('invoice_number');

        if ($lastNumber) {
            $lastSequence = intval(substr($lastNumber, -4));
            $nextSequence = $lastSequence + 1;
        } else {
            $nextSequence = 1;
        }

        return $prefix.$year.$month.str_pad($nextSequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Behandelt zahlungsartspezifische Aktionen
     */
    private function handlePaymentMethodSpecificActions(Payment $payment, ?PaymentMethod $paymentMethod): void
    {
        switch ($payment->payment_method) {
            case 'sepa_direct_debit':
                $this->handleSepaPayment($payment, $paymentMethod);
                break;

            case 'cash':
                $this->handleCashPayment($payment);
                break;

            case 'banktransfer':
                $this->handleBankTransferPayment($payment);
                break;

            case 'invoice':
                $this->handleInvoicePayment($payment);
                break;
        }
    }

    /**
     * SEPA-spezifische Behandlung
     */
    private function handleSepaPayment(Payment $payment, ?PaymentMethod $paymentMethod): void
    {
        if (! $paymentMethod || ! $paymentMethod->requiresSepaMandate()) {
            return;
        }

        // Prüfe SEPA-Mandat Status
        if (! $paymentMethod->isSepaMandateValid()) {
            $payment->update([
                'status' => 'pending',
                'notes' => $payment->notes.' | Wartet auf SEPA-Mandat',
            ]);
        }

        // Log für SEPA-Verarbeitung
        Log::info('SEPA payment created', [
            'payment_id' => $payment->id,
            'mandate_status' => $paymentMethod->sepa_mandate_status,
            'mandate_reference' => $paymentMethod->sepa_mandate_reference,
        ]);
    }

    /**
     * Barzahlungs-spezifische Behandlung
     */
    private function handleCashPayment(Payment $payment): void
    {
        // Bei Barzahlung kann das Payment als "vor Ort zu zahlen" markiert werden
        $payment->update([
            'notes' => $payment->notes.' | Zahlung vor Ort beim nächsten Besuch',
        ]);
    }

    /**
     * Banküberweisung-spezifische Behandlung
     */
    private function handleBankTransferPayment(Payment $payment): void
    {
        // Hier könnte eine E-Mail mit Überweisungsdaten gesendet werden
        $payment->update([
            'notes' => $payment->notes.' | Überweisungsdaten per E-Mail versendet',
        ]);
    }

    /**
     * Rechnungs-spezifische Behandlung
     */
    private function handleInvoicePayment(Payment $payment): void
    {
        // Hier könnte die Rechnung automatisch versendet werden
        $payment->update([
            'notes' => $payment->notes.' | Rechnung wird erstellt und versendet',
        ]);
    }

    /**
     * Analytics Event für Payment-Erstellung
     */
    private function trackPaymentCreation(Payment $payment, Gym $gym): void
    {
        try {
            // Dies würde den AnalyticsService verwenden
            Log::info('Payment created', [
                'gym_id' => $gym->id,
                'payment_id' => $payment->id,
                'amount' => $payment->amount,
                'payment_method' => $payment->payment_method,
                'member_id' => $payment->member_id,
                'membership_id' => $payment->membership_id,
            ]);
        } catch (\Exception $e) {
            // Analytics-Fehler nicht weiterleiten
            Log::warning('Payment analytics tracking failed', [
                'error' => $e->getMessage(),
                'payment_id' => $payment->id,
            ]);
        }
    }

    /**
     * Markiert Payment als bezahlt
     *
     * @deprecated Diese Funktion wird aktuell nicht verwendet, da die Logik in PaymentController->markAsPaid ausgelagert wurde
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.2')]
    public function markPaymentAsPaid(Payment $payment, array $metadata = []): bool
    {
        try {
            $payment->update([
                'status' => 'paid',
                'paid_date' => now()->toDateString(),
                'metadata' => array_merge($payment->metadata ?? [], $metadata),
            ]);

            // Membership aktivieren falls pending
            if ($payment->membership && $payment->membership->status === 'pending') {
                $payment->membership->activateMembership();
            }

            // Member aktivieren falls pending
            if ($payment->member && $payment->member->status === 'pending') {
                $payment->member->activateMember();
            }

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to mark payment as paid', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Storniert Payment
     *
     * @deprecated Diese Funktion wird aktuell nicht verwendet, da die Logik in PaymentController->cancel ausgelagert wurde
     */
    public function cancelPayment(Payment $payment, ?string $reason = null): bool
    {
        try {
            $payment->update([
                'status' => 'failed',
                'failed_at' => now(),
                'notes' => $payment->notes.' | Storniert: '.($reason ?? 'Nicht spezifiziert'),
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to cancel payment', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Zentrale Methode für Widerruf: Storniert ausstehende Zahlungen
     * und initiiert Erstattungen falls bereits bezahlt wurde.
     *
     * @param  Membership  $membership  Die widerrufene Mitgliedschaft
     * @return float Der Erstattungsbetrag
     */
    public function handleWithdrawalPayments(Membership $membership): float
    {
        try {
            // 1. Ausstehende Zahlungen ohne mollie_payment_id und transaction_id immer stornieren
            $canceledCount = $this->cancelPendingPayments($membership);

            // 2. Erstattung initiieren falls bereits bezahlt wurde
            $refundAmount = (float) $membership->payments()
                ->whereIn('status', ['paid', 'completed'])
                ->sum('amount');

            if ($refundAmount > 0) {
                $this->initiateRefund($membership, $refundAmount);
            }

            Log::info('Withdrawal payments handled', [
                'membership_id' => $membership->id,
                'canceled_pending' => $canceledCount,
                'refund_amount' => $refundAmount,
            ]);

            return $refundAmount;

        } catch (\Exception $e) {
            Log::error('Failed to handle withdrawal payments', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Storniert alle ausstehenden Zahlungen ohne mollie_payment_id
     * und/oder transaction_id für eine Mitgliedschaft.
     *
     * @return int Anzahl der stornierten Zahlungen
     */
    private function cancelPendingPayments(Membership $membership): int
    {
        return $membership->payments()
            ->where('status', 'pending')
            ->whereNull('mollie_payment_id')
            ->whereNull('transaction_id')
            ->update([
                'status' => 'canceled',
                'notes' => DB::raw("CONCAT(COALESCE(notes, ''), ' | Storniert aufgrund Widerruf am ".now()->format('d.m.Y H:i')."')"),
            ]);
    }

    /**
     * Cancel the scheduled charges of a cancelled add-on.
     *
     * Recurring add-on payments are pre-created for the days ahead the billing
     * run looks at, so cancelling an add-on has to clear the rows that were
     * already written for periods starting after the cancellation takes effect
     * — the billing run's own check only stops future ones from being created.
     *
     * Only untouched charges are cancelled: a payment already handed to Mollie
     * or booked through a transaction is left alone, since money may have moved
     * for it already.
     *
     * @param  Carbon  $effectiveAt  Last day the add-on is still billable
     * @return int Number of cancelled payments
     */
    public function cancelScheduledAddonPayments(
        Membership $membership,
        Addon $addon,
        Carbon $effectiveAt
    ): int {
        $payments = $membership->payments()
            ->where('metadata->addon_id', $addon->id)
            ->where('status', 'pending')
            ->whereNull('mollie_payment_id')
            ->whereNull('transaction_id')
            ->whereDate('due_date', '>', $effectiveAt->toDateString())
            ->get();

        $note = 'Storniert wegen Add-on-Kündigung zum '.$effectiveAt->format('d.m.Y');

        foreach ($payments as $payment) {
            // Updated row by row rather than in bulk: metadata is a JSON cast
            // and has to be merged, not overwritten.
            $payment->update([
                'status' => 'canceled',
                'canceled_at' => now(),
                'notes' => trim(trim((string) $payment->notes).' | '.$note, ' |'),
                'metadata' => array_merge($payment->metadata ?? [], [
                    'canceled_reason' => 'addon_cancelled',
                    'cancellation_effective_at' => $effectiveAt->toDateString(),
                ]),
            ]);
        }

        Log::info('Scheduled add-on payments cancelled', [
            'membership_id' => $membership->id,
            'addon_id' => $addon->id,
            'effective_at' => $effectiveAt->toDateString(),
            'canceled_count' => $payments->count(),
        ]);

        return $payments->count();
    }

    /**
     * Initiiert Erstattung für Widerruf gemäß § 356a BGB
     *
     * Bei einem Widerruf müssen alle geleisteten Zahlungen innerhalb von
     * 14 Tagen erstattet werden.
     *
     * @param  Membership  $membership  Die widerrufene Mitgliedschaft
     * @param  float  $refundAmount  Der zu erstattende Betrag
     * @return bool True wenn Erstattung erfolgreich initiiert wurde
     */
    public function initiateRefund(Membership $membership, float $refundAmount): bool
    {
        if ($refundAmount <= 0) {
            return true;
        }

        try {
            // Alle bezahlten Zahlungen für diese Mitgliedschaft abrufen
            $paidPayments = $membership->payments()
                ->whereIn('status', ['paid', 'completed'])
                ->orderBy('paid_date', 'desc')
                ->get();

            $remainingRefund = $refundAmount;

            foreach ($paidPayments as $payment) {
                if ($remainingRefund <= 0) {
                    break;
                }

                $paymentRefundAmount = min($payment->amount, $remainingRefund);

                if ($payment->isMolliePaymentMethod() && $payment->mollie_payment_id) {
                    // Mollie-Zahlung: Refund direkt über die Mollie-API auslösen.
                    // Es wird kein eigenes Payment angelegt und der lokale Status bleibt auf "paid".
                    // Mollie sendet anschließend automatisch einen Webhook, welcher alle
                    // weiteren Aktionen im System ausführt (Refund-Eintrag, negatives Payment,
                    // Status-Update der Original-Zahlung).
                    $this->mollieService->createRefund(
                        $membership->member->gym,
                        $payment->mollie_payment_id,
                        $paymentRefundAmount,
                        "Erstattung Widerruf gemäß § 356a BGB - Ref: #{$payment->id}",
                    );

                    Log::info('Mollie refund initiated via API', [
                        'payment_id' => $payment->id,
                        'mollie_payment_id' => $payment->mollie_payment_id,
                        'amount' => $paymentRefundAmount,
                    ]);
                } else {
                    // Nicht-Mollie-Zahlung: Erstattungszahlung lokal erstellen
                    Payment::create([
                        'gym_id' => $payment->gym_id,
                        'membership_id' => $membership->id,
                        'member_id' => $membership->member_id,
                        'amount' => -$paymentRefundAmount, // Negativer Betrag für Erstattung
                        'currency' => $payment->currency,
                        'description' => "Erstattung Widerruf - Ref: #{$payment->id}",
                        'status' => 'pending',
                        'payment_method' => $payment->payment_method,
                        'execution_date' => now()->addDays(14), // Max. 14 Tage gemäß § 356a BGB
                        'due_date' => now()->addDays(14),
                        'transaction_id' => $payment->id, // Verknüpfung zur Original-Zahlung
                        'notes' => "Erstattung aufgrund Widerruf gemäß § 356a BGB | Original-Zahlung: #{$payment->id}",
                        'metadata' => [
                            'payment_type' => 'withdrawal_refund',
                            'original_payment_id' => $payment->id,
                            'withdrawal_date' => now()->toIso8601String(),
                            'membership_id' => $membership->id,
                        ],
                    ]);

                    // Original-Zahlung als erstattet markieren (nur bei Nicht-Mollie)
                    $payment->update([
                        'status' => 'refunded',
                        'notes' => $payment->notes.' | Erstattet aufgrund Widerruf am '.now()->format('d.m.Y H:i'),
                    ]);
                }

                $remainingRefund -= $paymentRefundAmount;
            }

            Log::info('Refund initiated for withdrawal', [
                'membership_id' => $membership->id,
                'refund_amount' => $refundAmount,
                'payments_refunded' => $paidPayments->count(),
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to initiate refund for withdrawal', [
                'membership_id' => $membership->id,
                'refund_amount' => $refundAmount,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
