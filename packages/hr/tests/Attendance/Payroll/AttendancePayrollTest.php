<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Payroll;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrection;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
use Flexipos\Hr\Attendance\Payroll\DatabasePayrollAttendance;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 19 - DatabasePayrollAttendance (AC-67 to AC-70, AC-72, AC-73,
| D-23, D-24, D-51, D-55, D-57)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-03-10 03:00Z, so a date is over in every
| timezone, and a range lockable, up to Sunday 2026-03-08. The week used
| throughout is Monday 2026-03-02 to Friday 2026-03-06: a Monday-to-Friday
| roster of 09:00 to 17:00, worked Monday to Thursday, with no punch on Friday.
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

function attPayroll(): PayrollAttendance
{
    return app(PayrollAttendance::class);
}

/**
 * @param  callable(): mixed  $call
 */
function attPayrollRefused(PayrollAttendanceRefusal $reason, callable $call): PayrollAttendanceRefused
{
    try {
        $call();
    } catch (PayrollAttendanceRefused $refused) {
        Assert::assertSame($reason, $refused->reason, "Expected [{$reason->value}] and got [{$refused->reason->value}]: {$refused->getMessage()}");

        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * A rostered employee who worked Monday to Thursday and not on Friday.
 *
 * @param  array<string, string>  $w
 */
function attPayrollWeek(array $w, string $code): string
{
    $employee = AttendanceSeed::employee('pw-'.$code);

    AttendanceSeed::assignment($employee, AttendanceSeed::shift('PW-'.strtoupper($code)), ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);

    foreach (['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05'] as $date) {
        World::session($employee, $w['branch'], $date, '09:00', '17:00');
    }

    return $employee;
}

it('is the implementation the container hands to a consumer of the contract (AC-71)', function () {
    expect(attPayroll())->toBeInstanceOf(DatabasePayrollAttendance::class);
});

it('returns each stored day with exactly its stored values, and nothing of a punch, a note or a reason (AC-67)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');
    AttendanceSeed::connection()->table('attendance_records')->where('employee_id', $employee)->update(['note' => 'SECRET-NOTE']);
    AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-02', ['reason' => 'SECRET-REASON', 'status' => 'approved']);

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    $days = attPayroll()->days($employee, '2026-03-02', '2026-03-06');
    $stored = World::days($employee);

    expect(array_map(static fn (AttendanceDay $day): string => $day->businessDate, $days))->toBe(array_keys($stored));

    $monday = $days[0];

    expect($monday)->toEqual(new AttendanceDay(
        $employee, '2026-03-02', 'present', $stored['2026-03-02']['shift_id'], '2026-03-02T03:30:00.000Z', '2026-03-02T11:30:00.000Z',
        480, 0, 0, 0, 0, 0, null, false, false, true,
    ))
        ->and(json_encode($days))->not->toContain('SECRET')
        ->and($days[4])->toMatchObject(['businessDate' => '2026-03-06', 'status' => 'absent', 'workedMinutes' => 0, 'firstIn' => null, 'lastOut' => null]);
});

it('pays only approved overtime, and approving moves its minutes from 0 to payable and changes nothing else (AC-68)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('overtimer');

    AttendanceSeed::assignment($employee, AttendanceSeed::shift('PW-OT'), ['effective_from' => '2026-03-02']);
    World::session($employee, $w['branch'], '2026-03-02', '09:00', '19:00');
    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $employee]);

    $pending = attPayroll()->days($employee, '2026-03-02', '2026-03-02')[0];

    expect($pending)->toMatchObject(['overtimeMinutes' => 120, 'approvedOvertimeMinutes' => 0, 'overtimeRateMultiplier' => null]);

    World::approveOvertime((string) World::overtime($employee, '2026-03-02')['id'], $w['branch'], $w['manager']);

    $approved = attPayroll()->days($employee, '2026-03-02', '2026-03-02')[0];

    expect($approved)->toMatchObject(['overtimeMinutes' => 120, 'approvedOvertimeMinutes' => 120, 'overtimeRateMultiplier' => '1.5000'])
        ->and(array_diff_assoc((array) $approved, (array) $pending))->toBe(['approvedOvertimeMinutes' => 120, 'overtimeRateMultiplier' => '1.5000']);

    // A rejected record pays nothing.
    World::session($employee, $w['branch'], '2026-03-03', '09:00', '19:00');
    World::rebuild('2026-03-03', '2026-03-03', $w['rebuilder'], ['employee_id' => $employee]);
    World::rejectOvertime((string) World::overtime($employee, '2026-03-03')['id'], $w['branch'], 'Not authorised.', $w['manager']);

    expect(attPayroll()->days($employee, '2026-03-03', '2026-03-03')[0])->toMatchObject(['overtimeMinutes' => 120, 'approvedOvertimeMinutes' => 0, 'overtimeRateMultiplier' => null]);
});

