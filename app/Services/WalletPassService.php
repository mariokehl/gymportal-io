<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Member;
use Firebase\JWT\JWT;
use PKPass\PKPass;
use PKPass\PKPassException;

class WalletPassService
{
    /**
     * Browsers may truncate longer save links, according to Google. A typical
     * pass takes about 1700 characters, so there is little room for more fields.
     */
    private const GOOGLE_JWT_MAX_LENGTH = 1800;

    public function __construct(
        private WalletPassImageService $images
    ) {}

    public function generateApplePass(Member $member): string
    {
        $gym = $member->gym;

        $certBase64 = config('services.apple_wallet.certificate_base64');
        $certPassword = config('services.apple_wallet.certificate_password');
        $passTypeId = config('services.apple_wallet.pass_type_identifier');
        $teamId = config('services.apple_wallet.team_identifier');

        if (! $certBase64) {
            throw new \RuntimeException('Apple Wallet certificate not configured');
        }

        // Issued only once the pass can be built: a new pass replaces the old one.
        $qrCode = app(GuestQrCodeService::class)->issuePassCode($member);

        $pass = new PKPass;
        $pass->setCertificateString(base64_decode($certBase64));
        $pass->setCertificatePassword($certPassword);

        $background = $this->backgroundColor($gym);
        $textColor = $this->hexToRgb($this->readableTextColor($background));
        $address = $this->address($gym);
        $barcode = [
            'format' => 'PKBarcodeFormatQR',
            'message' => $qrCode,
            'messageEncoding' => 'iso-8859-1',
            'altText' => $this->barcodeCaption($member),
        ];

        $passData = [
            'formatVersion' => 1,
            'passTypeIdentifier' => $passTypeId,
            'serialNumber' => 'guest-'.$member->id.'-'.time(),
            'teamIdentifier' => $teamId,
            'organizationName' => $gym->name,
            'description' => 'Gäste-Zugang '.$gym->name,
            // The full name: the display name is often just the location.
            'logoText' => $gym->name,
            'foregroundColor' => $textColor,
            'labelColor' => $textColor,
            'backgroundColor' => $this->hexToRgb($background),
            'generic' => [
                'primaryFields' => [
                    [
                        'key' => 'name',
                        'label' => 'Gäste-Zugang',
                        'value' => $this->guestName($member),
                    ],
                ],
                'secondaryFields' => $address === '' ? [] : [
                    [
                        'key' => 'address',
                        'label' => 'Adresse',
                        'value' => $address,
                    ],
                ],
                'backFields' => [
                    [
                        'key' => 'studio',
                        'label' => 'Studio',
                        'value' => $gym->name,
                    ],
                    [
                        'key' => 'back_address',
                        'label' => 'Adresse',
                        'value' => $address ?: '-',
                    ],
                    [
                        'key' => 'phone',
                        'label' => 'Telefon',
                        'value' => $gym->phone ?? '-',
                    ],
                    [
                        'key' => 'website',
                        'label' => 'Website',
                        'value' => $gym->website ?? '-',
                    ],
                ],
            ],
            'barcode' => $barcode,
            'barcodes' => [$barcode],
        ];

        $pass->setData(json_encode($passData));

        foreach ($this->images->appleImages($gym) as $name => $content) {
            $pass->addFileContent($content, $name);
        }

        try {
            $pkpass = $pass->create();
        } catch (PKPassException $e) {
            throw new \RuntimeException('Failed to generate Apple Wallet pass: '.$e->getMessage());
        }

        return $pkpass;
    }

