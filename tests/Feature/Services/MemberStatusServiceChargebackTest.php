<?php

namespace Tests\Feature\Services;

use App\Models\Gym;
use App\Models\Member;
use App\Models\User;
use App\Notifications\ChargebackReceivedNotification;
use App\Notifications\PaymentFailedNotification;
use App\Services\MemberStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberStatusServiceChargebackTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private array $chargebackData = [
        'mollie_payment_id' => 'tr_test',
        'amount' => '50.00',
        'payment_method' => 'mollie_directdebit',
        'reason' => 'chargeback',
        'chargeback_reason' => 'MD06: Return of funds requested by end customer',
        'fee' => 10.0,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        Http::fake();

        $this->gym = Gym::factory()->create();
        $this->owner = $this->gym->owner;
    }

    #[Test]
    #[DataProvider('inactiveStatuses')]
    public function it_notifies_staff_when_the_member_is_not_active(string $status): void
    {
        $member = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => $status]);

        app(MemberStatusService::class)->handleChargeback($this->gym, $member, $this->chargebackData);

        Notification::assertSentTo(
            $this->owner,
            ChargebackReceivedNotification::class,
            function (ChargebackReceivedNotification $notification) use ($member) {
                $data = $notification->toArray($this->owner);

                return $data['type'] === 'chargeback_received'
                    && $data['gym_id'] === $this->gym->id
                    && $data['member']['id'] === $member->id
                    && str_contains($data['message'], '50,00 EUR')
                    && str_contains($data['message'], 'MD06');
            }
        );
        Notification::assertNotSentTo($this->owner, PaymentFailedNotification::class);
        $this->assertSame($status, $member->fresh()->status);
    }

    public static function inactiveStatuses(): array
    {
        return [
            'overdue' => ['overdue'],
            'paused' => ['paused'],
            'inactive' => ['inactive'],
            'pending' => ['pending'],
        ];
    }

    #[Test]
    public function it_notifies_staff_when_no_member_is_linked(): void
    {
        app(MemberStatusService::class)->handleChargeback($this->gym, null, $this->chargebackData);

        Notification::assertSentTo(
            $this->owner,
            ChargebackReceivedNotification::class,
            function (ChargebackReceivedNotification $notification) {
                $data = $notification->toArray($this->owner);

                return $data['member'] === null
                    && str_contains($data['message'], 'ohne zugeordnetes Mitglied');
            }
        );
    }

    #[Test]
    public function it_keeps_the_payment_failed_flow_for_active_members(): void
    {
        $member = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'active']);

        app(MemberStatusService::class)->handleChargeback($this->gym, $member, $this->chargebackData);

        $this->assertSame('overdue', $member->fresh()->status);
        Notification::assertSentTo($this->owner, PaymentFailedNotification::class);
        Notification::assertNotSentTo($this->owner, ChargebackReceivedNotification::class);
    }

    #[Test]
    public function it_does_not_notify_staff_of_another_gym(): void
    {
        $otherGym = Gym::factory()->create();
        $member = Member::factory()->create(['gym_id' => $this->gym->id, 'status' => 'overdue']);

        app(MemberStatusService::class)->handleChargeback($this->gym, $member, $this->chargebackData);

        Notification::assertNotSentTo($otherGym->owner, ChargebackReceivedNotification::class);
    }
}
