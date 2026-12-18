<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Models\Chargeback;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\WidgetRegistration;
use App\Services\CreditLedgerService;
use App\Services\GuestCheckoutService;
use App\Services\MemberStatusService;
use App\Services\MollieService;
use App\Services\WidgetService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Mollie\Api\Resources\Payment as MolliePayment;

class MollieWebhookController extends Controller
{
    public function __construct(
        private WidgetService $widgetService
    ) {}

    /**
     * Mollie Webhook verarbeiten
     */
    public function handle(Request $request)
    {
        try {
            $payload = $request->json()->all();

            // Hook ping
            if (data_get($payload, 'resource') === 'event' &&
                data_get($payload, 'type') === 'hook.ping') {
                return response('OK', 200);
            }

            // Payment Link Event (z.B. payment-link.paid)
            if (data_get($payload, 'resource') === 'event' &&
                str_starts_with(data_get($payload, 'type', ''), 'payment-link.')) {
                Log::info('Mollie webhook: Payment link event received', [
                    'event_id' => data_get($payload, 'id'),
                    'type' => data_get($payload, 'type'),
                    'entity_id' => data_get($payload, 'entityId'),
                    'paid_at' => data_get($payload, '_embedded.entity.paidAt'),
                    'amount' => data_get($payload, '_embedded.entity.amount'),
                ]);

                return response(null, 204);
            }

            $paymentId = $request->input('id');

            if (! $paymentId) {
                return response('Payment ID missing', 400);
            }

            // Lokale Payment-Referenz finden
            $localPayment = Payment::where('mollie_payment_id', $paymentId)->first();

            if (! $localPayment) {
                Log::warning('Mollie webhook: Payment reference not found', ['payment_id' => $paymentId]);

                return response('Payment not found', 404);
            }

            $gym = Gym::findOrFail($localPayment->gym_id);
            $mollieService = app(MollieService::class);

            // Payment Link Handling: Status über zugehörige Payments ermitteln
            if (str_starts_with($paymentId, 'pl_')) {
                $molliePayment = $mollieService->getPaidPaymentForLink($gym, $paymentId);

                if (! $molliePayment) {
                    Log::info('Mollie webhook: Payment link has no paid payment yet', ['payment_link_id' => $paymentId]);

                    return response('OK', 200);
                }

                // Mollie Payment ID mit der tatsächlichen Payment ID überschreiben
                $localPayment->update(['mollie_payment_id' => $molliePayment->id]);
                $paymentId = $molliePayment->id;

                Log::info('Mollie webhook: Resolved payment link to payment', [
                    'payment_link_id' => $localPayment->getOriginal('mollie_payment_id'),
                    'mollie_payment_id' => $paymentId,
                ]);
            } else {
                // Aktuellen Payment-Status von Mollie abrufen
                $molliePayment = $mollieService->getPayment($gym, $paymentId);
            }

            // Status aktualisieren
            $oldStatus = $localPayment->status;
            $localPayment->update([
                'status' => $mollieService->mapMollieStatus($molliePayment->status),
                'mollie_status' => $molliePayment->status,
                'paid_date' => $molliePayment->isPaid() ? now() : null,
                'failed_at' => $molliePayment->isFailed() ? now() : null,
                'canceled_at' => $molliePayment->isCanceled() ? now() : null,
                'expired_at' => $molliePayment->isExpired() ? now() : null,
                'metadata' => array_filter([
                    ...($localPayment->metadata ?? []),
                    'change_payment_state_url' => $molliePayment->_links->changePaymentState->href ?? null,
                ]),
                'webhook_processed_at' => now(),
            ]);

            // Guest purchases grant their product (or give the redeemed credit
            // back) instead of touching any membership.
            if (GuestCheckoutService::isGuestPurchase($localPayment)) {
                app(GuestCheckoutService::class)->handleWebhook($localPayment, $molliePayment);

                $this->processRefunds($gym, $localPayment, $molliePayment, $mollieService);
                $this->processChargebacks($gym, $localPayment, $molliePayment, $mollieService);

                return response('OK', 200);
            }

            // Prüfen ob es sich um eine 1. Zahlung zur Kreditkarten-Authorisierung handelt
            $isFirstCreditCardPayment = $molliePayment->sequenceType === 'first'
                && $molliePayment->method === 'creditcard';

            // Wenn 1. Kreditkarten-Authorisierung erfolgreich war
            if ($isFirstCreditCardPayment && $molliePayment->isPaid() && $oldStatus !== 'paid') {
                $this->handleFirstCreditCardPayment($gym, $localPayment, $molliePayment, $paymentId);

                return response('OK', 200);
            }

            // Wenn Payment neu bezahlt wurde (reguläre Zahlung, keine Authorisierung)
            if ($molliePayment->isPaid() && $oldStatus !== 'paid') {
                $this->handlePaymentPaid($gym, $localPayment, $molliePayment, $mollieService, $paymentId);
            }

            // Wenn Payment fehlgeschlagen und Mitglied aktiv ist
            if ($molliePayment->isFailed() && $oldStatus !== 'failed') {
                $this->handlePaymentFailed($gym, $localPayment, $paymentId);
            }

            // Refunds verarbeiten
            $this->processRefunds($gym, $localPayment, $molliePayment, $mollieService);

            // Chargebacks verarbeiten
            $this->processChargebacks($gym, $localPayment, $molliePayment, $mollieService);

            return response('OK', 200);

        } catch (\Exception $e) {
            Log::error('Mollie webhook processing failed', [
                'payment_id' => $request->input('id'),
                'error' => $e->getMessage(),
                'request' => $request->all(),
            ]);

            return response('Webhook processing failed', 500);
        }
    }