    public function generateGoogleWalletUrl(Member $member): string
    {
        $issuerId = config('services.google_wallet.issuer_id');
        $serviceAccountBase64 = config('services.google_wallet.service_account_base64');

        if (! $issuerId || ! $serviceAccountBase64) {
            throw new \RuntimeException('Google Wallet not configured');
        }

        // Issued only once the pass can be built: a new pass replaces the old one.
        $qrCode = app(GuestQrCodeService::class)->issuePassCode($member);

        $serviceAccount = json_decode(base64_decode($serviceAccountBase64), true);

        // A fresh object per pass: saving an existing object id would keep its old code.
        $objectId = $issuerId.'.guest-'.$member->id.'-'.time();

        $object = [
            'id' => $objectId,
            'classId' => $issuerId.'.gymportal-guest-pass',
            'genericType' => 'GENERIC_TYPE_UNSPECIFIED',
            ...$this->googlePassContent($member),
            'barcode' => [
                'type' => 'QR_CODE',
                'value' => $qrCode,
                // Without it Google prints the raw code, token included.
                'alternateText' => $this->barcodeCaption($member),
            ],
        ];

        $jwt = $this->encodeGooglePass($object, $serviceAccount);

        // The details are a convenience, a truncated link would not save at all.
        foreach (['textModulesData', 'logo'] as $optional) {
            if (strlen($jwt) <= self::GOOGLE_JWT_MAX_LENGTH) {
                break;
            }

            unset($object[$optional]);
            $jwt = $this->encodeGooglePass($object, $serviceAccount);
        }

        return 'https://pay.google.com/gp/v/save/'.$jwt;
    }

    /**
     * Everything the guest sees on the Google pass, except for the QR code.
     *
     * @return array<string, mixed>
     */
    private function googlePassContent(Member $member): array
    {
        $gym = $member->gym;

        $content = [
            'hexBackgroundColor' => $this->backgroundColor($gym),
            // The full name: the display name is often just the location.
            'cardTitle' => $this->googleText($gym->name),
            'subheader' => $this->googleText('Gäste-Zugang'),
            'header' => $this->googleText($this->guestName($member)),
        ];

        // Google only shows images served over HTTPS. The app icon comes first
        // because it is square, and the logo is cropped to a circle.
        $logoUrl = $gym->getPwaLogoUrl();
        if ($logoUrl && str_starts_with($logoUrl, 'https://')) {
            $content['logo'] = ['sourceUri' => ['uri' => $logoUrl]];
        }

        $address = $this->address($gym);
        if ($address !== '') {
            $content['textModulesData'] = [
                ['id' => 'address', 'header' => 'Adresse', 'body' => $address],
            ];
        }

        return $content;
    }

    /**
     * The brand color, unless the pass shows the uploaded logo: that one is
     * often transparent and made for a light background.
     */
    private function backgroundColor(Gym $gym): string
    {
        $usesUploadedLogo = ! $gym->pwa_logo_url && $gym->logo_path;

        return ($usesUploadedLogo ? null : $gym->primary_color) ?: ($gym->background_color ?: '#ffffff');
    }

    /**
     * @return array{defaultValue: array{language: string, value: string}}
     */
    private function googleText(string $value): array
    {
        return ['defaultValue' => ['language' => 'de', 'value' => $value]];
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  array<string, mixed>  $serviceAccount
     */
    private function encodeGooglePass(array $object, array $serviceAccount): string
    {
        return JWT::encode([
            'iss' => $serviceAccount['client_email'],
            'aud' => 'google',
            'origins' => [rtrim(config('gymportal.guests_url'), '/')],
            'typ' => 'savetowallet',
            'payload' => ['genericObjects' => [$object]],
        ], $serviceAccount['private_key'], 'RS256');
    }

    private function guestName(Member $member): string
    {
        return trim($member->first_name.' '.$member->last_name);
    }

    private function address(Gym $gym): string
    {
        return implode(', ', array_filter([
            $gym->address,
            trim($gym->postal_code.' '.$gym->city),
        ]));
    }

    private function barcodeCaption(Member $member): string
    {
        return $member->member_number ? 'Nr. '.$member->member_number : 'Gäste-Zugang';
    }

    /**
     * White, unless its WCAG contrast is too low for large text. Google picks
     * the text color itself, Apple leaves it to the pass.
     */
    private function readableTextColor(string $background): string
    {
        $channels = array_map(function (?int $value): float {
            $value = (int) $value / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, sscanf($background, '#%02x%02x%02x'));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return 1.05 / ($luminance + 0.05) >= 3 ? '#ffffff' : '#1f2937';
    }

    /**
     * Convert hex color to Apple pass RGB format.
     */
    private function hexToRgb(string $hex): string
    {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        return "rgb($r, $g, $b)";
    }
}
