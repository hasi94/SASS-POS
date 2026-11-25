<?php

declare(strict_types=1);

namespace Flexipos\Hr\Designations;

use Flexipos\Hr\Departments\DepartmentInput;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Limits;

/**
 * The strict parse of a designation request body (T-038 AC-31, AC-32,
 * AC-35). Pure, like {@see DepartmentInput}.
 */
final class DesignationInput
{
    /** The largest level, a `TINYINT UNSIGNED` (AC-32). */
    public const MAX_LEVEL = 255;

    /** @var list<string> */
    private const CREATE = ['code', 'name', 'department_id', 'level'];

    /** @var list<string> */
    private const UPDATE = ['name', 'department_id', 'level'];

    /**
     * Fields that change only through their own operation (AC-35): refused
     * `not_updatable_here` on an update.
     *
     * @var list<string>
     */
    private const ELSEWHERE = ['code', 'is_active', 'id', 'deleted_at'];

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array{code: string, name: string, department_id: ?string, level: int}
     *
     * @throws HrRefused
     */
    public static function forCreate(array $fields): array
    {
        Fields::only($fields, self::CREATE);

        foreach (['code', 'name', 'level'] as $required) {
            if (! array_key_exists($required, $fields)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        return [
            'code' => Input::code($fields['code']),
            'name' => (string) Input::text($fields['name'], Limits::NAME, true, 'name'),
            'department_id' => self::optionalId($fields),
            'level' => Input::integer($fields['level'], 0, self::MAX_LEVEL, 'level'),
        ];
    }

    /**
     * Only the fields the request named, parsed.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array{name?: string, department_id?: ?string, level?: int}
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

        if (array_key_exists('department_id', $fields)) {
            $parsed['department_id'] = self::optionalId($fields);
        }

        if (array_key_exists('level', $fields)) {
            $parsed['level'] = Input::integer($fields['level'], 0, self::MAX_LEVEL, 'level');
        }

        return $parsed;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    private static function optionalId(array $fields): ?string
    {
        if (! array_key_exists('department_id', $fields) || $fields['department_id'] === null) {
            return null;
        }

        return Input::id($fields['department_id'], 'department_id');
    }
}
