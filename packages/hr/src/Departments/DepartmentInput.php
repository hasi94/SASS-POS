<?php

declare(strict_types=1);

namespace Flexipos\Hr\Departments;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Limits;

/**
 * The strict parse of a department request body (T-038 AC-16, AC-17, AC-22).
 *
 * Pure: no statement runs here, so every rule is a dataset. The refusal for
 * an unknown key names every offender and never a value (Ruling 8).
 */
final class DepartmentInput
{
    /** @var list<string> */
    private const CREATE = ['code', 'name', 'parent_id', 'manager_employee_id', 'branch_id'];

    /** @var list<string> */
    private const UPDATE = ['name', 'manager_employee_id', 'branch_id'];

    /**
     * Fields that exist but change only through their own operation (D-21,
     * AC-22): refused `not_updatable_here` on an update.
     *
     * @var list<string>
     */
    private const ELSEWHERE = ['code', 'parent_id', 'is_active', 'id', 'deleted_at'];

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array{code: string, name: string, parent_id: ?string, manager_employee_id: ?string, branch_id: ?string}
     *
     * @throws HrRefused
     */
    public static function forCreate(array $fields): array
    {
        Fields::only($fields, self::CREATE);

        if (! array_key_exists('code', $fields)) {
            throw HrRefused::validation('code', 'The code is required.');
        }

        if (! array_key_exists('name', $fields)) {
            throw HrRefused::validation('name', 'The name is required.');
        }

        return [
            'code' => Input::code($fields['code']),
            'name' => (string) Input::text($fields['name'], Limits::NAME, true, 'name'),
            'parent_id' => self::optionalId($fields, 'parent_id'),
            'manager_employee_id' => self::optionalId($fields, 'manager_employee_id'),
            'branch_id' => self::optionalId($fields, 'branch_id'),
        ];
    }

    /**
     * Only the fields the request named, parsed.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array{name?: string, manager_employee_id?: ?string, branch_id?: ?string}
     *
     * @throws HrRefused
     */
    public static function forUpdate(array $fields): array
    {
        Fields::only($fields, self::UPDATE, self::ELSEWHERE);

        $parsed = [];

        if (array_key_exists('name', $fields)) {
            $parsed['name'] = (string) Input::text($fields['name'], Limits::NAME, true, 'name');
        }

        foreach (['manager_employee_id', 'branch_id'] as $field) {
            if (array_key_exists($field, $fields)) {
                $parsed[$field] = self::optionalId($fields, $field);
            }
        }

        return $parsed;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private static function optionalId(array $fields, string $field): ?string
    {
        if (! array_key_exists($field, $fields) || $fields[$field] === null) {
            return null;
        }

        return Input::id($fields[$field], $field);
    }
}
