<?php

namespace Tests\Feature\Mail;

use App\Mail\LoginCodeMail;
use App\Models\Gym;
use App\Models\LoginCode;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class PlainTextAlternativeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Sends the login code mail through the array transport and returns the
     * Symfony message as it would be handed to the mail provider.
     */
    private function sendLoginCodeMail(): array
    {
        $gym = Gym::factory()->create(['name' => 'Testgym']);
        $member = Member::factory()->create(['gym_id' => $gym->id, 'first_name' => 'Max']);
        $loginCode = LoginCode::factory()->create(['member_id' => $member->id, 'code' => '482913']);

        Mail::to('max@example.com')->send(new LoginCodeMail($loginCode, $member, $gym));

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last();

        return [$sent->getOriginalMessage(), $gym];
    }

    #[Test]
    public function outgoing_html_mails_get_a_plain_text_alternative(): void
    {
        [$email] = $this->sendLoginCodeMail();

        $this->assertInstanceOf(Email::class, $email);
        $this->assertNotNull($email->getHtmlBody());

        $text = $email->getTextBody();

        $this->assertIsString($text);
        $this->assertStringContainsString('482913', $text);
        $this->assertStringContainsString('Hallo Max,', $text);
        $this->assertStringNotContainsString('<', $text);
        $this->assertStringNotContainsString('color:', $text);
    }

    #[Test]
    public function login_code_mail_addresses_the_member_informally_and_exposes_no_internal_ids(): void
    {
        [$email, $gym] = $this->sendLoginCodeMail();

        $this->assertSame('Dein Anmeldecode für '.$gym->name, $email->getSubject());
        $this->assertStringNotContainsString(' Sie ', $email->getTextBody());

        foreach ($email->getHeaders()->all() as $header) {
            $this->assertStringStartsNotWith('x-metadata-', strtolower($header->getName()));
        }
    }
}
