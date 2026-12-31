<?php

namespace Tests\Feature\Guest;

use App\Models\Gym;
use App\Models\Member;
use App\Models\MemberAccessConfig;
use App\Services\WalletPassService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * What a guest sees on the Apple Wallet pass. Mirrors the Google pass.
 */
class GuestAppleWalletPassTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::preventStrayRequests();

        // Self-signed and generated per run, so no key ends up in the repository.
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test'], $key), null, $key, 1);
        openssl_pkcs12_export($certificate, $pkcs12, $key, 'test');

        config([
            'services.apple_wallet.certificate_base64' => base64_encode($pkcs12),
            'services.apple_wallet.certificate_password' => 'test',
            'services.apple_wallet.pass_type_identifier' => 'pass.example.guest',
            'services.apple_wallet.team_identifier' => 'TEAM123456',
        ]);
    }

    /**
     * @param  array<string, mixed>  $gymAttributes
     * @return array{data: array<string, mixed>, files: array<string, string>}
     */
    private function pass(array $gymAttributes = []): array
    {
        $gym = Gym::factory()->create([
            'name' => 'Beispiel-Fitness Musterstadt',
            'display_name' => 'Musterstadt',
            'address' => 'Unterer Musterweg 3-5',
            'postal_code' => '12345',
            'city' => 'Musterstadt',
            'primary_color' => '#e11d48',
            'background_color' => '#ffffff',
            'pwa_logo_url' => 'https://studio.example/icon.png',
            'logo_path' => UploadedFile::fake()->image('logo.png', 508, 301)->store('logos', 'public'),
            ...$gymAttributes,
        ]);
        $guest = Member::factory()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Erika',
            'last_name' => 'Mustermann',
            'member_number' => 'G-1001',
        ]);
        MemberAccessConfig::create(['member_id' => $guest->id, 'qr_code_enabled' => true]);

        $path = tempnam(sys_get_temp_dir(), 'pkpass');
        file_put_contents($path, app(WalletPassService::class)->generateApplePass($guest));

        $zip = new ZipArchive;
        $zip->open($path);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return ['data' => json_decode($files['pass.json'], true), 'files' => $files];
    }

    #[Test]
    public function it_shows_the_same_content_as_the_google_pass(): void
    {
        $data = $this->pass()['data'];

        $this->assertSame('Beispiel-Fitness Musterstadt', $data['logoText']);
        $this->assertSame('Gäste-Zugang', $data['generic']['primaryFields'][0]['label']);
        $this->assertSame('Erika Mustermann', $data['generic']['primaryFields'][0]['value']);
        $this->assertSame('Unterer Musterweg 3-5, 12345 Musterstadt', $data['generic']['secondaryFields'][0]['value']);
        $this->assertSame('Nr. G-1001', $data['barcodes'][0]['altText']);
        $this->assertSame('rgb(225, 29, 72)', $data['backgroundColor']);
        $this->assertSame('rgb(255, 255, 255)', $data['foregroundColor']);
        $this->assertSame('rgb(255, 255, 255)', $data['labelColor']);
    }

    #[Test]
    public function it_uses_dark_text_on_a_light_brand_color(): void
    {
        $data = $this->pass(['primary_color' => '#facc15'])['data'];

        $this->assertSame('rgb(31, 41, 55)', $data['foregroundColor']);
    }

    #[Test]
    public function it_brings_images_for_every_display_density(): void
    {
        $this->assertImageSizes($this->pass()['files']);
    }

    #[Test]
    public function it_can_be_created_without_a_logo(): void
    {
        $this->assertImageSizes($this->pass(['logo_path' => null, 'pwa_logo_url' => null])['files']);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function assertImageSizes(array $files): void
    {
        $sizes = [
            'logo.png' => 50, 'logo@2x.png' => 100, 'logo@3x.png' => 150,
            'icon.png' => 29, 'icon@2x.png' => 58, 'icon@3x.png' => 87,
        ];

        foreach ($sizes as $name => $size) {
            $this->assertArrayHasKey($name, $files);
            $this->assertSame([$size, $size], array_slice(getimagesizefromstring($files[$name]), 0, 2), $name);
        }
    }
}
