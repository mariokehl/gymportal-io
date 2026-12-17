<?php

namespace Tests\Feature\Api\V1;

use App\Enums\PaymentStatus;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Payment;
use App\Services\MollieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\ChargebackCollection;
use Mollie\Api\Resources\Payment as MolliePayment;
use Mollie\Api\Resources\RefundCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * payments.status only accepts the local statuses. The webhook must map
 * Mollie's status instead of writing it as is: "open" or "authorized" break
 * the update on MySQL and Mollie keeps retrying the call.
 */
class MollieWebhookStatusMappingTest extends TestCase
{
    use RefreshDatabase;

    private const MOLLIE_PAYMENT_ID = 'tr_webhook_status';

    /**
     * @return array<string, array{string, string}>
     */
    public static function mollieStatuses(): array
    {
        return [
            'open' => ['open', 'pending'],
            'pending' => ['pending', 'pending'],
            'authorized' => ['authorized', 'unknown'],
            'paid' => ['paid', 'paid'],
            'canceled' => ['canceled', 'canceled'],
            'expired' => ['expired', 'expired'],
            'failed' => ['failed', 'failed'],
        ];
    }

    #[Test]
    #[DataProvider('mollieStatuses')]
    public function it_stores_the_mapped_status_and_keeps_the_raw_mollie_status(string $mollieStatus, string $expected): void
    {
        $gym = Gym::factory()->create();
        $member = Member::factory()->inactive()->create(['gym_id' => $gym->id]);

        $payment = Payment::create([
            'gym_id' => $gym->id,
            'member_id' => $member->id,
            'mollie_payment_id' => self::MOLLIE_PAYMENT_ID,
            'amount' => 49.90,
            'description' => 'Monatsbeitrag',
            'status' => 'pending',
            'payment_method' => 'mollie_directdebit',
            'due_date' => now()->toDateString(),
        ]);

        $client = new MollieApiClient;
        $molliePayment = new MolliePayment($client);
        $molliePayment->id = self::MOLLIE_PAYMENT_ID;
        $molliePayment->status = $mollieStatus;
        $molliePayment->paidAt = $mollieStatus === 'paid' ? now()->toIso8601String() : null;

        $this->partialMock(MollieService::class, function ($mock) use ($client, $molliePayment) {
            $mock->shouldReceive('getPayment')->andReturn($molliePayment);
            $mock->shouldReceive('getRefunds')->andReturn(new RefundCollection($client));
            $mock->shouldReceive('getChargebacks')->andReturn(new ChargebackCollection($client));
            $mock->shouldReceive('activateMolliePaymentMethod')->andReturnNull();
        });

        $this->post(route('v1.public.mollie.webhook'), ['id' => self::MOLLIE_PAYMENT_ID])
            ->assertOk();

        $payment->refresh();

        $this->assertSame($expected, $payment->status);
        $this->assertNotNull(PaymentStatus::tryFrom($payment->status), "'{$payment->status}' is not a local payment status.");
        $this->assertSame($mollieStatus, $payment->mollie_status);
    }
}
