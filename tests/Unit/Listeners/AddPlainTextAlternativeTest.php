<?php

namespace Tests\Unit\Listeners;

use App\Listeners\AddPlainTextAlternative;
use App\Services\Mail\HtmlToPlainTextConverter;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

class AddPlainTextAlternativeTest extends TestCase
{
    private function handle(Email $email): void
    {
        (new AddPlainTextAlternative(new HtmlToPlainTextConverter))->handle(new MessageSending($email));
    }

    #[Test]
    public function it_adds_a_text_part_to_html_only_mails(): void
    {
        $email = (new Email)->html('<p>Hallo</p><p>Dein Code: 123456</p>');

        $this->handle($email);

        $this->assertSame("Hallo\n\nDein Code: 123456", $email->getTextBody());
        $this->assertSame('utf-8', $email->getTextCharset());
    }

    #[Test]
    public function it_keeps_an_existing_text_part(): void
    {
        $email = (new Email)->html('<p>HTML</p>')->text('Eigener Text');

        $this->handle($email);

        $this->assertSame('Eigener Text', $email->getTextBody());
    }

    #[Test]
    public function it_reads_html_bodies_given_as_stream(): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, '<p>Aus dem Stream</p>');
        rewind($stream);

        $email = (new Email)->html($stream);

        $this->handle($email);

        $this->assertSame('Aus dem Stream', $email->getTextBody());
    }

    #[Test]
    public function it_leaves_mails_without_html_untouched(): void
    {
        $email = new Email;

        $this->handle($email);

        $this->assertNull($email->getTextBody());
    }
}