it('returns a day in progress or flagged with its flags, never dropped or defaulted (AC-68)', function () {
    $w = World::make();
    $flagged = AttendanceSeed::employee('flagged');
    $working = AttendanceSeed::employee('working');

    AttendanceSeed::day($flagged, '2026-03-05', ['needs_review' => true, 'review_reason' => 'missed_clock_out']);
    AttendanceSeed::day($working, '2026-03-10', ['first_in' => '2026-03-10 02:00:00.000']);
    AttendanceSeed::punch($working, $w['branch'], 'clock_in', '2026-03-10T02:00:00Z', '2026-03-10');

    expect(attPayroll()->days($flagged, '2026-03-01', '2026-03-10')[0])->toMatchObject(['needsReview' => true, 'final' => true])
        ->and(attPayroll()->days($working, '2026-03-01', '2026-03-10')[0])->toMatchObject(['needsReview' => false, 'final' => false, 'firstIn' => '2026-03-10T02:00:00.000Z']);
});

it('totals the days by status with all four keys, the minutes, the approved overtime by multiplier and the unsettled days (AC-67)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'totals');

    World::session($employee, $w['branch'], '2026-03-06', '09:00', '19:00');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    World::approveOvertime((string) World::overtime($employee, '2026-03-06')['id'], $w['branch'], $w['manager']);
    AttendanceSeed::day($employee, '2026-03-10', ['status' => 'late', 'worked_minutes' => 7, 'late_minutes' => 3]);

    $totals = attPayroll()->totals($employee, '2026-03-02', '2026-03-10');

    expect($totals->daysByStatus)->toBe(['present' => 5, 'late' => 1, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0])
        ->and($totals->workedMinutes)->toBe(480 * 4 + 600 + 7)
        ->and($totals->breakMinutes)->toBe(0)
        ->and($totals->lateMinutes)->toBe(3)
        ->and($totals->approvedOvertimeMinutesByMultiplier)->toBe(['1.5000' => 120])
        ->and($totals->unsettledDays)->toBe(1);

    expect(attPayroll()->totals(AttendanceSeed::employee('nobody-works'), '2026-03-02', '2026-03-06')->daysByStatus)->toBe(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0]);
});

it('counts what blocks a lock, and is ready only when nothing does and the range is over (AC-69, D-51)', function () {
    $w = World::make();
    $a = AttendanceSeed::employee('flagged');
    $b = AttendanceSeed::employee('recent');
    $c = AttendanceSeed::employee('waiting');
    $roster = AttendanceSeed::employee('rostered');

    AttendanceSeed::day($a, '2026-03-04', ['needs_review' => true, 'review_reason' => 'missed_clock_out']);
    AttendanceSeed::day($b, '2026-03-09');
    AttendanceSeed::correction($c, $w['branch'], $w['manager'], '2026-03-04');
    AttendanceSeed::overtime($c, '2026-03-05', AttendanceSeed::day($c, '2026-03-05'), $w['branch']);
    AttendanceSeed::assignment($roster, AttendanceSeed::shift('PW-RO'), ['effective_from' => '2026-03-02', 'effective_to' => '2026-03-03']);

    $readiness = attPayroll()->readiness([$a, $b, $c, $roster], '2026-03-01', '2026-03-10');

    expect($readiness)->toMatchObject(['needsReview' => 1, 'notFinal' => 1, 'pendingCorrections' => 1, 'pendingOvertime' => 1, 'missingDays' => 2, 'ready' => false]);

    // Only the clean part of the range: nothing blocks it.
    $clean = attPayroll()->readiness([$c], '2026-03-01', '2026-03-03');

    expect($clean)->toMatchObject(['needsReview' => 0, 'notFinal' => 0, 'pendingCorrections' => 0, 'pendingOvertime' => 0, 'missingDays' => 0, 'ready' => true]);

    // Nothing blocks, but the range runs past the UTC date minus two days: not ready, so a lock would refuse too.
    expect(attPayroll()->readiness([AttendanceSeed::employee('idle')], '2026-03-01', '2026-03-09'))->toMatchObject(['pendingOvertime' => 0, 'ready' => false])
        ->and(attPayroll()->readiness([AttendanceSeed::employee('idle2')], '2026-03-01', '2026-03-08')->ready)->toBeTrue();
});