    /**
     * Handle first credit card authorization payment
     */
    private function handleFirstCreditCardPayment(Gym $gym, Payment $localPayment, $molliePayment, string $paymentId): void
    {
        $member = $localPayment->member;
        $membership = $localPayment->membership;

        // Member und Membership aktivieren
        $member->update(['status' => 'active']);
        if ($membership) {
            if (! $membership->activateMembership()) {
                $membership->update(['status' => 'active']);
            }
        }

        // PaymentMethod mit Mandat-Daten aktivieren
        $paymentMethod = PaymentMethod::where('member_id', $member->id)
            ->where('type', 'mollie_creditcard')
            ->where('status', 'pending')
            ->first();

        if ($paymentMethod) {
            $paymentMethod->update([
                'status' => 'active',
                'mollie_customer_id' => $molliePayment->customerId,
                'mollie_mandate_id' => $molliePayment->mandateId,
            ]);
            $paymentMethod->activateSepaMandate();
        }

        // Widget-Registrierung abschließen
        WidgetRegistration::where('gym_id', $gym->id)
            ->where('payment_data', 'like', '%'.$molliePayment->id.'%')
            ->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

        // Analytics
        $this->widgetService->trackEvent($gym, 'mollie_webhook_creditcard_authorized', 'payment_webhook', [
            'member_id' => $member->id,
            'membership_id' => $membership?->id,
            'payment_method' => 'creditcard',
            'mollie_payment_id' => $paymentId,
            'mollie_mandate_id' => $molliePayment->mandateId,
        ]);

        Log::info('Mollie webhook: Credit card authorization completed', [
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'payment_id' => $paymentId,
            'mandate_id' => $molliePayment->mandateId,
        ]);
    }

