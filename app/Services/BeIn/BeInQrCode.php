<?php

namespace App\Services\BeIn;

use Carbon\CarbonImmutable;

/**
 * A QR code issued by be-in, as handed out to the member apps.
 */
final readonly class BeInQrCode
{
    public function __construct(
        public string $requestId,
        public CarbonImmutable $expiresAt,
        public string $pngBase64,
    ) {}

    public function dataUri(): string
    {
        return 'data:image/png;base64,'.$this->pngBase64;
    }

    public function toArray(): array
    {
        return [
            'request_id' => $this->requestId,
            'expires_at' => $this->expiresAt->toIso8601String(),
            'png_base64' => $this->pngBase64,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            $data['request_id'],
            CarbonImmutable::parse($data['expires_at']),
            $data['png_base64'],
        );
    }
}
