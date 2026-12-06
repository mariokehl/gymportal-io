<?php

namespace App\Services\Frontend;

use App\Enums\MemberStatus;

/**
 * Builds the JSON files that mirror backend enums for the frontend, so labels
 * and colors are maintained in PHP only.
 */
class EnumExportService
{
    /**
     * Target path (relative to the project root) => file contents.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        return [
            'resources/js/generated/memberStatuses.json' => $this->encode($this->memberStatuses()),
        ];
    }

    /**
     * @return array<string, array{label: string, color: string}>
     */
    private function memberStatuses(): array
    {
        $statuses = [];

        foreach (MemberStatus::cases() as $status) {
            $statuses[$status->value] = [
                'label' => $status->label(),
                'color' => $status->color(),
            ];
        }

        return $statuses;
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }
}
