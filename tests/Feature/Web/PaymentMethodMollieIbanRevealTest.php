<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\Member;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;
use App\Services\MollieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Revealing the full IBAN Mollie holds for a linked direct debit, so an
 * operator can check or correct it in the edit dialog.
 */
class PaymentMethodMollieIbanRevealTest extends TestCase
{
    use RefreshDatabase;

    private int $ownerRoleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerRoleId = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner'])->id;
    }

    /**
     * @return array{0: User, 1: Member}
     */
    private function gymWithMember(): array
    {
        $owner = User::factory()->create(['role_id' => $this->ownerRoleId]);
        $gym = Gym::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $gym->id]);

        $member = Member::factory()->create(['gym_id' => $gym->id]);

        return [$owner->fresh(), $member];
    }

    private function paymentMethod(Member $member, array $overrides = []): PaymentMethod
    {
        return PaymentMethod::create(array_merge([
            'member_id' => $member->id,
            'type' => 'mollie_directdebit',
            'status' => 'active',
            'requires_mandate' => true,
            'sepa_mandate_status' => 'active',
            'iban' => null,
            'mollie_customer_id' => 'cst_test',
            'mollie_mandate_id' => 'mdt_test',
        ], $overrides));
    }

    private function fetch(User $user, Member $member, PaymentMethod $paymentMethod)
    {
        return $this->actingAs($user)
            ->getJson(route('members.payment-methods.mollie-iban.reveal', [
                'member' => $member,
                'paymentMethod' => $paymentMethod,
            ]));
    }

    #[Test]
    public function it_returns_the_full_iban_mollie_holds_without_caching_it(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldReceive('getMandateIban')
                ->once()
                ->withArgs(fn ($gym, $customerId, $mandateId) => $customerId === 'cst_test' && $mandateId === 'mdt_test')
                ->andReturn('DE02120300000000202051');
        });

        $response = $this->fetch($owner, $member, $paymentMethod)
            ->assertOk()
            ->assertExactJson(['iban' => 'DE02120300000000202051']);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function it_logs_the_reveal_without_the_iban(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldReceive('getMandateIban')->once()->andReturn('DE02120300000000202051');
        });

        Log::spy();

        $this->fetch($owner, $member, $paymentMethod)->assertOk();

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(fn ($message, $context) => $message === 'Mollie IBAN revealed'
                && $context['user_id'] === $owner->id
                && $context['payment_method_id'] === $paymentMethod->id
                && ! str_contains(json_encode($context), 'DE02120300000000202051'));
    }

    #[Test]
    public function it_reports_a_failing_mollie_request_as_bad_gateway(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldReceive('getMandateIban')
                ->once()
                ->andThrow(new \RuntimeException('Mollie is unreachable'));
        });

        $this->fetch($owner, $member, $paymentMethod)
            ->assertStatus(502)
            ->assertJsonMissingPath('iban')
            ->assertJsonStructure(['message']);
    }

    #[Test]
    public function it_reports_a_mandate_without_account_number(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldReceive('getMandateIban')->once()->andReturnNull();
        });

        $this->fetch($owner, $member, $paymentMethod)->assertNotFound();
    }

    #[Test]
    public function it_refuses_a_payment_method_without_mollie_link(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member, ['mollie_mandate_id' => null]);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldNotReceive('getMandateIban');
        });

        $this->fetch($owner, $member, $paymentMethod)->assertStatus(422);
    }

    #[Test]
    public function it_refuses_a_payment_method_that_is_not_billed_through_mollie(): void
    {
        [$owner, $member] = $this->gymWithMember();
        $paymentMethod = $this->paymentMethod($member, ['type' => 'sepa_direct_debit']);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldNotReceive('getMandateIban');
        });

        $this->fetch($owner, $member, $paymentMethod)->assertStatus(422);
    }

    #[Test]
    public function it_blocks_a_payment_method_from_another_gym(): void
    {
        [$owner] = $this->gymWithMember();
        [, $foreignMember] = $this->gymWithMember();
        $foreignPaymentMethod = $this->paymentMethod($foreignMember);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldNotReceive('getMandateIban');
        });

        $this->fetch($owner, $foreignMember, $foreignPaymentMethod)->assertForbidden();
    }

    #[Test]
    public function it_blocks_a_payment_method_of_another_member(): void
    {
        [$owner, $member] = $this->gymWithMember();
        [, $foreignMember] = $this->gymWithMember();
        $foreignPaymentMethod = $this->paymentMethod($foreignMember);

        $this->mock(MollieService::class, function ($mock) {
            $mock->shouldNotReceive('getMandateIban');
        });

        $this->fetch($owner, $member, $foreignPaymentMethod)->assertNotFound();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
