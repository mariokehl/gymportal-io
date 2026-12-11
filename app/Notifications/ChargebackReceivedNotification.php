<?php

namespace App\Notifications;

use App\Models\Gym;
use App\Models\Member;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells gym staff about a chargeback that did not change the member status,
 * e.g. because the member is already overdue, cancelled or paused, or because
 * the payment belongs to no member at all.
 */
class ChargebackReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{amount?: float|string, fee?: float, chargeback_reason?: ?string, payment_id?: int, compensation_payment_id?: int, mollie_chargeback_id?: string}  $chargebackData
     */
    public function __construct(
        public Gym $gym,
        public ?Member $member,
        public array $chargebackData = []
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'chargeback_received',
            'title' => 'Rücklastschrift eingegangen',
            'message' => $this->buildMessage(),
            'member' => $this->member ? [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'first_name' => $this->member->first_name,
                'last_name' => $this->member->last_name,
                'email' => $this->member->email,
                'status' => $this->member->status,
            ] : null,
            'payment' => [
                'amount' => $this->formatAmount($this->chargebackData['amount'] ?? null),
                'fee' => $this->formatAmount($this->chargebackData['fee'] ?? null),
                'reason' => $this->chargebackData['chargeback_reason'] ?? null,
                'payment_id' => $this->chargebackData['payment_id'] ?? null,
                'compensation_payment_id' => $this->chargebackData['compensation_payment_id'] ?? null,
                'mollie_chargeback_id' => $this->chargebackData['mollie_chargeback_id'] ?? null,
            ],
            'gym_id' => $this->gym->id,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toBroadcast(object $notifiable): array
    {
        return [
            'type' => 'chargeback_received',
            'title' => 'Rücklastschrift eingegangen',
            'message' => $this->buildMessage(),
            'member_id' => $this->member?->id,
            'member_number' => $this->member?->member_number,
            'gym_id' => $this->gym->id,
        ];
    }

    private function buildMessage(): string
    {
        $amount = $this->formatAmount($this->chargebackData['amount'] ?? null);
        $subject = $this->member
            ? "von {$this->member->first_name} {$this->member->last_name}"
            : 'ohne zugeordnetes Mitglied';

        $message = $amount
            ? "Rücklastschrift über {$amount} {$subject}."
            : "Rücklastschrift {$subject}.";

        if (! empty($this->chargebackData['chargeback_reason'])) {
            $message .= " Grund: {$this->chargebackData['chargeback_reason']}.";
        }

        return $message.' Eine Ausgleichszahlung wurde angelegt.';
    }

    private function formatAmount(float|string|null $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        return number_format((float) $amount, 2, ',', '.').' EUR';
    }
}
