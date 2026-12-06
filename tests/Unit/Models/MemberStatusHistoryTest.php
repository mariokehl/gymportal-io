<?php

namespace Tests\Unit\Models;

use App\Models\Member;
use App\Models\MemberStatusHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MemberStatusHistoryTest extends TestCase
{
    #[Test]
    #[DataProvider('statusProvider')]
    public function status_texts_use_the_member_status_labels(string $status): void
    {
        $history = new MemberStatusHistory([
            'old_status' => $status,
            'new_status' => $status,
        ]);

        $this->assertSame(Member::STATUS_LABELS[$status], $history->old_status_text);
        $this->assertSame(Member::STATUS_LABELS[$status], $history->new_status_text);
    }

    public static function statusProvider(): array
    {
        return array_map(fn (string $status) => [$status], array_combine(
            array_keys(Member::STATUS_LABELS),
            array_keys(Member::STATUS_LABELS),
        ));
    }

    #[Test]
    public function unknown_status_falls_back_to_the_raw_value(): void
    {
        $history = new MemberStatusHistory(['old_status' => 'legacy', 'new_status' => 'active']);

        $this->assertSame('legacy', $history->old_status_text);
    }
}