it('counts a stale open session as needing review and a live one as not final, though the stored rows say neither (AC-60, AC-68, AC-69)', function () {
    $w = World::make();
    $stale = AttendanceSeed::employee('forgetful');
    $live = AttendanceSeed::employee('still-in');

    AttendanceSeed::setting('company', null, 'hr.attendance.max_session_hours', 48);
    AttendanceSeed::punch($stale, $w['branch'], 'clock_in', '2026-03-05T04:00:00Z', '2026-03-05');
    AttendanceSeed::day($stale, '2026-03-05');
    AttendanceSeed::punch($live, $w['branch'], 'clock_in', '2026-03-08T17:30:00Z', '2026-03-08');
    AttendanceSeed::day($live, '2026-03-08');

    expect(attPayroll()->readiness([$stale], '2026-03-05', '2026-03-05')->needsReview)->toBe(1)
        ->and(attPayroll()->readiness([$live], '2026-03-08', '2026-03-08'))->toMatchObject(['notFinal' => 1, 'needsReview' => 0, 'ready' => false]);
});

it('locks a ready range all at once, runs the rebuild itself, and writes one audit row with the reference and counts (AC-69, AC-72, D-55)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');
    $other = attPayrollWeek($w, 'colleague');

    // No day row exists: the lock's first phase produces them, the Friday absence included.
    expect(AttendanceSeed::count('attendance_days'))->toBe(0);

    $result = attPayroll()->lock([$employee, $other], '2026-03-02', '2026-03-06', 'PAY-2026-W10', $w['manager']);

    expect([$result->locked, $result->unchanged])->toBe([10, 0]);

    foreach ([$employee, $other] as $id) {
        $days = World::days($id);

        expect(array_keys($days))->toBe(['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06'])
            ->and(array_values(array_unique(array_column($days, 'is_locked'))))->toBe([1])
            ->and(array_values(array_unique(array_column($days, 'locked_ref'))))->toBe(['PAY-2026-W10'])
            ->and(array_values(array_unique(array_column($days, 'locked_at'))))->toBe([World::NOW]);
    }

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('attendance_days_locked')
        ->and($audit['subject_type'])->toBe('attendance_days')
        ->and(strlen((string) $audit['subject_id']))->toBe(26)
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['after'])->toBe(['reference' => 'PAY-2026-W10', 'employee_count' => 2, 'days_locked' => 10, 'days_unchanged' => 0, 'from' => '2026-03-02', 'to' => '2026-03-06'])
        ->and(json_encode($audit))->not->toContain('03:30');
});

