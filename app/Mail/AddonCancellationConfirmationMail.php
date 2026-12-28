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
 * Confirms receipt and end date of an add-on the member cancelled in the app
 * (§ 312k BGB).
 *
 * The text is fixed instead of an editable template, so the required details
 * cannot get lost.
 */
class AddonCancellationConfirmationMail extends Mailable implements MemberMail
{
    use Queueable, SerializesModels;

    public function __construct(
        public Member $member,
        public Membership $membership,
        public Addon $addon,
        public Gym $gym,
        public Carbon $receivedAt,
        public Carbon $effectiveAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [
                new Address($this->gym->email, $this->gym->name),
            ],
            subject: "Kündigungsbestätigung: {$this->addon->name} - {$this->gym->name}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.addon-cancellation-confirmation');
    }
}
