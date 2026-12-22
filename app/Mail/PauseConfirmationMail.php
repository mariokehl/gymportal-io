<?php

namespace App\Mail;

use App\Mail\Contracts\MemberMail;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Services\EmailTemplateService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the member that a pause of the contract was entered, with the pause
 * period and the contract end it moves to. Uses the gym's "pause" template
 * when there is one.
 */
class PauseConfirmationMail extends Mailable implements MemberMail
{
    use Queueable, SerializesModels;

    public function __construct(
        public Member $member,
        public Membership $membership,
        public Gym $gym,
    ) {}

    public function envelope(): Envelope
    {
        $rendered = $this->rendered();

        return new Envelope(
            replyTo: [
                new Address($this->gym->email, $this->gym->name),
            ],
            subject: $rendered
                ? $rendered['subject']
                : "Bestätigung deiner Vertragspause - {$this->gym->name}",
        );
    }

    public function content(): Content
    {
        $rendered = $this->rendered();

        if ($rendered) {
            return new Content(
                view: 'emails.template-based',
                with: [
                    'renderedContent' => $rendered['body'],
                    'member' => $this->member,
                    'gym' => $this->gym,
                ]
            );
        }

        return new Content(
            view: 'emails.pause-confirmation-fallback',
            with: [
                'member' => $this->member,
                'membership' => $this->membership,
                'gym' => $this->gym,
            ]
        );
    }

    private function rendered(): ?array
    {
        $emailTemplateService = new EmailTemplateService;

        return $emailTemplateService->getAndRenderTemplate(
            $this->gym,
            'pause',
            $this->member,
            $emailTemplateService->buildPausePlaceholders($this->membership),
        );
    }
}