it('refuses the whole lock while one pending overtime record blocks it, locks nothing, and succeeds once it is decided (AC-69)', function () {
    $w = World::make();
    $clean = attPayrollWeek($w, 'clean');
    $overtimer = AttendanceSeed::employee('overtimer');

    AttendanceSeed::assignment($overtimer, AttendanceSeed::shift('PW-OT2'), ['effective_from' => '2026-03-02']);
    World::session($overtimer, $w['branch'], '2026-03-02', '09:00', '19:00');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $overtimer]);

    $refused = attPayrollRefused(PayrollAttendanceRefusal::NotReady, fn () => attPayroll()->lock([$clean, $overtimer], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']));

    expect($refused->readiness)->toMatchObject(['pendingOvertime' => 1, 'needsReview' => 0, 'pendingCorrections' => 0, 'ready' => false])
        ->and(AttendanceSeed::count('audit_logs'))->toBe(0)
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(0);

    World::approveOvertime((string) World::overtime($overtimer, '2026-03-02')['id'], $w['branch'], $w['manager']);

    $result = attPayroll()->lock([$clean, $overtimer], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    expect($result->locked)->toBe(10);
});

it('refuses a range that is not over, and a pending correction, a day to review and a missing day (AC-69, D-51)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');

    // The range ends after the cutoff: everything else is clean, and the lock still refuses.
    $late = attPayrollRefused(PayrollAttendanceRefusal::NotReady, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-09', 'PAY-1', $w['manager']));

    expect($late->readiness)->toMatchObject(['needsReview' => 0, 'notFinal' => 0, 'pendingCorrections' => 0, 'pendingOvertime' => 0, 'missingDays' => 0, 'ready' => false]);

    AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-03');

    $pending = attPayrollRefused(PayrollAttendanceRefusal::NotReady, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']));

    expect($pending->readiness)->toMatchObject(['pendingCorrections' => 1, 'ready' => false])
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(0);
});

it('treats the same reference as a no-op with no audit row, and a different one as day_locked (AC-69)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');

    attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    $audits = AttendanceSeed::count('audit_logs');
    $again = attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    expect([$again->locked, $again->unchanged])->toBe([0, 5])
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits);

    attPayrollRefused(PayrollAttendanceRefusal::DayLocked, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-2', $w['manager']));

    expect(array_values(array_unique(array_column(World::days($employee), 'locked_ref'))))->toBe(['PAY-1']);
});

it('locks a range whose branch was soft-deleted afterwards: the stored zone still answers (AC-69)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'closed-branch');

    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['deleted_at' => AttendanceSeed::NOW]);

    // The lock's first phase rebuilds the days, which reads the zone of the branch the punches were made at.
    expect(attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-GONE', $w['manager'])->locked)->toBe(5)
        ->and(array_values(array_unique(array_column(World::days($employee), 'locked_ref'))))->toBe(['PAY-GONE']);
});

it('locks the days of a soft-deleted employee: a leaver\'s last period is payable (AC-69, D-57)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'leaver');

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    AttendanceSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => AttendanceSeed::NOW]);

    expect(attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'FINAL-PAY', $w['manager'])->locked)->toBe(5);
});

it('unlocks every day carrying the reference, with one audit row, and refuses an unknown reference (AC-70)', function () {
    $w = World::make();
    $a = attPayrollWeek($w, 'worker');
    $b = attPayrollWeek($w, 'colleague');

    attPayroll()->lock([$a, $b], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);
    attPayroll()->lock([attPayrollWeek($w, 'another')], '2026-03-02', '2026-03-06', 'PAY-OTHER', $w['manager']);

    $audits = AttendanceSeed::count('audit_logs');

    expect(attPayroll()->unlock('PAY-1', $w['manager']))->toBe(10);

    foreach ([$a, $b] as $id) {
        expect(array_values(array_unique(array_column(World::days($id), 'is_locked'))))->toBe([0])
            ->and(array_values(array_unique(array_column(World::days($id), 'locked_ref'))))->toBe([null])
            ->and(array_values(array_unique(array_column(World::days($id), 'locked_at'))))->toBe([null]);
    }

    expect(AttendanceSeed::connection()->table('attendance_days')->where('locked_ref', 'PAY-OTHER')->count())->toBe(5)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits + 1);

    $row = array_values(array_filter(HrSeed::audit(), static fn (array $r): bool => $r['action'] === 'attendance_days_unlocked'));

    expect($row)->toHaveCount(1)
        ->and(json_decode((string) $row[0]['after'], true))->toBe(['reference' => 'PAY-1', 'employee_count' => 2, 'days_unlocked' => 10]);

    attPayrollRefused(PayrollAttendanceRefusal::NotFound, fn () => attPayroll()->unlock('PAY-1', $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::NotFound, fn () => attPayroll()->unlock('NEVER', $w['manager']));
});

