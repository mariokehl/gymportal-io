<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    /** Local statuses of a payment whose amount is still owed. */
    public const DUNNABLE_STATUSES = ['pending', 'failed'];

    /** Mollie statuses of a transaction that is still being processed. */
    public const MOLLIE_PROCESSING_STATUSES = ['open', 'pending'];

    /** Payment methods the dunning process never acts on. */
    public const NON_DUNNABLE_METHODS = ['cash'];

    protected $fillable = [
        'gym_id',
        'membership_id',
        'mollie_payment_id',
        'amount',
        'currency',
        'description',
        'status',
        'mollie_status',
        'checkout_url',
        'user_id',
        'member_id',
        'invoice_id',
        'metadata',
        'failed_at',
        'canceled_at',
        'expired_at',
        'webhook_processed_at',
        'execution_date',
        'due_date',
        'paid_date',
        'payment_method',
        'is_credit_topup',
        'transaction_id',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'is_credit_topup' => 'boolean',
        'execution_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'paid_date' => 'date:Y-m-d',
        'canceled_at' => 'datetime',
        'failed_at' => 'datetime',
        'expired_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected $appends = ['status_text', 'status_color', 'payment_method_text', 'is_within_pause'];

    /** Metadata key set while a Mollie collection has no confirmed result. */
    public const MOLLIE_COLLECTION_STARTED_KEY = 'mollie_collection_started_at';

    /** Set on the instance that started the collection, which is not interrupted. */
    private bool $startedMollieCollection = false;

    /**
     * Whether an earlier Mollie collection was started without its result
     * being stored, so the payment may already exist at Mollie.
     */
    public function hasInterruptedMollieCollection(): bool
    {
        return ! $this->startedMollieCollection
            && ! $this->mollie_payment_id
            && ! empty($this->metadata[self::MOLLIE_COLLECTION_STARTED_KEY]);
    }

    /**
     * Remember that a Mollie collection is about to start. An existing mark is
     * kept, since it states since when a payment may exist at Mollie.
     */
    public function markMollieCollectionStarted(): void
    {
        if ($this->hasInterruptedMollieCollection()) {
            return;
        }

        $this->update([
            'metadata' => array_merge($this->metadata ?? [], [
                self::MOLLIE_COLLECTION_STARTED_KEY => now()->toIso8601String(),
            ]),
        ]);

        $this->startedMollieCollection = true;
    }

    /**
     * Whether this payment falls into its membership's pause period.
     *
     * Both dates are checked, mirroring the frontend's isScheduledInFuture():
     * the row is marked as soon as either of them lies inside the pause. Note
     * that ProcessMembershipPayments deliberately decides on the due date
     * alone — this is a display hint, not the rule for skipping a charge.
     *
     * Returns false unless the membership is already loaded, so serializing a
     * list of payments never triggers a query per row.
     */
    public function getIsWithinPauseAttribute(): bool
    {
        if (! $this->relationLoaded('membership')) {
            return false;
        }

        $membership = $this->membership;

        if (! $membership) {
            return false;
        }

        foreach ([$this->due_date, $this->execution_date] as $date) {
            if ($date && $membership->isDateWithinPause(Carbon::parse($date))) {
                return true;
            }
        }

        return false;
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function gym()
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * Get all refunds for this payment.
     */
    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Get all chargebacks for this payment.
     */
    public function chargebacks()
    {
        return $this->hasMany(Chargeback::class);
    }

    /**
     * Get the original payment (for refunds/chargebacks linked via transaction_id).
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.50')]
    public function originalPayment()
    {
        return $this->belongsTo(Payment::class, 'transaction_id', 'id');
    }

    /**
     * Get related payments (refunds/chargebacks) that reference this payment via transaction_id.
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.50')]
    public function relatedPayments()
    {
        return $this->hasMany(Payment::class, 'transaction_id', 'id');
    }

    public function getStatusTextAttribute()
    {
        return PaymentStatus::labelFor($this->status);
    }

    public function getStatusColorAttribute()
    {
        return PaymentStatus::colorFor($this->status);
    }

    public function getFormattedAmountAttribute()
    {
        return number_format($this->amount, 2, ',', '.').' €';
    }

    public function getPaymentMethodTextAttribute()
    {
        return [
            'sepa_direct_debit' => 'SEPA-Lastschrift',
            'creditcard' => 'Kreditkarte',
            'banktransfer' => 'Banküberweisung',
            'cash' => 'Barzahlung',
            'invoice' => 'Rechnung',
            'mollie_creditcard' => 'Mollie: Kreditkarte',
            'mollie_directdebit' => 'Mollie: SEPA-Lastschrift',
            'mollie_paypal' => 'Mollie: PayPal',
            'mollie_klarna' => 'Mollie: Klarna',
            'mollie_banktransfer' => 'Mollie: SEPA-Überweisung',
            'mollie_paymentlink' => 'Mollie: Zahlungslink',
            'credit' => 'Guthaben',
            'dunning_fee' => 'Mahngebühr',
        ][$this->payment_method] ?? $this->payment_method;
    }

    /**
     * Limit the query to payments of gyms that are in their trial or have an
     * active subscription.
     */
    public function scopeOfGymsWithActiveAccess($query)
    {
        return $query->whereHas('gym', fn ($q) => $q->withActiveAccess());
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopePaid($query)
    {
        return $query->where('status', 'paid');
    }

    public function scopeFailed($query)
    {
        return $query->where('status', 'failed');
    }

    public function scopeRefunded($query)
    {
        return $query->where('status', 'refunded');
    }

    public function scopeCanceled($query)
    {
        return $query->where('status', 'canceled');
    }

    /**
     * Pending payments the payment run would collect today: the execution
     * date has been reached, or the due date when no execution date is set.
     */
    public function scopeDue($query)
    {
        $today = Carbon::today()->toDateString();

        return $query->where('status', 'pending')
            ->where(function ($q) use ($today) {
                $q->where('execution_date', '<=', $today)
                    ->orWhere(function ($q) use ($today) {
                        $q->whereNull('execution_date')
                            ->where('due_date', '<=', $today);
                    });
            });
    }

    public function scopeOverdue($query)
    {
        return $query->where('status', 'pending')
            ->where('due_date', '<', now());
    }

    /**
     * Overdue claims the member still owes and the dunning process covers.
     *
     * Besides open payments this covers payments Mollie reported as failed:
     * nothing replaces them, so the money is still outstanding. Expired
     * payments and cash payments are not dunned.
     */
    public function scopeOutstanding($query)
    {
        return $query->whereIn('status', self::DUNNABLE_STATUSES)
            ->where('due_date', '<', now())
            ->where(function ($q) {
                $q->whereNull('payment_method')
                    ->orWhereNotIn('payment_method', self::NON_DUNNABLE_METHODS);
            });
    }

    /**
     * Outstanding claims that the dunning process and the collection handover
     * act on right now.
     *
     * A transaction Mollie is still processing (e.g. a SEPA direct debit
     * before settlement) is left out, since it may well be paid in a few days.
     */
    public function scopeDunnable($query)
    {
        return $query->outstanding()
            ->where(function ($q) {
                $q->whereNull('mollie_payment_id')
                    ->orWhereNull('mollie_status')
                    ->orWhereNotIn('mollie_status', self::MOLLIE_PROCESSING_STATUSES);
            });
    }

    /**
     * The date a claim actually became overdue: the later one of the due date
     * and the execution date. A payment executed after its due date only starts
     * running from the execution, while an early or missing execution date
     * leaves the due date in charge.
     */
    public function getOverdueSinceAttribute(): ?Carbon
    {
        $dueDate = $this->due_date ? Carbon::parse($this->due_date) : null;
        $executionDate = $this->execution_date ? Carbon::parse($this->execution_date) : null;

        if (! $dueDate) {
            return $executionDate;
        }

        return $executionDate && $executionDate->greaterThan($dueDate) ? $executionDate : $dueDate;
    }

    /**
     * Check if payment can be canceled
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.5')]
    public function canBeCanceled(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if payment can be marked as paid
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.5')]
    public function canBeMarkedAsPaid(): bool
    {
        return $this->status === 'pending';
    }

    /**
     * Check if payment can be refunded
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.5')]
    public function canBeRefunded(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * Check if the execution date may be set or overwritten manually.
     *
     * Only pending payments (no credit top-ups) that have not been handed over
     * to a payment provider yet can still be rescheduled.
     */
    public function canUpdateExecutionDate(): bool
    {
        return $this->status === 'pending'
            && ! $this->is_credit_topup
            && blank($this->mollie_payment_id)
            && blank($this->transaction_id);
    }

    /**
     * Check if this payment uses a Mollie payment method.
     */
    public function isMolliePaymentMethod(): bool
    {
        return str_starts_with($this->payment_method ?? '', 'mollie_');
    }
}
