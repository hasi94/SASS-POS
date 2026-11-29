<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RebuildAttendanceDays;

use ArrayObject;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 17 - RebuildAttendanceDays (AC-58, AC-61, AC-62, AC-65, D-22,
| D-48; worked example W27)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-03-10 03:00Z, so the cutoff of the absent
| rows, the UTC date minus two days, is Sunday 2026-03-08.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('writes an absent row for each rostered date over in every timezone, and for no other (W27, AC-58)', function () {
    $w = World::make();
    $shift = AttendanceSeed::shift('S1');

    // Monday to Friday from Monday 2026-03-02; no punch at all.
    AttendanceSeed::assignment($w['employee'], $shift, ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);

    $result = World::rebuild('2026-03-01', '2026-03-10', $w['rebuilder'], ['employee_id' => $w['employee']]);
    $days = World::days($w['employee']);

    // 03-01 is before effective_from, 03-07 and 03-08 are rest days, 03-09 and 03-10 are after the cutoff 03-08.
    expect(array_keys($days))->toBe(['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06'])
        ->and(array_values(array_unique(array_column($days, 'status'))))->toBe(['absent'])
        ->and(array_values(array_unique(array_column($days, 'shift_id'))))->toBe([$shift])
        ->and(array_sum(array_column($days, 'worked_minutes')))->toBe(0)
        ->and([$result->employees, $result->daysWritten, $result->daysLockedSkipped])->toBe([1, 5, 0]);
});

it('skips a date one day inside the cutoff, and writes one on it (AC-58)', function () {
    $w = World::make();

    AttendanceSeed::assignment($w['employee'], AttendanceSeed::shift('S1'), ['effective_from' => '2026-03-06']);

    World::rebuild('2026-03-06', '2026-03-10', $w['rebuilder'], ['employee_id' => $w['employee']]);

    // The cutoff is 2026-03-08: that date is written, the next two are not.
    expect(array_keys(World::days($w['employee'])))->toBe(['2026-03-06', '2026-03-07', '2026-03-08']);
});

it('writes no row for a rest day with no punch, and a row for an unrostered day with punches on the default thresholds (AC-58)', function () {
    $w = World::make();

    World::session($w['employee'], $w['branch'], '2026-03-07', '09:00', '17:00');

    World::rebuild('2026-03-05', '2026-03-08', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(array_keys(World::days($w['employee'])))->toBe(['2026-03-07'])
        ->and(World::days($w['employee'])['2026-03-07'])->toMatchArray(['shift_id' => null, 'worked_minutes' => 480, 'status' => 'present', 'late_minutes' => 0]);
});

it('is idempotent: a second run changes no value but recalculated_at and writes no overtime change (AC-61)', function () {
    $w = World::make();

    AttendanceSeed::assignment($w['employee'], AttendanceSeed::shift('S1'), ['effective_from' => '2026-03-01']);
    World::session($w['employee'], $w['branch'], '2026-03-02', '09:00', '19:00');
    World::session($w['employee'], $w['branch'], '2026-03-03', '09:30', '17:00');

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    $first = World::days($w['employee']);
    $overtime = AttendanceSeed::snapshot('overtime_records');
    $audit = HrSeed::audit();

    AttendanceSeed::fixClock('2026-03-10 03:01:00.000');

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    $second = World::days($w['employee']);

    expect(array_keys($second))->toBe(array_keys($first))
        ->and(array_map(World::figures(...), $second))->toBe(array_map(World::figures(...), $first))
        ->and($second['2026-03-02']['recalculated_at'])->toBe('2026-03-10 03:01:00.000')
        ->and($first['2026-03-02']['recalculated_at'])->toBe(World::NOW)
        ->and(array_column($first, 'id'))->toBe(array_column($second, 'id'))
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime)
        ->and(HrSeed::audit())->toBe($audit)
        ->and($first['2026-03-02']['overtime_minutes'])->toBe(120);
});

