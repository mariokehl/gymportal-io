<?php

namespace Tests\Unit\Models;

use App\Enums\MemberStatus;
use App\Models\MemberStatusHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MemberStatusHistoryTest extends TestCase
{
    #[Test]
    #[DataProvider('statusProvider')]
    public function status_texts_use_the_member_status_labels(MemberStatus $status): void
    {
        $history = new MemberStatusHistory([
            'old_status' => $status->value,
            'new_status' => $status->value,
        ]);

        $this->assertSame($status->label(), $history->old_status_text);
        $this->assertSame($status->label(), $history->new_status_text);
    }

    public static function statusProvider(): array
    {
        $cases = [];

        foreach (MemberStatus::cases() as $status) {
            $cases[$status->value] = [$status];
        }

        return $cases;
    }

    #[Test]
    public function unknown_status_falls_back_to_the_raw_value(): void
    {
        $history = new MemberStatusHistory(['old_status' => 'legacy', 'new_status' => 'active']);

        $this->assertSame('legacy', $history->old_status_text);
    }
}