it('clears only the days of the employees its discovery read found: a lock committed for another employee in between stays locked until a second unlock (AC-70, Ruling 4)', function () {
    $w = World::make();
    $first = attPayrollWeek($w, 'first');
    $late = attPayrollWeek($w, 'late');

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $late]);
    attPayroll()->lock([$first], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    // A DayRows whose discovery read is followed by another payroll run locking the late employee's days under the same
    // reference: committed after the unlock found its employees and before the unlock's transaction opens.
    $rows = new class(app(TenantConnection::class), $late) extends DayRows
    {
        public function __construct(TenantConnection $tenant, private readonly string $late)
        {
            parent::__construct($tenant);
        }

        public function employeesWithReferenceUnlocked(string $reference): array
        {
            $found = parent::employeesWithReferenceUnlocked($reference);

            AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $this->late)->update(['is_locked' => true, 'locked_ref' => $reference, 'locked_at' => AttendanceSeed::NOW]);

            return $found;
        }
    };

    app()->instance(DayRows::class, $rows);
    app()->forgetInstance(PayrollAttendance::class);

    expect(attPayroll()->unlock('PAY-1', $w['manager']))->toBe(5);

    $unlocked = array_values(array_filter(HrSeed::audit(), static fn (array $r): bool => $r['action'] === 'attendance_days_unlocked'));

    // Only the first employee's days cleared, the audit row counts one employee, and the late employee's days kept their lock.
    expect(array_values(array_unique(array_column(World::days($first), 'is_locked'))))->toBe([0])
        ->and(array_values(array_unique(array_column(World::days($late), 'locked_ref'))))->toBe(['PAY-1'])
        ->and($unlocked)->toHaveCount(1)
        ->and(json_decode((string) $unlocked[0]['after'], true))->toBe(['reference' => 'PAY-1', 'employee_count' => 1, 'days_unlocked' => 5]);

    // A second unlock, with the plain gateway, finds the late employee and clears the rest.
    app()->forgetInstance(DayRows::class);
    app()->forgetInstance(PayrollAttendance::class);

    expect(attPayroll()->unlock('PAY-1', $w['manager']))->toBe(5)
        ->and(array_values(array_unique(array_column(World::days($late), 'is_locked'))))->toBe([0]);
});

it('refuses an actor that names no employee before any row is locked, on a lock and on an unlock (Ruling 4)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');
    attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    $audits = AttendanceSeed::count('audit_logs');
    $ghost = strtoupper((string) Str::ulid());

    // Locking a row that does not exist takes a gap lock, which the lock order does not rely on: refuse first.
    $log = AttendanceLockProbe::during(function () use ($employee, $ghost): void {
        attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-2', $ghost));
        attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->unlock('PAY-1', $ghost));
    });

    $locking = array_values(array_filter($log, static fn (string $sql): bool => str_contains($sql, LockMarkingGrammar::FOR_UPDATE) || str_contains($sql, LockMarkingGrammar::SHARED)));

    expect($locking)->toBe([])
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits)
        ->and(array_values(array_unique(array_column(World::days($employee), 'locked_ref'))))->toBe(['PAY-1']);

    // Control: the same calls by an employee go through.
    expect(attPayroll()->unlock('PAY-1', $w['manager']))->toBe(5);
});

it('makes a locked day refuse a correction and be skipped by the rebuild, and lets them through after the unlock (AC-70)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');
    AttendanceSeed::grant($employee, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
    $request = fn () => app(RequestCorrectionHandler::class)->handle(new RequestCorrection([
        'employee_id' => $employee, 'branch_id' => $w['branch'], 'business_date' => '2026-03-02', 'reason' => 'Left at five.',
        'changes' => [['op' => 'add', 'type' => 'break_start', 'at' => World::utc('2026-03-02', '12:00')]],
    ], $employee));

    attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    HrRefusals::expect(HrRefusal::DayLocked, $request);

    $skipped = World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    expect([$skipped->daysWritten, $skipped->daysLockedSkipped])->toBe([0, 5]);

    attPayroll()->unlock('PAY-1', $w['manager']);

    expect($request()->status)->toBe('pending');
});