it('recomputes an unlocked day after a shift\'s thresholds change and leaves a locked day alone, counting it (AC-61, AC-13)', function () {
    $w = World::make();
    $shift = AttendanceSeed::shift('S1');

    AttendanceSeed::assignment($w['employee'], $shift, ['effective_from' => '2026-03-01']);
    World::session($w['employee'], $w['branch'], '2026-03-02', '09:00', '15:00');
    World::session($w['employee'], $w['branch'], '2026-03-03', '09:00', '15:00');

    World::rebuild('2026-03-02', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $days = World::days($w['employee']);

    expect($days['2026-03-02']['status'])->toBe('half_day')->and($days['2026-03-03']['status'])->toBe('half_day');

    AttendanceSeed::connection()->table('attendance_days')->where('id', $days['2026-03-03']['id'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    // Six hours is now a full day.
    AttendanceSeed::connection()->table('shifts')->where('id', $shift)->update(['half_day_hours' => '3.0000', 'full_day_hours' => '6.0000']);

    $locked = AttendanceSeed::row('attendance_days', $days['2026-03-03']['id']);
    $result = World::rebuild('2026-03-02', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(World::days($w['employee'])['2026-03-02']['status'])->toBe('present')
        ->and(AttendanceSeed::row('attendance_days', $days['2026-03-03']['id']))->toBe($locked)
        ->and([$result->daysWritten, $result->daysLockedSkipped])->toBe([1, 1]);
});

it('keeps a date whose punches were all voided as a row of zero figures, and deletes no row (AC-58, D-49)', function () {
    $w = World::make();
    $punches = World::session($w['employee'], $w['branch'], '2026-03-02', '09:00', '17:00');

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['manager'], '2026-03-02', ['status' => 'approved']);
    AttendanceSeed::void($punches['in'], $correction, $w['manager']);
    AttendanceSeed::void($punches['out'], $correction, $w['manager']);

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(World::days($w['employee'])['2026-03-02'])->toMatchArray(['worked_minutes' => 0, 'first_in' => null, 'last_out' => null, 'status' => 'absent']);
});

it('reproduces a deleted day from the punches alone (AC-62)', function () {
    $w = World::make();

    AttendanceSeed::assignment($w['employee'], AttendanceSeed::shift('S1'), ['effective_from' => '2026-03-01']);
    World::session($w['employee'], $w['branch'], '2026-03-02', '09:20', '17:00');

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $original = World::days($w['employee'])['2026-03-02'];

    AttendanceSeed::connection()->table('attendance_days')->where('id', $original['id'])->delete();

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(World::figures(World::days($w['employee'])['2026-03-02']))->toBe(World::figures($original))
        ->and($original['late_minutes'])->toBe(20);
});

it('reopens an approved overtime record whose minutes change, with the rebuild\'s actor on the audit row (AC-65, D-48)', function () {
    $w = World::make();
    $shift = AttendanceSeed::shift('S1');

    AttendanceSeed::assignment($w['employee'], $shift, ['effective_from' => '2026-03-01']);
    World::session($w['employee'], $w['branch'], '2026-03-02', '09:00', '19:00');

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $record = World::overtime($w['employee'], '2026-03-02');

    expect($record)->toMatchArray(['status' => 'pending', 'minutes' => 120, 'rate_multiplier' => '1.5000', 'branch_id' => $w['branch']]);

    World::approveOvertime((string) $record['id'], $w['branch'], $w['manager']);
    AttendanceSeed::connection()->table('shifts')->where('id', $shift)->update(['overtime_after_minutes' => 540]);

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(World::overtime($w['employee'], '2026-03-02'))->toMatchArray(['status' => 'pending', 'minutes' => 60, 'approved_by' => null, 'approved_at' => null]);

    $audit = array_values(array_filter(HrSeed::audit(), static fn (array $row): bool => $row['action'] === 'overtime_reopened'));

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['actor_id'])->toBe($w['rebuilder'])
        ->and($audit[0]['subject_id'])->toBe($record['id']);
});

it('walks the employees with a punch or an assignment in the range when none is named, in id order (AC-61)', function () {
    $w = World::make();
    $assigned = AttendanceSeed::employee('assigned');
    $punched = AttendanceSeed::employee('punched');
    $idle = AttendanceSeed::employee('idle');

    AttendanceSeed::assignment($assigned, AttendanceSeed::shift('S1'), ['effective_from' => '2026-03-02', 'effective_to' => '2026-03-02']);
    World::session($punched, $w['branch'], '2026-03-03', '09:00', '17:00');
    // Outside the range: an assignment that ended before it, and a punch after it.
    AttendanceSeed::assignment($idle, AttendanceSeed::shift('S2'), ['effective_from' => '2026-01-01', 'effective_to' => '2026-02-28']);
    World::session($idle, $w['branch'], '2026-03-06', '09:00', '17:00');

    $result = World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder']);

    expect($result->employees)->toBe(2)
        ->and(array_keys(World::days($assigned)))->toBe(['2026-03-02'])
        ->and(array_keys(World::days($punched)))->toBe(['2026-03-03'])
        ->and(World::days($idle))->toBe([]);
});

it('accepts one employee or a list of at most 500, and refuses the rest (AC-61, D-32)', function (array $extra, HrRefusal $reason, ?string $field) {
    $w = World::make();

    $ghost = strtoupper((string) Str::ulid());
    $resolve = static function (mixed $value) use (&$resolve, $w, $ghost): mixed {
        return match (true) {
            $value === '{employee}' => $w['employee'],
            $value === '{ghost}' => $ghost,
            $value === '{many}' => array_fill(0, 501, $w['employee']),
            is_array($value) => array_map($resolve, $value),
            default => $value,
        };
    };
    $extra = $resolve($extra);

    $before = AttendanceSeed::count('attendance_days');
    $refused = HrRefusals::expect($reason, fn () => World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder'], $extra));

    expect($refused->field)->toBe($field)
        ->and(AttendanceSeed::count('attendance_days'))->toBe($before);
})->with([
    'both a single employee and a list' => [['employee_id' => '{employee}', 'employee_ids' => ['{employee}']], HrRefusal::Validation, 'employee_ids'],
    'an unknown employee' => [['employee_id' => '{ghost}'], HrRefusal::NotFound, 'employee_id'],
    'an unknown employee in a list' => [['employee_ids' => ['{ghost}']], HrRefusal::NotFound, 'employee_ids'],
    'an employee that is no ULID' => [['employee_id' => 'nope'], HrRefusal::Validation, 'employee_id'],
    'an empty list' => [['employee_ids' => []], HrRefusal::Validation, 'employee_ids'],
    'a list that is not a list' => [['employee_ids' => 'x'], HrRefusal::Validation, 'employee_ids'],
    'a list of 501' => [['employee_ids' => '{many}'], HrRefusal::RangeInvalid, 'employee_ids'],
    'an unknown field' => [['everyone' => true], HrRefusal::Validation, null],
]);

it('accepts exactly 500 employees in a list (D-32)', function () {
    $w = World::make();

    $result = World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder'], ['employee_ids' => array_fill(0, 500, $w['employee'])]);

    expect($result->employees)->toBe(1);
});

it('refuses a range that is missing, unreal, reversed or longer than 366 days (AC-61, AC-75)', function () {
    $w = World::make();
    $run = fn (array $fields) => fn () => app(RebuildAttendanceDaysHandler::class)->handle(
        new RebuildAttendanceDays($fields, $w['rebuilder']),
    );

    HrRefusals::expect(HrRefusal::Validation, $run(['to' => '2026-03-04']));
    HrRefusals::expect(HrRefusal::Validation, $run(['from' => '2026-03-02']));
    HrRefusals::expect(HrRefusal::Validation, $run(['from' => '2026-02-30', 'to' => '2026-03-04']));
    HrRefusals::expect(HrRefusal::DateOrder, $run(['from' => '2026-03-05', 'to' => '2026-03-04']));
    HrRefusals::expect(HrRefusal::RangeInvalid, $run(['from' => '2026-01-01', 'to' => '2027-01-02']));

    // 366 days is accepted.
    expect($run(['from' => '2026-01-01', 'to' => '2027-01-01'])())->toHaveProperty('employees');
});

it('opens one transaction per employee, locking the employee first and the employee\'s days next (Ruling 4)', function () {
    $w = World::make();

    World::session($w['employee'], $w['branch'], '2026-03-02', '09:00', '17:00');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $w['employee']])));

    $ids = [$w['employee'], $w['rebuilder']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::FOR_UPDATE);

    $punchReads = array_values(array_filter($inside, static fn (string $sql): bool => str_contains($sql, '"attendance_records"') && str_starts_with($sql, 'select')));

    expect($punchReads)->not->toBe([])
        ->and(array_values(array_filter($punchReads, static fn (string $sql): bool => ! str_contains($sql, LockMarkingGrammar::SHARED))))->toBe([]);
});

