<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * The pure checks of a structure create, clone and update body (T-048 AC-18,
 * AC-19, AC-23, plan Ruling 6): no statement is issued here.
 */
final class SalaryStructureInput
{
    /**
     * The create body, in AC-18's order: unknown keys, `structure_id`, `code`, `name`, `description`.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws PayrollRefused
     */
    public static function forCreate(array $fields): SalaryStructureDraft
    {
        Fields::only($fields, ['structure_id', 'code', 'name', 'description']);

        return new SalaryStructureDraft(
            Input::id($fields['structure_id'] ?? null, 'structure_id'),
            Input::code($fields['code'] ?? null),
            (string) Input::text($fields['name'] ?? null, PayrollLimits::NAME, true, 'name'),
            Input::text($fields['description'] ?? null, PayrollLimits::DESCRIPTION, false, 'description'),
            null,
        );
    }

    /**
     * The clone body, in AC-23's order: unknown keys, the two ids, `code`, `name`, `description`.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws PayrollRefused
     */
    public static function forClone(array $fields): SalaryStructureDraft
    {
        Fields::only($fields, ['structure_id', 'source_structure_id', 'code', 'name', 'description']);

        $structureId = Input::id($fields['structure_id'] ?? null, 'structure_id');
        $sourceId = Input::id($fields['source_structure_id'] ?? null, 'source_structure_id');

        return new SalaryStructureDraft(
            $structureId,
            Input::code($fields['code'] ?? null),
            (string) Input::text($fields['name'] ?? null, PayrollLimits::NAME, true, 'name'),
            Input::text($fields['description'] ?? null, PayrollLimits::DESCRIPTION, false, 'description'),
            $sourceId,
        );
    }

    /**
     * The update body: `code` is immutable, `is_active` has its own operations, `lines` and any other key are
     * unknown, an empty body is refused, `description: null` clears it.
     *
     * @param  array<array-key, mixed>  $fields
     *
     * @throws PayrollRefused
     */
    public static function forUpdate(array $fields): SalaryStructureChanges
    {
        if (array_key_exists('code', $fields)) {
            throw PayrollRefused::because(PayrollRefusal::FieldImmutable, 'The code cannot be changed.', 'code');
        }

        if (array_key_exists('is_active', $fields)) {
            throw PayrollRefused::because(PayrollRefusal::NotUpdatableHere, 'Deactivate and reactivate have their own operations.', 'is_active');
        }

        Fields::only($fields, ['name', 'description']);

        if ($fields === []) {
            throw PayrollRefused::validation('fields', 'At least one field must be supplied.');
        }

        return new SalaryStructureChanges(
            array_key_exists('name', $fields) ? (string) Input::text($fields['name'], PayrollLimits::NAME, true, 'name') : null,
            array_key_exists('description', $fields),
            array_key_exists('description', $fields) ? Input::text($fields['description'], PayrollLimits::DESCRIPTION, false, 'description') : null,
        );
    }

    private function __construct() {}
}
