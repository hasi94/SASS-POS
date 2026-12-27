<?php

namespace Flexipos\Hr\Tests\Contracts;

use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceTotals;
use Flexipos\Contracts\Hr\NoPayrollAttendance;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionParameter;

/*
|--------------------------------------------------------------------------
| The leave fields of the published attendance contract (T-045 plan step 2;
| AC-38, AC-39 constructor half, AC-40 value half, AC-43)
|--------------------------------------------------------------------------
|
| Pure. The day is nineteen fields: the sixteen of T-041, unchanged in name and
| order, then the request the day shows and the paid and unpaid leave of the
| day. The shape is pinned by reflection AND by source text, with mutations on
| scratch copies of the source, so the check is proved to bite.
*/

/**
 * @return list<string> the nineteen constructor parameters in order
 */
function alContractFields(): array
{
    return [
        'employeeId', 'businessDate', 'status', 'shiftId', 'firstIn', 'lastOut', 'workedMinutes', 'breakMinutes',
        'lateMinutes', 'earlyLeaveMinutes', 'overtimeMinutes', 'approvedOvertimeMinutes', 'overtimeRateMultiplier',
        'needsReview', 'isLocked', 'final', 'leaveRequestId', 'leavePaidQuantity', 'leaveUnpaidQuantity',
    ];
}

/**
 * @param  array<string, mixed>  $overrides  by constructor parameter name
 */
function alContractDay(array $overrides = []): AttendanceDay
{
    return new AttendanceDay(...array_merge([
        'employeeId' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'businessDate' => '2026-12-08', 'status' => 'on_leave',
        'shiftId' => null, 'firstIn' => null, 'lastOut' => null, 'workedMinutes' => 0, 'breakMinutes' => 0,
        'lateMinutes' => 0, 'earlyLeaveMinutes' => 0, 'overtimeMinutes' => 0, 'approvedOvertimeMinutes' => 0,
        'overtimeRateMultiplier' => null, 'needsReview' => false, 'isLocked' => false, 'final' => true,
        'leaveRequestId' => '01JABCDEFGHJKMNPQRSTVWXYZ1', 'leavePaidQuantity' => '1.0000', 'leaveUnpaidQuantity' => '0.0000',
    ], $overrides));
}

/**
 * The constructor parameter names, read from source text.
 *
 * @return list<string>
 */
function alContractSourceParameters(string $source): array
{
    if (preg_match('/function __construct\((.*?)\n    \) \{/s', $source, $block) !== 1) {
        return [];
    }

    preg_match_all('/public\s+(?:readonly\s+)?\??[A-Za-z]+\s+\$(\w+)/', $block[1], $names);

    return $names[1];
}

/**
 * @param  list<string>  $parameters
 * @return array{extra: list<string>, missing: list<string>}
 */
function alContractShapeDifference(array $parameters): array
{
    return [
        'extra' => array_values(array_diff($parameters, alContractFields())),
        'missing' => array_values(array_diff(alContractFields(), $parameters)),
    ];
}

function alContractSource(): string
{
    return (string) file_get_contents((new ReflectionClass(AttendanceDay::class))->getFileName());
}

it('has exactly the nineteen fields in order, by reflection and by source text (AC-38)', function () {
    $parameters = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        (new ReflectionClass(AttendanceDay::class))->getConstructor()?->getParameters() ?? []
    );

    expect($parameters)->toBe(alContractFields())
        ->and(alContractSourceParameters(alContractSource()))->toBe(alContractFields());

    // The sixteen of T-041 keep their names and their order; the three new ones come after `final`.
    expect(array_slice($parameters, 0, 16))->toBe(array_slice(alContractFields(), 0, 16))
        ->and(array_slice($parameters, 16))->toBe(['leaveRequestId', 'leavePaidQuantity', 'leaveUnpaidQuantity']);
});