    /**
     * Handle regular payment paid
     */
    private function handlePaymentPaid(Gym $gym, Payment $localPayment, MolliePayment $molliePayment, MollieService $mollieService, string $paymentId): void
    {
        $member = $localPayment->member;
        $membership = $localPayment->membership;

        // A confirmed credit top-up: grant the credit now (idempotent) and stop.
        if ($localPayment->is_credit_topup) {
            app(CreditLedgerService::class)->creditFromPaidTopup($localPayment);

            Log::info('Mollie webhook: Credit top-up confirmed and credited', [
                'gym_id' => $gym->id,
                'member_id' => $member?->id,
                'payment_id' => $paymentId,
                'amount' => $localPayment->amount,
            ]);

            return;
        }

        // Member und Membership aktivieren
        if ($member) {
            // Only activate when no further outstanding balance remains.
            // With e.g. two failed payments, settling only the first one is
            // not enough to set the status back to "active".
            $hasOutstandingBalance = Member::query()
                ->whereKey($member->id)
                ->hasOutstandingBalance()
                ->exists();

            if ($member->status === 'overdue' && ! $hasOutstandingBalance) {
                $member->update(['status' => 'active']);
                app(MemberStatusService::class)->handleStatusChangeActions(
                    $member,
                    'overdue',
                    'active',
                    null,
                    'payment_resolved'
                );
            }
        }

        // Widget-Registrierung abschließen
        WidgetRegistration::where('gym_id', $gym->id)
            ->where('payment_data', 'like', '%'.$molliePayment->id.'%')
            ->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

        // PaymentMethod aktualisieren (nicht für Zahlungslinks)
        if ($member && $localPayment->payment_method !== 'mollie_paymentlink') {
            $mollieService->activateMolliePaymentMethod($gym, $member->id, $localPayment->payment_method);
        }

        // Analytics
        $this->widgetService->trackEvent($gym, 'mollie_webhook_paid', 'payment_webhook', [
            'member_id' => $member?->id,
            'membership_id' => $membership?->id,
            'payment_method' => $localPayment->payment_method,
            'amount' => $localPayment->amount,
            'mollie_payment_id' => $paymentId,
        ]);

        Log::info('Mollie webhook: Payment completed', [
            'gym_id' => $gym->id,
            'member_id' => $member?->id,
            'payment_id' => $paymentId,
        ]);
    }

    /**
     * Handle payment failed
     */
    private function handlePaymentFailed(Gym $gym, Payment $localPayment, string $paymentId): void
    {
        $member = $localPayment->member;

        if ($member && $member->status === 'active') {
            $memberStatusService = app(MemberStatusService::class);
            $memberStatusService->handlePaymentFailed($member, [
                'mollie_payment_id' => $paymentId,
                'amount' => $localPayment->amount,
                'payment_method' => $localPayment->payment_method,
                'gym_id' => $gym->id,
            ]);

            // Analytics
            $this->widgetService->trackEvent($gym, 'mollie_webhook_failed', 'payment_webhook', [
                'member_id' => $member->id,
                'payment_method' => $localPayment->payment_method,
                'amount' => $localPayment->amount,
                'mollie_payment_id' => $paymentId,
            ]);

            Log::warning('Mollie webhook: Payment failed, member set to overdue', [
                'gym_id' => $gym->id,
                'member_id' => $member->id,
                'payment_id' => $paymentId,
            ]);
        }
    }

