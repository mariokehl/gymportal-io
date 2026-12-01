<?php

namespace Tests\Unit\Services\BeIn;

use App\Services\BeIn\BeInClient;
use App\Services\BeIn\BeInException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BeInClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.be_in.base_url' => 'https://bein.test/v1']);
    }

    #[Test]
    public function it_requests_a_qr_code_with_bearer_key_and_metadata(): void
    {
        Http::fake([
            'bein.test/v1/qr-code' => Http::response([
                'request_id' => 'bein_abc',
                'expires_at' => '2026-11-30T12:05:00Z',
                'image_png' => base64_encode('png-bytes'),
            ]),
        ]);

        $code = (new BeInClient)->generateQrCode('key-123', 'loc-1', null, 2, ['member_id' => '7']);

        $this->assertSame('bein_abc', $code->requestId);
        $this->assertSame(base64_encode('png-bytes'), $code->pngBase64);
        $this->assertSame('2026-11-30T12:05:00+00:00', $code->expiresAt->toIso8601String());

        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer key-123')
            && $request->hasHeader('Accept', 'application/json')
            && $request['location_id'] === 'loc-1'
            && ! isset($request['pod_id'])
            && $request['validity_minutes'] == 2
            && $request['metadata'] === ['member_id' => '7']);
    }

    #[Test]
    public function it_leaves_the_validity_to_be_in_when_none_is_set(): void
    {
        Http::fake([
            'bein.test/v1/qr-code' => Http::response([
                'request_id' => 'bein_abc',
                'image_png' => base64_encode('png'),
            ]),
        ]);

        $this->travelTo(now()->startOfMinute());

        $code = (new BeInClient)->generateQrCode('key', 'loc-1', null, null);

        Http::assertSent(fn (ClientRequest $request) => ! isset($request['validity_minutes']));
        $this->assertTrue($code->expiresAt->equalTo(now()->addMinutes(5)));
    }

    #[Test]
    public function it_sends_fractional_minutes(): void
    {
        Http::fake([
            'bein.test/v1/qr-code' => Http::response(['request_id' => 'r', 'image_png' => base64_encode('png')]),
        ]);

        (new BeInClient)->generateQrCode('key', 'loc-1', null, 0.5);

        Http::assertSent(fn (ClientRequest $request) => $request['validity_minutes'] == 0.5);
    }

    #[Test]
    public function it_maps_api_errors_without_leaking_the_key(): void
    {
        Http::fake([
            'bein.test/v1/locations' => Http::response(['error' => 'unauthorized', 'code' => 'auth_invalid', 'details' => []], 401),
        ]);

        try {
            (new BeInClient)->listLocations('secret-key');
            $this->fail('Expected BeInException');
        } catch (BeInException $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('auth_invalid', $e->errorCode);
            $this->assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    #[Test]
    public function it_rejects_an_incomplete_qr_response(): void
    {
        Http::fake(['bein.test/v1/qr-code' => Http::response(['request_id' => 'x'])]);

        $this->expectException(BeInException::class);

        (new BeInClient)->generateQrCode('key', 'loc', null, 2);
    }

    #[Test]
    public function it_accepts_both_pod_list_shapes(): void
    {
        Http::fake([
            'bein.test/v1/pods' => Http::sequence()
                ->push(['pods' => [['id' => 'p1', 'name' => 'Tür', 'location' => ['id' => 'l1']]]])
                ->push([['id' => 'p2', 'name' => 'Hintertür']]),
        ]);

        $client = new BeInClient;

        $this->assertSame([['id' => 'p1', 'name' => 'Tür', 'location_id' => 'l1']], $client->listPods('k'));
        $this->assertSame([['id' => 'p2', 'name' => 'Hintertür', 'location_id' => null]], $client->listPods('k'));
    }
}
