<?php

namespace Tests\Unit\Enums;

use App\Enums\MembershipStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class HasStatusLabelsTest extends TestCase
{
    #[Test]
    public function labels_can_be_restricted_to_a_subset_in_the_given_order(): void
    {
        $this->assertSame(
            ['paid' => 'Bezahlt', 'pending' => 'Ausstehend'],
            PaymentStatus::labels([PaymentStatus::Paid, PaymentStatus::Pending]),
        );
    }

    #[Test]
    public function label_and_color_for_fall_back_for_unknown_values(): void
    {
        $this->assertSame('Widerrufen', MembershipStatus::labelFor('withdrawn'));
        $this->assertSame('purple', MembershipStatus::colorFor('withdrawn'));
        $this->assertSame('legacy', RefundStatus::labelFor('legacy'));
        $this->assertSame('gray', RefundStatus::colorFor('legacy'));
        $this->assertSame('gray', RefundStatus::colorFor(null));
    }

    #[Test]
    public function to_frontend_exports_label_and_color_for_every_case(): void
    {
        $export = PaymentStatus::toFrontend();

        $this->assertCount(count(PaymentStatus::cases()), $export);
        $this->assertSame(['label' => 'Teilweise erstattet', 'color' => 'blue'], $export['partially_refunded']);
    }
}
