<?php

namespace Flexipos\Hr\Tests\Leave\Payroll;

use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\LeaveReadiness;
use Flexipos\Contracts\Hr\LeaveTotals;
use Flexipos\Contracts\Hr\PayrollLeaveRefusal;
use Flexipos\Contracts\Hr\PayrollLeaveRefused;
use InvalidArgumentException;

/*
|--------------------------------------------------------------------------
| The field lists of the published leave values, pinned in both directions
| (T-044 plan step 2, AC-59, AC-62; the T-041 `AttendancePayrollShapeTest`
| shape)
|--------------------------------------------------------------------------
|
| `LeaveDay` has exactly eight fields, `LeaveTotals` three and `LeaveReadiness`
| two. Adding one (a reason, a note) or removing one turns this red, so a later
| additive field is a deliberate edit of this file. Each list is read two ways:
| from the class by reflection, and from the source text, so a mutated copy of
| the source can prove the check bites.
*/

/**
 * The eight of AC-59, in snake_case as the spec states them.
 *
 * @return list<string>
 */
function leavePayrollDayFields(): array
{
    return [
        'employee_id', 'leave_date', 'leave_request_id', 'leave_type_id', 'leave_type_code', 'is_paid', 'quantity',
        'half_day_period',
    ];
}

/**
 * @return array<class-string, list<string>>
 */
function leavePayrollValueFields(): array
{
    return [
        LeaveDay::class => leavePayrollDayFields(),
        LeaveTotals::class => ['paid_quantity', 'unpaid_quantity', 'leave_dates'],
        LeaveReadiness::class => ['pending_requests', 'ready'],
    ];
}

function leavePayrollSnake(string $camel): string
{
    return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $camel));
}

/**
 * The constructor parameter names of a value, read from source text.
 *
 * @return list<string>
 */
function leavePayrollSourceParameters(string $source): array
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
 * @param  list<string>  $expected  snake_case names
 * @return array{extra: list<string>, missing: list<string>}
 */
function leavePayrollShapeDifference(array $parameters, array $expected): array
{
    $snake = array_map(leavePayrollSnake(...), $parameters);

    return [
        'extra' => array_values(array_diff($snake, $expected)),
        'missing' => array_values(array_diff($expected, $snake)),
    ];
}

it('has exactly the fields of AC-59 as constructor parameters, by reflection, for each of the three values', function () {
    foreach (leavePayrollValueFields() as $class => $expected) {
        $parameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? []
        );

        expect([$class => array_map(leavePayrollSnake(...), $parameters)])->toBe([$class => $expected])
            ->and(leavePayrollShapeDifference($parameters, $expected))->toBe(['extra' => [], 'missing' => []]);
    }

    expect(leavePayrollDayFields())->toHaveCount(8);
});

it('has exactly those fields as public properties, so nothing is hidden outside the constructor', function () {
    foreach (leavePayrollValueFields() as $class => $expected) {
        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass($class))->getProperties()
        );

        expect([$class => array_map(leavePayrollSnake(...), $properties)])->toBe([$class => $expected]);
    }
});

it('reads the same lists from the source text', function () {
    foreach (leavePayrollValueFields() as $class => $expected) {
        $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());

        expect([$class => leavePayrollSourceParameters($source)])->not->toBe([$class => []])
            ->and(leavePayrollShapeDifference(leavePayrollSourceParameters($source), $expected))->toBe(['extra' => [], 'missing' => []]);
    }
});

it('mutation: a ninth parameter in a scratch copy of the source is reported', function () {
    $source = (string) file_get_contents((new \ReflectionClass(LeaveDay::class))->getFileName());
    $mutated = str_replace(
        "        public ?string \$halfDayPeriod,\n    ) {",
        "        public ?string \$halfDayPeriod,\n        public ?string \$reason,\n    ) {",
        $source
    );

    // The mutation really changed the copy.
    expect($mutated)->not->toBe($source);

    expect(leavePayrollShapeDifference(leavePayrollSourceParameters($mutated), leavePayrollDayFields()))
        ->toBe(['extra' => ['reason'], 'missing' => []]);
});