it('commits each employee on their own: a failure on the second leaves the first rebuilt (Ruling 4)', function () {
    $w = World::make();
    $second = AttendanceSeed::employee('second');
    $ordered = [$w['employee'], $second];
    sort($ordered, SORT_STRING);

    foreach ($ordered as $employee) {
        World::session($employee, $w['branch'], '2026-03-02', '09:00', '17:00');
    }

    // A handle shared by every gateway the container builds: the second day row ever inserted fails after it was written.
    $inserts = new ArrayObject(['count' => 0]);

    app()->bind(DayRows::class, fn () => new class(app(TenantConnection::class), $inserts) extends DayRows
    {
        /** @param  ArrayObject<string, int>  $inserts */
        public function __construct(TenantConnection $tenant, private readonly ArrayObject $inserts)
        {
            parent::__construct($tenant);
        }

        public function insert(array $row): void
        {
            parent::insert($row);

            $this->inserts['count'] = $this->inserts['count'] + 1;

            if ($this->inserts['count'] === 2) {
                throw new RuntimeException('forced failure on the second employee');
            }
        }
    });

    expect(fn () => World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_ids' => $ordered]))->toThrow(RuntimeException::class);

    expect(array_keys(World::days($ordered[0])))->toBe(['2026-03-02'])
        ->and(World::days($ordered[1]))->toBe([]);
});

it('refuses a caller without the recalculate key before any read (AC-11)', function () {
    $w = World::make();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rebuild('2026-03-02', '2026-03-04', $w['viewer']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rebuild('2026-03-02', '2026-03-04', null));
});
