<?php

namespace Tests\Feature\Widget;

use App\Models\Member;
use App\Models\MembershipPlan;
use App\Services\MemberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Widget\Concerns\InteractsWithWidgetApi;
use Tests\TestCase;

class WidgetCheckoutContractStartTest extends TestCase
{
    use InteractsWithWidgetApi;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> */
    public static function signUpDays(): array
    {
        return [
            'middle of the month' => ['2026-12-18 10:15:00', '31.12.2026', '01.01.2027'],
            '29 January, next month is shorter' => ['2027-01-29 18:00:00', '31.01.2027', '01.02.2027'],
            '31 January, next month is shorter' => ['2027-01-31 18:00:00', '31.01.2027', '01.02.2027'],
            '31 March, next month has 30 days' => ['2027-03-31 18:00:00', '31.03.2027', '01.04.2027'],
        ];
    }

    #[Test]
    #[DataProvider('signUpDays')]
    public function the_checkout_shows_the_start_the_membership_gets(string $now, string $freeUntil, string $start): void
    {
        Carbon::setTestNow($now);
        $gym = $this->widgetGym(['contracts_start_first_of_month' => true]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'start_date_mode' => 'next_possible',
            'fixed_start_date' => null,
        ]);

        $headers = $this->publicHeaders($gym, null);
        $this->withHeaders($headers)->postJson('/api/widget/save-form-data', [
            'form_data' => [],
            'selected_plan' => $plan->id,
        ])->assertOk();
        $html = (string) $this->withHeaders($headers)->getJson('/api/widget/markup/checkout')->assertOk()->json('html');

        $this->assertMatchesRegularExpression('~Vertragsbeginn:</span>\s*<span class="value">'.preg_quote($start, '~').'<~', $html);
        $this->assertStringContainsString("bis {$freeUntil} trainierst du kostenlos", $html);

        $member = Member::factory()->create(['gym_id' => $gym->id]);
        $membership = app(MemberService::class)->createMembershipWithFreePeriod($member, $plan, now(), 'pending', false)['membership'];
        $this->assertSame($start, $membership->start_date->format('d.m.Y'));
    }
}
