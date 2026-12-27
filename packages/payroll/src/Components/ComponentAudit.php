<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * The only builder of a component audit row's `before` and `after` (T-048 AC-67,
 * plan Ruling 10, source rule (h)).
 *
 * Each method takes named scalar arguments and returns a fixed key set: codes,
 * names, enumerated words and flags. A component has no amount to leak, but the
 * rule is uniform with the structure and salary builders: no handler writes an
 * audit array of its own.
 */
final class ComponentAudit
{
    /**
     * @return array{code: string, name: string, kind: string, calculation: string, is_taxable: bool}
     */
    public static function created(string $code, string $name, string $kind, string $calculation, bool $isTaxable): array
    {
        return ['code' => $code, 'name' => $name, 'kind' => $kind, 'calculation' => $calculation, 'is_taxable' => $isTaxable];
    }

    /**
     * The values of the changed fields before the update, keyed by field name.
     *
     * @param  array<string, string|bool>  $changed  only name, kind, calculation, is_taxable
     * @return array<string, string|bool>
     */
    public static function updatedBefore(array $changed): array
    {
        return self::fields($changed);
    }

    /**
     * The code and the values of the changed fields after the update.
     *
     * @param  array<string, string|bool>  $changed  only name, kind, calculation, is_taxable
     * @return array<string, string|bool>
     */
    public static function updatedAfter(string $code, array $changed): array
    {
        return ['code' => $code, ...self::fields($changed)];
    }

    /**
     * @return array{code: string, is_active: bool}
     */
    public static function state(string $code, bool $isActive): array
    {
        return ['code' => $code, 'is_active' => $isActive];
    }

    /**
     * @return array{code: string}
     */
    public static function deleted(string $code): array
    {
        return ['code' => $code];
    }

    /**
     * @param  array<string, string|bool>  $changed
     * @return array<string, string|bool>
     */
    private static function fields(array $changed): array
    {
        $kept = [];

        foreach (['name', 'kind', 'calculation', 'is_taxable'] as $field) {
            if (array_key_exists($field, $changed)) {
                $kept[$field] = $changed[$field];
            }
        }

        return $kept;
    }

    private function __construct() {}
}
