<?php

namespace Flexipos\Hr\Tests\Attendance\Payroll;

use Flexipos\Contracts\Hr\AttendanceDay;

/*
|--------------------------------------------------------------------------
| The field list of the published attendance day, pinned in both directions
| (T-041 plan step 2, AC-67)
|--------------------------------------------------------------------------
|
| Exactly nineteen fields (T-045 AC-38 widened the sixteen of T-041 AC-67 by the
| link and the two leave quantities), no more and no fewer. Adding one (a punch, a note, a
| reason) or removing one turns this red, so a later additive field is a
| deliberate edit of this file. The list is read two ways: from the class by
| reflection, and from the source text, so a mutated copy of the source can
| prove the check bites.
*/

/**
 * The sixteen of T-041 AC-67 and the three of T-045 AC-38, in snake_case as the specs state them.
 *
 * @return list<string>
 */
function attPayrollDayFields(): array
{
    return [
        'employee_id', 'business_date', 'status', 'shift_id', 'first_in', 'last_out', 'worked_minutes',
        'break_minutes', 'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'approved_overtime_minutes',
        'overtime_rate_multiplier', 'needs_review', 'is_locked', 'final', 'leave_request_id', 'leave_paid_quantity',
        'leave_unpaid_quantity',
    ];
}

function attPayrollSnake(string $camel): string
{
    return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $camel));
}

/**
 * The constructor parameter names of the day, read from source text.
 *
 * @return list<string>
 */
function attPayrollSourceParameters(string $source): array
{
    if (preg_match('/function __construct\((.*?)\n    \) \{/s', $source, $block) !== 1) {
        return [];
    }

    preg_match_all('/public\s+(?:readonly\s+)?\??[A-Za-z]+\s+\$(\w+)/', $block[1], $names);

    return $names[1];
}

/**
 * Both directions at once: what the contract has that the spec does not, and
 * what the spec has that the contract lacks.
 *
 * @param  list<string>  $parameters  camelCase names
 * @return array{extra: list<string>, missing: list<string>}
 */
function attPayrollShapeDifference(array $parameters): array
{
    $snake = array_map(attPayrollSnake(...), $parameters);

    return [
        'extra' => array_values(array_diff($snake, attPayrollDayFields())),
        'missing' => array_values(array_diff(attPayrollDayFields(), $snake)),
    ];
}

it('has exactly the nineteen fields of AC-67 and AC-38 as constructor parameters, by reflection', function () {
    $parameters = array_map(
        static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
        (new \ReflectionClass(AttendanceDay::class))->getConstructor()?->getParameters() ?? []
    );

    expect($parameters)->toHaveCount(19)
        ->and(array_map(attPayrollSnake(...), $parameters))->toBe(attPayrollDayFields())
        ->and(attPayrollShapeDifference($parameters))->toBe(['extra' => [], 'missing' => []]);
});

it('has exactly the nineteen fields as public properties, so nothing is hidden outside the constructor', function () {
    $properties = array_map(
        static fn (\ReflectionProperty $property): string => $property->getName(),
        (new \ReflectionClass(AttendanceDay::class))->getProperties()
    );

    expect($properties)->toHaveCount(19)
        ->and(array_map(attPayrollSnake(...), $properties))->toBe(attPayrollDayFields());
});

it('reads the same nineteen from the source text', function () {
    $source = (string) file_get_contents((new \ReflectionClass(AttendanceDay::class))->getFileName());

    expect(attPayrollSourceParameters($source))->toHaveCount(19)
        ->and(attPayrollShapeDifference(attPayrollSourceParameters($source)))->toBe(['extra' => [], 'missing' => []]);
});

it('mutation: a twentieth parameter in a scratch copy of the source is reported', function () {
    $source = (string) file_get_contents((new \ReflectionClass(AttendanceDay::class))->getFileName());
    $mutated = str_replace(
        "        public string \$leaveUnpaidQuantity = self::NO_QUANTITY,\n    ) {",
        "        public string \$leaveUnpaidQuantity = self::NO_QUANTITY,\n        public ?string \$punchNote,\n    ) {",
        $source
    );

    // The mutation really changed the copy.
    expect($mutated)->not->toBe($source);

    expect(attPayrollShapeDifference(attPayrollSourceParameters($mutated)))
        ->toBe(['extra' => ['punch_note'], 'missing' => []]);
});

it('mutation: a removed parameter in a scratch copy of the source is reported', function () {
    $source = (string) file_get_contents((new \ReflectionClass(AttendanceDay::class))->getFileName());
    $mutated = str_replace("        public bool \$isLocked,\n", '', $source);

    expect($mutated)->not->toBe($source)
        ->and(attPayrollShapeDifference(attPayrollSourceParameters($mutated)))
        ->toBe(['extra' => [], 'missing' => ['is_locked']]);
});

it('carries no punch, note, reason or personal field under any name', function () {
    $joined = implode(' ', attPayrollDayFields());

    foreach (['punch', 'note', 'reason', 'name', 'email', 'phone', 'correction', 'leave_type', 'leave_code', 'half_day_period'] as $word) {
        expect($joined)->not->toContain($word);
    }
});
