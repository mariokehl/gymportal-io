<?php

namespace App\Services\BeIn;

use App\Models\GymBeInIntegration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper around the be-in partner API (https://docs.be-in.app/).
 *
 * The API key is per gym and must never end up in logs or exceptions.
 */
class BeInClient
{
    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function listLocations(string $apiKey): array
    {
        $response = $this->send(fn () => $this->request($apiKey)->get('/locations'));

        return collect($response->json('locations', []))
            ->map(fn (array $location) => [
                'id' => (string) ($location['id'] ?? ''),
                'name' => (string) ($location['name'] ?? ''),
            ])
            ->filter(fn (array $location) => $location['id'] !== '')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: string, name: string, location_id: ?string}>
     */
    public function listPods(string $apiKey): array
    {
        $response = $this->send(fn () => $this->request($apiKey)->get('/pods'));

        // The reference wraps the list in "pods", the quick-start returns a bare array.
        $pods = $response->json('pods') ?? $response->json() ?? [];

        return collect(is_array($pods) ? $pods : [])
            ->filter(fn ($pod) => is_array($pod) && ! empty($pod['id']))
            ->map(fn (array $pod) => [
                'id' => (string) $pod['id'],
                'name' => (string) ($pod['name'] ?? ''),
                'location_id' => isset($pod['location']['id']) ? (string) $pod['location']['id'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Request a short-lived QR code for a location (or pod).
     */
    public function generateQrCode(
        string $apiKey,
        ?string $locationId,
        ?string $podId,
        ?float $validityMinutes,
        array $metadata = [],
    ): BeInQrCode {
        $payload = array_filter([
            'location_id' => $locationId,
            'pod_id' => $podId,
            'validity_minutes' => $validityMinutes,
            'metadata' => $metadata ?: null,
        ], fn ($value) => $value !== null && $value !== '');

        // Without validity_minutes be-in applies its own default.
        $validityMinutes ??= GymBeInIntegration::BE_IN_DEFAULT_VALIDITY_MINUTES;

        $response = $this->send(fn () => $this->request($apiKey)->post('/qr-code', $payload));

        $requestId = $response->json('request_id') ?? $response->header('X-Request-Id');
        $image = $response->json('image_png');

        if (! is_string($requestId) || $requestId === '' || ! is_string($image) || $image === '') {
            throw new BeInException('be-in returned an incomplete QR code response.', $response->status());
        }

        // Accept both plain base64 and a data URI.
        $image = preg_replace('#^data:image/png;base64,#', '', $image);

        if (base64_decode($image, true) === false) {
            throw new BeInException('be-in returned an image that is not base64 encoded.', $response->status());
        }

        $expiresAt = $response->json('expires_at');

        return new BeInQrCode(
            $requestId,
            $expiresAt ? CarbonImmutable::parse($expiresAt) : CarbonImmutable::now()->addSeconds((int) ceil($validityMinutes * 60)),
            $image,
        );
    }

    /**
     * Register a webhook endpoint for entry.recorded. The secret is only returned here.
     *
     * @return array{id: string, secret: string}
     */
    public function createWebhookEndpoint(string $apiKey, string $url): array
    {
        $response = $this->send(fn () => $this->request($apiKey)->post('/webhooks/endpoints', [
            'url' => $url,
            'events' => ['entry.recorded'],
        ]));

        $id = $response->json('id');
        $secret = $response->json('secret');

        if (! is_string($id) || ! is_string($secret) || $secret === '') {
            throw new BeInException('be-in returned an incomplete webhook endpoint response.', $response->status());
        }

        return ['id' => $id, 'secret' => $secret];
    }

    private function request(string $apiKey): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.be_in.base_url'), '/'))
            ->withToken($apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.be_in.timeout', 5));
    }

    /**
     * @param  callable(): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new BeInException('be-in is not reachable.');
        }

        if ($response->failed()) {
            throw new BeInException(
                (string) ($response->json('error') ?: 'be-in request failed.'),
                $response->status(),
                is_string($response->json('code')) ? $response->json('code') : null,
            );
        }

        return $response;
    }
}