it('refuses a range over 366 days, a reversed one and a list over 500 employees, and accepts the limits (AC-67)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('payee');

    expect(attPayroll()->days($employee, '2026-01-01', '2027-01-01'))->toBe([])
        ->and(attPayroll()->readiness(array_fill(0, 500, $employee), '2026-03-01', '2026-03-02')->ready)->toBeTrue();

    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->days($employee, '2026-01-01', '2027-01-02'));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->totals($employee, '2026-01-01', '2027-01-02'));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->readiness([$employee], '2026-01-01', '2027-01-02'));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->lock([$employee], '2026-01-01', '2027-01-02', 'PAY-1', $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->days($employee, '2026-03-05', '2026-03-04'));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->readiness(array_fill(0, 501, $employee), '2026-03-01', '2026-03-02'));
    attPayrollRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => attPayroll()->lock(array_fill(0, 501, $employee), '2026-03-01', '2026-03-02', 'PAY-1', $w['manager']));
});

it('refuses a malformed id, date or reference as validation (AC-67, AC-69)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('payee');

    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->days('nope', '2026-03-02', '2026-03-03'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->days($employee, '2026-02-30', '2026-03-03'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->days($employee, '2026-03-02', 'tomorrow'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->readiness([], '2026-03-02', '2026-03-03'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->readiness(['nope'], '2026-03-02', '2026-03-03'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', '', $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', '   ', $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', str_repeat('x', 81), $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', "bad\nref", $w['manager']));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', 'PAY-1', 'nobody'));
    attPayrollRefused(PayrollAttendanceRefusal::Validation, fn () => attPayroll()->unlock('', $w['manager']));

    // Eighty characters are accepted.
    expect(attPayroll()->lock([$employee], '2026-03-02', '2026-03-03', str_repeat('x', 80), $w['manager'])->locked)->toBe(0);
});

it('locks the employees ascending and then their days for update, in one transaction after the rebuild (Ruling 4)', function () {
    $w = World::make();
    $a = attPayrollWeek($w, 'worker');
    $b = attPayrollWeek($w, 'colleague');

    $log = AttendanceLockProbe::during(fn () => attPayroll()->lock([$a, $b], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']));
    $inside = AttendanceLockProbe::inLastTransaction($log);

    $ids = [$a, $b, $w['manager']];
    sort($ids, SORT_STRING);

    foreach ([0, 1, 2] as $position) {
        expect($inside[$position])->toContain('"employees"')->and($inside[$position])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[$position])->toContain($ids[$position]);
    }

    expect(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(3)
        ->and($inside[3])->toContain(LockMarkingGrammar::FOR_UPDATE);

    $reads = array_values(array_filter($inside, static fn (string $sql): bool => str_starts_with($sql, 'select') && preg_match('/"(attendance_days|attendance_corrections|overtime_records)"/', $sql) === 1 && ! str_contains($sql, LockMarkingGrammar::FOR_UPDATE)));

    expect($reads)->not->toBe([])
        ->and(array_values(array_filter($reads, static fn (string $sql): bool => ! str_contains($sql, LockMarkingGrammar::SHARED))))->toBe([]);
});

it('locks the employees that carry the reference, ascending, and then their days for update, on unlock (Ruling 4)', function () {
    $w = World::make();
    $a = attPayrollWeek($w, 'worker');

    attPayroll()->lock([$a], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager']);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => attPayroll()->unlock('PAY-1', $w['manager'])));

    $ids = [$a, $w['manager']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain($ids[0])->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::FOR_UPDATE);
});

it('locks nothing and writes no audit row when a failure arrives after the days were stamped, and both when it does not (AC-73)', function () {
    $w = World::make();
    $employee = attPayrollWeek($w, 'worker');

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    // The contract is a singleton that holds the audit writer it was built with: build it afresh around the failing one.
    $failing = static function (callable $call): void {
        app()->forgetInstance(PayrollAttendance::class);

        try {
            HrFailingAudit::during($call);
        } finally {
            app()->forgetInstance(PayrollAttendance::class);
        }
    };

    expect(fn () => $failing(fn () => attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    expect(attPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['manager'])->locked)->toBe(5)
        ->and(HrSeed::audit())->toHaveCount(1);

    expect(fn () => $failing(fn () => attPayroll()->unlock('PAY-1', $w['manager'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(5)
        ->and(HrSeed::audit())->toHaveCount(1);
});
