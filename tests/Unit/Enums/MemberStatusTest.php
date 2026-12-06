<?php

namespace Tests\Unit\Enums;

use App\Enums\MemberStatus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MemberStatusTest extends TestCase
{
    #[Test]
    public function labels_are_keyed_by_value_in_declaration_order(): void
    {
        $this->assertSame(
            array_map(fn (MemberStatus $status) => $status->value, MemberStatus::cases()),
            array_keys(MemberStatus::labels()),
        );
        $this->assertSame('Extern', MemberStatus::labels()['extern']);
    }

    #[Test]
    public function label_for_returns_the_raw_value_for_unknown_statuses(): void
    {
        $this->assertSame('Gesperrt', MemberStatus::labelFor('blocked'));
        $this->assertSame('legacy', MemberStatus::labelFor('legacy'));
        $this->assertNull(MemberStatus::labelFor(null));
    }
}
