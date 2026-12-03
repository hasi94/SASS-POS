<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * The pure checks of a component create and update body (T-048 AC-10 to AC-15,
 * plan Ruling 5): no statement is issued here, so a body refused here has read
 * and written nothing.
 */
final class PayComponentInput
{
    /**
     * The create body, in AC-14's order: unknown keys, `component_id`, `code`, `name`, `kind`, `calculation`,
     * `is_taxable`, then the combination rules of AC-13.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws PayrollRefused
     */
    public static function forCreate(array $fields): PayComponentDraft
    {
        Fields::only($fields, ['component_id', 'code', 'name', 'kind', 'calculation', 'is_taxable']);

        $id = Input::id($fields['component_id'] ?? null, 'component_id');
        $code = Input::code($fields['code'] ?? null);
        $name = (string) Input::text($fields['name'] ?? null, PayrollLimits::NAME, true, 'name');
        $kind = self::kind($fields['kind'] ?? null);
        $calculation = self::calculation($fields['calculation'] ?? null);
        $taxable = Input::flag($fields['is_taxable'] ?? null, 'is_taxable');

        self::combination($kind, $calculation, $taxable);

        return new PayComponentDraft($id, $code, $name, $kind, $calculation, $taxable);
    }

    /**
     * The update body, in AC-15's order: `code` is immutable (judged first, even beside an unknown key),
     * `is_active` has its own operations, any other unknown key is refused, an empty body is refused, each supplied
     * field is judged as at create, and only the AC-13 pairs both supplied are judged here (the rest, on the
     * resulting values, inside the transaction).
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws PayrollRefused
     */
    public static function forUpdate(array $fields): PayComponentChanges
    {
        if (array_key_exists('code', $fields)) {
            throw PayrollRefused::because(PayrollRefusal::FieldImmutable, 'The code cannot be changed.', 'code');
        }

        if (array_key_exists('is_active', $fields)) {
            throw PayrollRefused::because(PayrollRefusal::NotUpdatableHere, 'Deactivate and reactivate have their own operations.', 'is_active');
        }

        Fields::only($fields, ['name', 'kind', 'calculation', 'is_taxable']);

        if ($fields === []) {
            throw PayrollRefused::validation('fields', 'At least one field must be supplied.');
        }

        $name = array_key_exists('name', $fields) ? (string) Input::text($fields['name'], PayrollLimits::NAME, true, 'name') : null;
        $kind = array_key_exists('kind', $fields) ? self::kind($fields['kind']) : null;
        $calculation = array_key_exists('calculation', $fields) ? self::calculation($fields['calculation']) : null;
        $taxable = array_key_exists('is_taxable', $fields) ? Input::flag($fields['is_taxable'], 'is_taxable') : null;

        if ($kind !== null && $calculation !== null) {
            self::basis($kind, $calculation);
        }

        if ($kind === ComponentKind::Deduction && $taxable === true) {
            throw PayrollRefused::validation('is_taxable', 'A deduction cannot be taxable.');
        }

        return new PayComponentChanges($name, $kind, $calculation, $taxable);
    }

    /**
     * The AC-13 rules on a full set of values (used on the resulting values inside the update transaction).
     *
     * @throws PayrollRefused base_not_allowed, validation
     */
    public static function combination(ComponentKind $kind, CalculationMethod $calculation, bool $taxable): void
    {
        self::basis($kind, $calculation);

        if ($kind === ComponentKind::Deduction && $taxable) {
            throw PayrollRefused::validation('is_taxable', 'A deduction cannot be taxable.');
        }
    }

    private static function basis(ComponentKind $kind, CalculationMethod $calculation): void
    {
        if (! $calculation->allowedFor($kind)) {
            throw PayrollRefused::because(
                PayrollRefusal::BaseNotAllowed,
                'An earning cannot be calculated on gross or taxable gross.',
                'calculation',
            );
        }
    }

    private static function kind(mixed $value): ComponentKind
    {
        $kind = Input::enum($value, ComponentKind::class, 'kind');

        return $kind instanceof ComponentKind ? $kind : throw PayrollRefused::validation('kind', 'The kind is not one of the accepted values.');
    }

    private static function calculation(mixed $value): CalculationMethod
    {
        $calculation = Input::enum($value, CalculationMethod::class, 'calculation');

        return $calculation instanceof CalculationMethod ? $calculation : throw PayrollRefused::validation('calculation', 'The calculation is not one of the accepted values.');
    }

    private function __construct() {}
}
