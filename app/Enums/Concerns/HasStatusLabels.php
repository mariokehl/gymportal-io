<?php

namespace App\Enums\Concerns;

/**
 * Shared helpers for status enums that provide label() and color().
 *
 * @mixin \BackedEnum
 */
trait HasStatusLabels
{
    /**
     * Status value => label, in declaration order (or in the given order).
     *
     * @param  array<int, self>|null  $cases  restrict to these cases
     * @return array<string, string>
     */
    public static function labels(?array $cases = null): array
    {
        $labels = [];

        foreach ($cases ?? self::cases() as $status) {
            $labels[$status->value] = $status->label();
        }

        return $labels;
    }

    /**
     * Label for a raw status value; unknown values are returned unchanged.
     */
    public static function labelFor(?string $value): ?string
    {
        return self::tryFrom((string) $value)?->label() ?? $value;
    }

    /**
     * Color for a raw status value; unknown values are gray.
     */
    public static function colorFor(?string $value): string
    {
        return self::tryFrom((string) $value)?->color() ?? 'gray';
    }

    /**
     * Data exported to the frontend (see App\Services\Frontend\EnumExportService).
     *
     * @return array<string, array{label: string, color: string}>
     */
    public static function toFrontend(): array
    {
        $statuses = [];

        foreach (self::cases() as $status) {
            $statuses[$status->value] = [
                'label' => $status->label(),
                'color' => $status->color(),
            ];
        }

        return $statuses;
    }
}