it('reports a scratch twentieth field, a scratch removed field, and a field named for a leave type or reason (AC-38 mutations)', function () {
    $source = alContractSource();

    $twentieth = str_replace(
        "        public string \$leaveUnpaidQuantity = self::NO_QUANTITY,\n    ) {",
        "        public string \$leaveUnpaidQuantity = self::NO_QUANTITY,\n        public ?string \$leaveTypeCode = null,\n    ) {",
        $source
    );

    expect($twentieth)->not->toBe($source)
        ->and(alContractShapeDifference(alContractSourceParameters($twentieth)))->toBe(['extra' => ['leaveTypeCode'], 'missing' => []]);

    $removed = str_replace("        public string \$leavePaidQuantity = self::NO_QUANTITY,\n", '', $source);

    expect($removed)->not->toBe($source)
        ->and(alContractShapeDifference(alContractSourceParameters($removed)))->toBe(['extra' => [], 'missing' => ['leavePaidQuantity']]);

    // A leave type or a reason is refused by name, whatever else the field list says.
    $named = static fn (array $parameters): array => array_values(array_filter(
        $parameters,
        static fn (string $name): bool => preg_match('/leavetype|leavecode|leavereason|leavenote|halfdayperiod|reason|note/i', $name) === 1
    ));

    expect($named(alContractFields()))->toBe([])
        ->and($named(['leaveTypeCode']))->toBe(['leaveTypeCode'])
        ->and($named(['leaveReason']))->toBe(['leaveReason'])
        ->and($named(alContractSourceParameters($twentieth)))->toBe(['leaveTypeCode']);
});

it('builds a day with and without leave, and a sixteen-argument construction equals the nineteen-field value with the defaults (AC-38)', function () {
    $sixteen = [
        'employeeId' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'businessDate' => '2026-03-02', 'status' => 'present',
        'shiftId' => null, 'firstIn' => null, 'lastOut' => null, 'workedMinutes' => 480, 'breakMinutes' => 0,
        'lateMinutes' => 0, 'earlyLeaveMinutes' => 0, 'overtimeMinutes' => 0, 'approvedOvertimeMinutes' => 0,
        'overtimeRateMultiplier' => null, 'needsReview' => false, 'isLocked' => false, 'final' => true,
    ];

    expect(new AttendanceDay(...$sixteen))->toEqual(new AttendanceDay(...$sixteen, leaveRequestId: null, leavePaidQuantity: '0.0000', leaveUnpaidQuantity: '0.0000'))
        ->and((new AttendanceDay(...$sixteen))->leaveRequestId)->toBeNull()
        ->and((new AttendanceDay(...$sixteen))->leavePaidQuantity)->toBe('0.0000')
        ->and((new AttendanceDay(...$sixteen))->leaveUnpaidQuantity)->toBe('0.0000');

    $day = alContractDay(['leavePaidQuantity' => '0.5000', 'leaveUnpaidQuantity' => '0.5000']);

    expect($day->leaveRequestId)->toBe('01JABCDEFGHJKMNPQRSTVWXYZ1')
        ->and([$day->leavePaidQuantity, $day->leaveUnpaidQuantity])->toBe(['0.5000', '0.5000']);
});

it('refuses a quantity of any other shape (AC-39)', function () {
    foreach (['1', '1.5', '1.50000', '-0.5000', '01.0000', '', '1,0000', ' 1.0000', '1.0000 ', '1e0.0000', '.5000', 'abc'] as $bad) {
        expect(fn () => alContractDay(['leavePaidQuantity' => $bad]))->toThrow(InvalidArgumentException::class)
            ->and(fn () => alContractDay(['leaveUnpaidQuantity' => $bad, 'leavePaidQuantity' => '1.0000']))->toThrow(InvalidArgumentException::class);
    }

    // Control: the same day with the shapes that are allowed.
    foreach (['0.0000', '0.5000', '1.0000', '2.5000', '10.0000'] as $good) {
        expect(alContractDay(['leavePaidQuantity' => $good, 'leaveUnpaidQuantity' => '1.0000'])->leavePaidQuantity)->toBe($good);
    }
});

