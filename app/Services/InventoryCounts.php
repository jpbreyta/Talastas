<?php

namespace App\Services;

use Illuminate\Support\Collection;

class InventoryCounts
{
    public const AVAILABILITY_FIELDS = ['active_count', 'retired_count', 'functional_count', 'defective_count'];

    public static function quantity(mixed $value): ?int
    {
        return (is_int($value) && $value >= 0) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) && (float) $value <= PHP_INT_MAX) ? (int) $value : null;
    }

    public static function isActiveOnly(array $counts): bool
    {
        return self::quantity($counts['active_count'] ?? null) !== null
            && self::quantity($counts['retired_count'] ?? null) === null
            && self::quantity($counts['defective_count'] ?? null) === null
            && ($counts['functional_count_recorded'] ?? false) !== true;
    }

    public static function functionalValue(array $counts): ?int
    {
        $functional = self::quantity($counts['functional_count'] ?? null);
        if (array_key_exists('functional_count_recorded', $counts)) {
            return ($counts['functional_count_recorded'] ?? false) === true
                ? $functional
                : (self::isActiveOnly($counts) ? self::quantity($counts['active_count'] ?? null) : null);
        }
        return $functional ?? (self::isActiveOnly($counts) ? self::quantity($counts['active_count'] ?? null) : null);
    }

    public static function status(array $counts): string
    {
        $effective = $counts;
        if (self::isActiveOnly($counts)) {
            $effective['functional_count'] = self::quantity($counts['active_count'] ?? null);
        }
        $recorded = collect(self::AVAILABILITY_FIELDS)
            ->filter(fn ($field) => self::quantity($effective[$field] ?? null) !== null)->count();

        $totalRecorded = self::quantity($counts['total_count'] ?? null) !== null;

        return match (true) {
            !$totalRecorded && $recorded === 0 => 'Availability Not Recorded',
            $totalRecorded && $recorded === count(self::AVAILABILITY_FIELDS) => 'Availability Recorded',
            default => 'Availability Partially Recorded',
        };
    }

    /** A complete sum is unavailable if even one source quantity is unknown. */
    public static function sum(Collection $items, string $field): ?int
    {
        return $items->isNotEmpty() && $items->every(fn ($item) => self::quantity(data_get($item, $field)) !== null)
            ? (int) $items->sum($field) : null;
    }

    /** Integer/range rules run before these consistency checks. */
    public static function errors(array $counts): array
    {
        $total = self::quantity($counts['total_count'] ?? null);
        $errors = $total === null ? ['total_count' => 'Enter Total for a recorded inventory item. Availability fields may be left blank.'] : [];
        foreach (['total_count', ...self::AVAILABILITY_FIELDS] as $field) {
            if (isset($counts[$field]) && $counts[$field] !== '' && self::quantity($counts[$field]) === null) {
                $errors[$field] = 'Must be a nonnegative integer.';
            }
        }
        foreach (self::AVAILABILITY_FIELDS as $field) {
            $value = self::quantity($counts[$field] ?? null);
            if ($total !== null && $value !== null && $value > $total) {
                $errors[$field] = ucfirst(str_replace('_count', '', $field)).' units cannot exceed Total units.';
            }
        }
        return $errors;
    }
}
