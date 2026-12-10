<?php

namespace App\Listeners;

use App\Services\Mail\HtmlToPlainTextConverter;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

/**
 * Adds a text/plain part to every outgoing HTML-only e-mail.
 *
 * Spam filters penalise messages without a text alternative (SpamAssassin
 * rule MIME_HTML_ONLY). Mails that already define their own text part, such
 * as markdown mailables, are left untouched.
 */
class AddPlainTextAlternative
{
    public function __construct(
        private readonly HtmlToPlainTextConverter $converter
    ) {}

    public function handle(MessageSending $event): void
    {
        $message = $event->message;

        if (! $message instanceof Email || $message->getTextBody() !== null) {
            return;
        }

        $html = $message->getHtmlBody();

        if (is_resource($html)) {
            $html = stream_get_contents($html, -1, 0);
        }

        if (! is_string($html) || trim($html) === '') {
            return;
        }

        $charset = $message->getHtmlCharset() ?? 'utf-8';
        $text = $this->converter->convert($html, $charset);

        if ($text !== '') {
            $message->text($text, $charset);
        }
    }
}
