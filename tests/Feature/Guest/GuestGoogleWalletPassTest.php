<?php

namespace Tests\Feature\Guest;

use App\Models\Gym;
use App\Models\Member;
use App\Models\MemberAccessConfig;
use App\Services\WalletPassService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a guest sees on the Google Wallet pass.
 */
class GuestGoogleWalletPassTest extends TestCase
{
    use RefreshDatabase;

    private const LOGO_URL = 'https://studio.example/images/pwa/studio-app-icon-version-3-512.png';

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();

        // Generated per run, so no key ends up in the repository.
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->publicKey = openssl_pkey_get_details($key)['key'];

        config([
            'services.google_wallet.issuer_id' => '3388000000000000000',
            'services.google_wallet.service_account_base64' => base64_encode(json_encode([
                'client_email' => 'wallet-service@example-project-123456.iam.gserviceaccount.com',
                'private_key' => $privateKey,
            ])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $gymAttributes
     */
    private function guest(array $gymAttributes = []): Member
    {
        $gym = Gym::factory()->create([
            'name' => 'Beispiel-Fitness Musterstadt',
            'display_name' => 'Musterstadt',
            'address' => 'Unterer Musterweg 3-5',
            'postal_code' => '12345',
            'city' => 'Musterstadt',
            'primary_color' => '#e11d48',
            'background_color' => '#ffffff',
            'pwa_logo_url' => self::LOGO_URL,
            'logo_path' => null,
            ...$gymAttributes,
        ]);

        $guest = Member::factory()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Erika',
            'last_name' => 'Mustermann',
            'member_number' => 'G-1001',
        ]);
        MemberAccessConfig::create(['member_id' => $guest->id, 'qr_code_enabled' => true]);

        return $guest;
    }

    private function jwt(Member $guest): string
    {
        $url = app(WalletPassService::class)->generateGoogleWalletUrl($guest);

        return substr($url, strlen('https://pay.google.com/gp/v/save/'));
    }

    /**
     * @return array<string, mixed>
     */
    private function passObject(string $jwt): array
    {
        $claims = json_decode(json_encode(JWT::decode($jwt, new Key($this->publicKey, 'RS256'))), true);

        return $claims['payload']['genericObjects'][0];
    }

    #[Test]
    public function it_shows_the_studio_branding_and_the_guest(): void
    {
        $jwt = $this->jwt($this->guest());
        $object = $this->passObject($jwt);

        $this->assertLessThanOrEqual(1800, strlen($jwt));
        $this->assertSame('Beispiel-Fitness Musterstadt', $object['cardTitle']['defaultValue']['value']);
        $this->assertSame('Gäste-Zugang', $object['subheader']['defaultValue']['value']);
        $this->assertSame('Erika Mustermann', $object['header']['defaultValue']['value']);
        $this->assertSame(self::LOGO_URL, $object['logo']['sourceUri']['uri']);
        $this->assertSame('#e11d48', $object['hexBackgroundColor']);
        $this->assertSame('Unterer Musterweg 3-5, 12345 Musterstadt', $object['textModulesData'][0]['body']);
    }

    #[Test]
    public function it_prints_the_guest_number_instead_of_the_raw_code(): void
    {
        $barcode = $this->passObject($this->jwt($this->guest()))['barcode'];

        $this->assertSame('Nr. G-1001', $barcode['alternateText']);
        $this->assertSame('pass', json_decode($barcode['value'], true)['variant']);
    }

    #[Test]
    public function it_keeps_the_light_background_for_an_uploaded_logo(): void
    {
        $object = $this->passObject($this->jwt($this->guest([
            'pwa_logo_url' => null,
            'logo_path' => 'https://studio.example/logo.png',
        ])));

        $this->assertSame('https://studio.example/logo.png', $object['logo']['sourceUri']['uri']);
        $this->assertSame('#ffffff', $object['hexBackgroundColor']);
    }

    #[Test]
    public function it_leaves_out_missing_studio_details(): void
    {
        $object = $this->passObject($this->jwt($this->guest([
            'pwa_logo_url' => 'http://studio.example/logo.png',
            'address' => '',
            'postal_code' => '',
            'city' => '',
        ])));

        $this->assertArrayNotHasKey('logo', $object);
        $this->assertArrayNotHasKey('textModulesData', $object);
    }

    #[Test]
    public function it_drops_optional_details_when_the_link_gets_too_long(): void
    {
        $jwt = $this->jwt($this->guest([
            'address' => str_repeat('a', 200),
        ]));
        $object = $this->passObject($jwt);

        $this->assertLessThanOrEqual(1800, strlen($jwt));
        $this->assertArrayNotHasKey('textModulesData', $object);
        $this->assertArrayHasKey('logo', $object);
    }
}