it('refuses a link with both quantities zero, leave with no link, an on_leave day with no link, and an empty link (AC-39)', function () {
    $zero = ['leavePaidQuantity' => '0.0000', 'leaveUnpaidQuantity' => '0.0000'];

    expect(fn () => alContractDay($zero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => alContractDay(['status' => 'present'] + $zero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => alContractDay(['status' => 'present', 'leaveRequestId' => null, 'leavePaidQuantity' => '0.5000']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => alContractDay(['status' => 'present', 'leaveRequestId' => null, 'leaveUnpaidQuantity' => '0.5000']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => alContractDay(['leaveRequestId' => null]))->toThrow(InvalidArgumentException::class)
        // An on_leave day (the helper's default status) with no link and no quantity: only the on_leave rule refuses it.
        ->and(fn () => alContractDay(['leaveRequestId' => null] + $zero))->toThrow(InvalidArgumentException::class)
        ->and(fn () => alContractDay(['leaveRequestId' => '']))->toThrow(InvalidArgumentException::class);

    // Controls, one for each refusal: a worked day with half a day of leave and a link is a valid `present` day,
    // and a day with neither link nor quantity is valid.
    expect(alContractDay(['status' => 'present', 'leavePaidQuantity' => '0.5000', 'workedMinutes' => 480])->status)->toBe('present')
        ->and(alContractDay(['status' => 'present', 'leaveRequestId' => null] + $zero)->leaveRequestId)->toBeNull()
        ->and(alContractDay(['status' => 'on_leave', 'leavePaidQuantity' => '0.0000', 'leaveUnpaidQuantity' => '1.0000'])->leaveUnpaidQuantity)->toBe('1.0000');
});

it('refuses a sixth status, and accepts each of the five (AC-39)', function () {
    expect(AttendanceDay::STATUSES)->toBe(['present', 'late', 'half_day', 'absent', 'on_leave']);

    foreach (['holiday', 'weekend', 'no_pay', 'leave', 'ON_LEAVE', ''] as $status) {
        expect(fn () => alContractDay(['status' => $status]))->toThrow(InvalidArgumentException::class);
    }

    foreach (AttendanceDay::STATUSES as $status) {
        $leave = $status === 'on_leave' ? [] : ['leaveRequestId' => null, 'leavePaidQuantity' => '0.0000'];

        expect(alContractDay(['status' => $status] + $leave)->status)->toBe($status);
    }
});

it('builds totals with five keys and two leave sums that default to zero, and refuses a missing on_leave key (AC-40)', function () {
    $keys = ['present' => 1, 'late' => 0, 'half_day' => 0, 'absent' => 1, 'on_leave' => 3];
    $totals = new AttendanceTotals($keys, 2400, 60, 5, 0, [], 0, '2.0000', '0.5000');

    expect($totals->daysByStatus)->toBe($keys)
        ->and([$totals->leavePaidQuantity, $totals->leaveUnpaidQuantity])->toBe(['2.0000', '0.5000']);

    // An existing seven-argument construction still compiles and equals the same totals with the zero defaults.
    $without = new AttendanceTotals($keys, 2400, 60, 5, 0, [], 0);

    expect($without)->toEqual(new AttendanceTotals($keys, 2400, 60, 5, 0, [], 0, '0.0000', '0.0000'))
        ->and([$without->leavePaidQuantity, $without->leaveUnpaidQuantity])->toBe(['0.0000', '0.0000']);

    $four = ['present' => 1, 'late' => 0, 'half_day' => 0, 'absent' => 1];

    expect(fn () => new AttendanceTotals($four, 0, 0, 0, 0, [], 0))->toThrow(InvalidArgumentException::class);

    foreach (['1', '1.5', '1.50000', '-0.5000', '01.0000', ''] as $bad) {
        expect(fn () => new AttendanceTotals($keys, 0, 0, 0, 0, [], 0, $bad, '0.0000'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => new AttendanceTotals($keys, 0, 0, 0, 0, [], 0, '0.0000', $bad))->toThrow(InvalidArgumentException::class);
    }
});

it('answers nothing from the default: no days, five zero keys, two zero sums, ready, no-op lock and unlock (AC-43)', function () {
    $none = new NoPayrollAttendance;
    $id = '01JABCDEFGHJKMNPQRSTVWXYZ0';

    $totals = $none->totals($id, '2026-12-01', '2026-12-31');
    $readiness = $none->readiness([$id], '2026-12-01', '2026-12-31');
    $lock = $none->lock([$id], '2026-12-01', '2026-12-31', 'REF-1', $id);

    expect($none->days($id, '2026-12-01', '2026-12-31'))->toBe([])
        ->and($totals->daysByStatus)->toBe(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0])
        ->and([$totals->leavePaidQuantity, $totals->leaveUnpaidQuantity])->toBe(['0.0000', '0.0000'])
        ->and($readiness->ready)->toBeTrue()
        ->and([$lock->locked, $lock->unchanged])->toBe([0, 0])
        ->and($none->unlock('REF-1', $id))->toBe(0)
        ->and(AttendanceTotals::none())->toEqual($totals);
});
