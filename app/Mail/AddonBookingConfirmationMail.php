<?php

namespace App\Mail;

use App\Mail\Contracts\MemberMail;
use App\Models\Addon;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Confirms an add-on the member booked in the app (§ 312f BGB).
 *
 * The text is fixed instead of an editable template, so the required details
 * cannot get lost.
 */
class AddonBookingConfirmationMail extends Mailable implements MemberMail
{
    use Queueable, SerializesModels;

    /**
     * @param  array{price: float, trial_granted: bool, trial_ends_at: ?string, due_now: float, due_now_until: ?string, first_billing_date: string}  $quote  Terms of the booking
     */
    public function __construct(
        public Member $member,
        public Membership $membership,
        public Addon $addon,
        public Gym $gym,
        public array $quote,
        public Carbon $bookedAt,
        public ?string $paymentAccount = null,
        public ?string $termsUrl = null,
        public ?string $withdrawalUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [
                new Address($this->gym->email, $this->gym->name),
            ],
            subject: "Buchungsbestätigung: {$this->addon->name} - {$this->gym->name}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.addon-booking-confirmation');
    }
}
