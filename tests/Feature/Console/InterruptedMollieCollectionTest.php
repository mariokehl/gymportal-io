<?php

namespace Tests\Feature\Console;

use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Services\MollieService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetPaginatedCustomerPaymentsRequest;
use Mollie\Api\MollieApiClient;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A payment run killed after Mollie accepted a payment, but before the result
 * was stored, must not collect that payment a second time on the next run.
 */
class InterruptedMollieCollectionTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private Member $member;

    private Membership $membership;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-03 02:00:00');

        $this->gym = Gym::factory()->create([
            'mollie_config' => [
                'api_key' => 'test_'.str_repeat('a', 30),
                'enabled_methods' => ['directdebit'],
                'redirect_url' => 'https://example.com/return',
                'webhook_url' => 'https://example.com/webhook',
            ],
        ]);
        $this->member = Member::factory()->create(['gym_id' => $this->gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_free_trial_plan' => false]);
        // Starts in the future, so the run only collects and creates nothing
        $this->membership = Membership::factory()->create([
            'member_id' => $this->member->id,
            'membership_plan_id' => $plan->id,
            'start_date' => '2026-12-01',
            'end_date' => null,
            'status' => 'active',
        ]);

        PaymentMethod::create([
            'member_id' => $this->member->id,
            'mollie_customer_id' => 'cst_test',
            'mollie_mandate_id' => 'mdt_test',
            'type' => 'mollie_directdebit',
            'status' => 'active',
            'is_default' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function duePayment(array $metadata = []): Payment
    {
        return Payment::create([
            'gym_id' => $this->gym->id,
            'member_id' => $this->member->id,
            'membership_id' => $this->membership->id,
            'amount' => 49.99,
            'currency' => 'EUR',
            'status' => 'pending',
            'due_date' => '2026-11-01',
            'payment_method' => 'mollie_directdebit',
            'description' => 'Mitgliedsbeitrag November',
            'metadata' => $metadata,
        ]);
    }

    private function interruptedPayment(): Payment
    {
        return $this->duePayment([
            'payment_type' => 'recurring',
            Payment::MOLLIE_COLLECTION_STARTED_KEY => '2026-11-02T02:05:00+01:00',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mollieData(string $id, int $paymentId, array $attributes = []): array
    {
        return array_merge([
            'resource' => 'payment',
            'id' => $id,
            'mode' => 'test',
            'status' => 'pending',
            'createdAt' => '2026-11-02T01:05:01+00:00',
            'amount' => ['value' => '49.99', 'currency' => 'EUR'],
            'description' => 'Mitgliedsbeitrag November',
            'metadata' => ['payment_id' => $paymentId],
            '_links' => (object) [],
        ], $attributes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $existing
     */
    private function fakeMollie(array $existing, int $paymentId): MockMollieClient
    {
        $client = MollieApiClient::fake([
            GetPaginatedCustomerPaymentsRequest::class => MockResponse::ok(json_encode([
                'count' => count($existing),
                '_embedded' => ['payments' => $existing],
                '_links' => (object) [],
            ])),
            CreatePaymentRequest::class => MockResponse::created(json_encode($this->mollieData('tr_new', $paymentId))),
        ]);

        $service = new MollieService;
        (new ReflectionProperty($service, 'client'))->setValue($service, $client);
        $this->app->instance(MollieService::class, $service);

        return $client;
    }

    private function runPaymentRun(): void
    {
        $this->artisan('memberships:process-payments', ['--days' => 0])->assertSuccessful();
    }

    #[Test]
    public function it_links_the_existing_mollie_payment_instead_of_collecting_again(): void
    {
        $payment = $this->interruptedPayment();
        $client = $this->fakeMollie([
            $this->mollieData('tr_other', $payment->id + 1000),
            $this->mollieData('tr_existing', $payment->id),
        ], $payment->id);

        $this->runPaymentRun();

        $payment->refresh();
        $client->assertSentCount(1);
        $client->assertSent(GetPaginatedCustomerPaymentsRequest::class);
        $this->assertSame('tr_existing', $payment->mollie_payment_id);
        $this->assertSame('recurring', $payment->metadata['payment_type']);
        $this->assertArrayNotHasKey(Payment::MOLLIE_COLLECTION_STARTED_KEY, $payment->metadata);
    }

    #[Test]
    public function it_takes_over_the_final_status_of_the_existing_payment(): void
    {
        $payment = $this->interruptedPayment();
        $this->fakeMollie([
            $this->mollieData('tr_existing', $payment->id, ['status' => 'paid', 'paidAt' => '2026-11-02T10:00:00+00:00']),
        ], $payment->id);

        $this->runPaymentRun();

        $this->assertSame('paid', $payment->fresh()->status);
    }

    #[Test]
    public function it_collects_when_the_interrupted_run_never_reached_mollie(): void
    {
        $payment = $this->interruptedPayment();
        $client = $this->fakeMollie([$this->mollieData('tr_other', $payment->id + 1000)], $payment->id);

        $this->runPaymentRun();

        $client->assertSent(CreatePaymentRequest::class);
        $this->assertSame('tr_new', $payment->fresh()->mollie_payment_id);
    }

    #[Test]
    public function it_leaves_a_payment_with_a_different_amount_for_manual_review(): void
    {
        $payment = $this->interruptedPayment();
        $client = $this->fakeMollie([
            $this->mollieData('tr_existing', $payment->id, ['amount' => ['value' => '39.99', 'currency' => 'EUR']]),
        ], $payment->id);

        $this->runPaymentRun();

        $payment->refresh();
        $client->assertSentCount(1);
        $this->assertNull($payment->mollie_payment_id);
        $this->assertTrue($payment->hasInterruptedMollieCollection());
    }

    #[Test]
    public function a_regular_collection_does_not_search_mollie_and_leaves_no_mark(): void
    {
        $payment = $this->duePayment();
        $client = $this->fakeMollie([], $payment->id);

        $this->runPaymentRun();

        $payment->refresh();
        $client->assertSentCount(1);
        $client->assertSent(CreatePaymentRequest::class);
        $this->assertSame('tr_new', $payment->mollie_payment_id);
        $this->assertArrayNotHasKey(Payment::MOLLIE_COLLECTION_STARTED_KEY, $payment->metadata ?? []);
    }

    #[Test]
    public function the_mark_survives_a_rollback_of_the_collection(): void
    {
        $payment = $this->duePayment();
        $this->mock(MollieService::class)
            ->shouldReceive('createPaymentWithoutStoring')
            ->once()
            ->andThrow(new \Exception('Connection timed out'));

        $this->runPaymentRun();

        $this->assertTrue($payment->fresh()->hasInterruptedMollieCollection());
    }
}
