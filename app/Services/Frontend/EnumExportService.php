<?php

namespace App\Services\Frontend;

use App\Enums\ChargebackStatus;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;

/**
 * Builds the JSON files that mirror backend enums for the frontend, so labels
 * and colors are maintained in PHP only.
 */
class EnumExportService
{
    /**
     * Target file name in resources/js/generated => enum class using
     * App\Enums\Concerns\HasStatusLabels.
     */
    private const EXPORTS = [
        'memberStatuses.json' => MemberStatus::class,
        'membershipStatuses.json' => MembershipStatus::class,
        'paymentStatuses.json' => PaymentStatus::class,
        'chargebackStatuses.json' => ChargebackStatus::class,
        'refundStatuses.json' => RefundStatus::class,
    ];

    /**
     * Target path (relative to the project root) => file contents.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        $files = [];

        foreach (self::EXPORTS as $file => $enum) {
            $files['resources/js/generated/'.$file] = $this->encode($enum::toFrontend());
        }

        return $files;
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