    /**
     * Process refunds from Mollie webhook
     */
    private function processRefunds(Gym $gym, Payment $localPayment, $molliePayment, MollieService $mollieService): void
    {
        try {
            $mollieRefunds = $mollieService->getRefunds($gym, $molliePayment->id);

            foreach ($mollieRefunds as $mollieRefund) {
                // Prüfen ob Refund bereits existiert
                $existingRefund = Refund::where('mollie_refund_id', $mollieRefund->id)->first();

                if ($existingRefund) {
                    // Status aktualisieren falls geändert
                    if ($existingRefund->mollie_status !== $mollieRefund->status) {
                        $existingRefund->update([
                            'status' => $this->mapMollieRefundStatus($mollieRefund->status),
                            'mollie_status' => $mollieRefund->status,
                        ]);

                        // Zugehöriges Refund-Payment aktualisieren
                        $refundPayment = Payment::where('mollie_payment_id', $mollieRefund->id)->first();
                        if ($refundPayment) {
                            $refundPayment->update([
                                'status' => $this->mapMollieRefundStatus($mollieRefund->status) === 'refunded' ? 'refunded' : 'pending',
                                'mollie_status' => $mollieRefund->status,
                                'paid_date' => $mollieRefund->status === 'refunded' ? now() : $refundPayment->paid_date,
                            ]);
                        }
                    }

                    continue;
                }

                // Neuen Refund anlegen
                $refund = Refund::create([
                    'payment_id' => $localPayment->id,
                    'mollie_refund_id' => $mollieRefund->id,
                    'amount' => $mollieRefund->amount->value,
                    'currency' => $mollieRefund->amount->currency,
                    'description' => $mollieRefund->description,
                    'status' => $this->mapMollieRefundStatus($mollieRefund->status),
                    'mollie_status' => $mollieRefund->status,
                ]);

                // Refund-Payment als eigene Zahlung anlegen (verknüpft via transaction_id)
                $refundPayment = Payment::create([
                    'gym_id' => $localPayment->gym_id,
                    'membership_id' => $localPayment->membership_id,
                    'member_id' => $localPayment->member_id,
                    'mollie_payment_id' => $mollieRefund->id,
                    'amount' => -abs($mollieRefund->amount->value),
                    'currency' => $mollieRefund->amount->currency,
                    'description' => 'Rückerstattung: '.($mollieRefund->description ?? $localPayment->description),
                    'status' => $this->mapMollieRefundStatus($mollieRefund->status) === 'refunded' ? 'refunded' : 'pending',
                    'mollie_status' => $mollieRefund->status,
                    'payment_method' => $localPayment->payment_method,
                    'due_date' => now()->format('Y-m-d'),
                    'paid_date' => $mollieRefund->status === 'refunded' ? now() : null,
                ]);

                // Original-Payment-Status aktualisieren
                $this->updatePaymentRefundStatus($localPayment, $molliePayment);

                Log::info('Mollie webhook: Refund processed', [
                    'gym_id' => $gym->id,
                    'payment_id' => $localPayment->id,
                    'refund_id' => $refund->id,
                    'refund_payment_id' => $refundPayment->id,
                    'mollie_refund_id' => $mollieRefund->id,
                    'amount' => $mollieRefund->amount->value,
                ]);

                // Analytics
                $this->widgetService->trackEvent($gym, 'mollie_webhook_refund', 'payment_webhook', [
                    'payment_id' => $localPayment->id,
                    'refund_id' => $refund->id,
                    'amount' => $mollieRefund->amount->value,
                    'mollie_refund_id' => $mollieRefund->id,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Mollie webhook: Failed to process refunds', [
                'payment_id' => $localPayment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Format the Mollie chargeback reason as "CODE: description".
     */
    private function formatChargebackReason(?object $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $formatted = collect([$reason->code ?? null, $reason->description ?? null])
            ->filter()
            ->implode(': ');

        return $formatted !== '' ? $formatted : null;
    }

    /**
     * Process chargebacks from Mollie webhook
     */
    private function processChargebacks(Gym $gym, Payment $localPayment, $molliePayment, MollieService $mollieService): void
    {
        try {
            $mollieChargebacks = $mollieService->getChargebacks($gym, $molliePayment->id);

            foreach ($mollieChargebacks as $mollieChargeback) {
                // Prüfen ob Chargeback bereits existiert
                $existingChargeback = Chargeback::where('mollie_chargeback_id', $mollieChargeback->id)->first();

                if ($existingChargeback) {
                    continue;
                }

                $reason = $this->formatChargebackReason($mollieChargeback->reason ?? null);
                $chargebackFee = $mollieService->getChargebackFee(
                    $molliePayment->method ?? null,
                    $mollieChargeback->reason->code ?? null,
                );

                // Neuen Chargeback anlegen
                $chargeback = Chargeback::create([
                    'payment_id' => $localPayment->id,
                    'mollie_chargeback_id' => $mollieChargeback->id,
                    'amount' => $mollieChargeback->amount->value,
                    'currency' => $mollieChargeback->amount->currency,
                    'status' => 'received',
                    'mollie_status' => 'chargeback',
                    'reason' => $reason,
                    'chargeback_date' => $mollieChargeback->createdAt ? Carbon::parse($mollieChargeback->createdAt) : now(),
                ]);

                // Chargeback-Payment als eigene Zahlung anlegen (verknüpft via transaction_id)
                $chargebackPayment = Payment::create([
                    'gym_id' => $localPayment->gym_id,
                    'membership_id' => $localPayment->membership_id,
                    'member_id' => $localPayment->member_id,
                    'mollie_payment_id' => $mollieChargeback->id,
                    'amount' => -abs($mollieChargeback->amount->value),
                    'currency' => $mollieChargeback->amount->currency,
                    'description' => 'Rückbuchung (Chargeback): '.$localPayment->description,
                    'status' => 'chargeback',
                    'mollie_status' => 'chargeback',
                    'payment_method' => $localPayment->payment_method,
                    'due_date' => now()->format('Y-m-d'),
                    'paid_date' => now(),
                    'notes' => $reason,
                ]);

                // Ausgleichszahlung mit Mollie-Zahlungslink erstellen
                $compensationPayment = Payment::create([
                    'gym_id' => $localPayment->gym_id,
                    'membership_id' => $localPayment->membership_id,
                    'member_id' => $localPayment->member_id,
                    'amount' => abs($mollieChargeback->amount->value) + $chargebackFee,
                    'currency' => $mollieChargeback->amount->currency,
                    'description' => ($chargebackFee > 0
                        ? 'Ausgleichszahlung inkl. '.number_format($chargebackFee, 2, ',', '').' € Gebühr: '
                        : 'Ausgleichszahlung: ').$localPayment->description,
                    'status' => 'pending',
                    'payment_method' => 'mollie_paymentlink',
                    'due_date' => now()->format('Y-m-d'),
                    'notes' => $mollieChargeback->id,
                ]);

                // Mollie-Zahlungslink für die Ausgleichszahlung erstellen
                $checkoutUrl = null;
                try {
                    $mollieService->createPaymentLink($compensationPayment);
                    $compensationPayment->refresh();
                    $checkoutUrl = $compensationPayment->checkout_url;
                } catch (\Exception $e) {
                    Log::error('Mollie webhook: Failed to create payment link for chargeback compensation', [
                        'compensation_payment_id' => $compensationPayment->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                // Active members become overdue; for all others staff is notified directly
                $member = $localPayment->member;
                app(MemberStatusService::class)->handleChargeback($gym, $member, [
                    'mollie_payment_id' => $molliePayment->id,
                    'amount' => $localPayment->amount,
                    'payment_method' => $localPayment->payment_method,
                    'gym_id' => $gym->id,
                    'reason' => 'chargeback',
                    'checkout_url' => $checkoutUrl,
                    'chargeback_reason' => $reason,
                    'fee' => $chargebackFee,
                    'payment_id' => $localPayment->id,
                    'compensation_payment_id' => $compensationPayment->id,
                    'mollie_chargeback_id' => $mollieChargeback->id,
                ]);

                Log::warning('Mollie webhook: Chargeback received', [
                    'gym_id' => $gym->id,
                    'payment_id' => $localPayment->id,
                    'chargeback_id' => $chargeback->id,
                    'chargeback_payment_id' => $chargebackPayment->id,
                    'mollie_chargeback_id' => $mollieChargeback->id,
                    'amount' => $mollieChargeback->amount->value,
                    'fee' => $chargebackFee,
                    'reason' => $reason,
                    'member_id' => $member?->id,
                ]);

                // Analytics
                $this->widgetService->trackEvent($gym, 'mollie_webhook_chargeback', 'payment_webhook', [
                    'payment_id' => $localPayment->id,
                    'chargeback_id' => $chargeback->id,
                    'amount' => $mollieChargeback->amount->value,
                    'mollie_chargeback_id' => $mollieChargeback->id,
                    'member_id' => $member?->id,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Mollie webhook: Failed to process chargebacks', [
                'payment_id' => $localPayment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Map Mollie refund status to local status
     */
    private function mapMollieRefundStatus(string $mollieStatus): string
    {
        return match ($mollieStatus) {
            'queued' => 'pending',
            'pending' => 'processing',
            'processing' => 'processing',
            'refunded' => 'refunded',
            'failed' => 'failed',
            default => 'pending'
        };
    }

    /**
     * Update payment status based on refund amounts
     */
    private function updatePaymentRefundStatus(Payment $payment, $molliePayment): void
    {
        $amountRefunded = floatval($molliePayment->amountRefunded->value ?? 0);
        $amountOriginal = floatval($molliePayment->amount->value);

        if ($amountRefunded >= $amountOriginal) {
            $payment->update(['status' => 'refunded']);
        } elseif ($amountRefunded > 0) {
            $payment->update(['status' => 'partially_refunded']);
        }
    }
}