it('mutation: a removed parameter in a scratch copy of the source is reported', function () {
    $source = (string) file_get_contents((new \ReflectionClass(LeaveDay::class))->getFileName());
    $mutated = str_replace("        public bool \$isPaid,\n", '', $source);

    expect($mutated)->not->toBe($source)
        ->and(leavePayrollShapeDifference(leavePayrollSourceParameters($mutated), leavePayrollDayFields()))
        ->toBe(['extra' => [], 'missing' => ['is_paid']]);
});

it('carries no reason, note or personal field under any name', function () {
    $joined = implode(' ', array_merge(...array_values(leavePayrollValueFields())));

    foreach (['reason', 'note', 'name', 'email', 'phone', 'decision', 'cancel'] as $word) {
        expect($joined)->not->toContain($word);
    }
});

/**
 * @param  array<string, mixed>  $overrides  by constructor parameter name
 */
function leavePayrollDay(array $overrides = []): LeaveDay
{
    return new LeaveDay(...array_merge([
        'employeeId' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'leaveDate' => '2026-03-02',
        'leaveRequestId' => '01JABCDEFGHJKMNPQRSTVWXYZ1', 'leaveTypeId' => '01JABCDEFGHJKMNPQRSTVWXYZ2',
        'leaveTypeCode' => 'ANNUAL', 'isPaid' => true, 'quantity' => '1.0000', 'halfDayPeriod' => null,
    ], $overrides));
}

it('builds a leave day and refuses a quantity that is not four decimals, and each other malformed field', function () {
    expect(leavePayrollDay()->quantity)->toBe('1.0000')
        ->and(leavePayrollDay(['quantity' => '0.5000', 'halfDayPeriod' => 'morning'])->halfDayPeriod)->toBe('morning')
        ->and(leavePayrollDay(['halfDayPeriod' => 'afternoon'])->halfDayPeriod)->toBe('afternoon');

    foreach ([
        ['quantity' => '1'],
        ['quantity' => '1.0'],
        ['quantity' => '1.00000'],
        ['quantity' => '-1.0000'],
        ['quantity' => 'one'],
        ['quantity' => '1,0000'],
        ['employeeId' => ''],
        ['leaveRequestId' => ''],
        ['leaveTypeId' => ''],
        ['leaveTypeCode' => ''],
        ['leaveDate' => '2026-3-2'],
        ['leaveDate' => '2026-03-02T00:00:00Z'],
        ['halfDayPeriod' => 'evening'],
        ['halfDayPeriod' => ''],
    ] as $bad) {
        expect(fn () => leavePayrollDay($bad))->toThrow(InvalidArgumentException::class);
    }
});

it('builds totals and refuses a quantity that is not four decimals or a negative count', function () {
    expect((new LeaveTotals('2.5000', '0.0000', 3))->leaveDates)->toBe(3)
        ->and(LeaveTotals::none()->paidQuantity)->toBe('0.0000');

    foreach ([['2.5', '0.0000', 1], ['2.5000', '0', 1], ['2.5000', '0.0000', -1]] as $bad) {
        expect(fn () => new LeaveTotals(...$bad))->toThrow(InvalidArgumentException::class);
    }
});

it('builds readiness and refuses a ready that disagrees with the count', function () {
    expect((new LeaveReadiness(0, true))->ready)->toBeTrue()
        ->and((new LeaveReadiness(2, false))->pendingRequests)->toBe(2)
        ->and(LeaveReadiness::allClear()->ready)->toBeTrue();

    foreach ([[0, false], [2, true], [-1, false]] as $bad) {
        expect(fn () => new LeaveReadiness(...$bad))->toThrow(InvalidArgumentException::class);
    }
});

it('refuses a call only through a named constructor carrying one cause', function () {
    $refused = PayrollLeaveRefused::because(PayrollLeaveRefusal::RangeInvalid, 'The range is over 366 days.');

    expect($refused->reason)->toBe(PayrollLeaveRefusal::RangeInvalid)
        ->and(array_map(static fn (PayrollLeaveRefusal $case): string => $case->value, PayrollLeaveRefusal::cases()))
        ->toBe(['validation', 'range_invalid'])
        ->and((new \ReflectionClass(PayrollLeaveRefused::class))->getConstructor()?->isPrivate())->toBeTrue();
});
