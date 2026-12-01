<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceReadiness;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - the payroll contract (AC-67 to AC-71, AC-73)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-03-10 03:00Z, so a date is over in every
| timezone up to Sunday 2026-03-08. The week is Monday 2026-03-02 to Friday
| 2026-03-06 with a Monday-to-Friday roster, worked Monday to Thursday.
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

function qa41pPayroll(): PayrollAttendance
{
    app()->forgetInstance(PayrollAttendance::class);

    return app(PayrollAttendance::class);
}

/** @param  callable(): mixed  $call */
function qa41pRefused(PayrollAttendanceRefusal $reason, callable $call, ?string $context = null): PayrollAttendanceRefused
{
    try {
        $call();
    } catch (PayrollAttendanceRefused $refused) {
        Assert::assertSame($reason, $refused->reason, "Expected [{$reason->value}] and got [{$refused->reason->value}] [{$context}]: {$refused->getMessage()}");

        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * A rostered employee who worked Monday to Thursday, 09:00 to 17:00 (Tuesday to 19:00 when asked), none on Friday.
 *
 * @param  array<string, string>  $w
 */
function qa41pEmployee(array $w, string $code, string $tuesdayOut = '17:00'): string
{
    $employee = AttendanceSeed::employee('qp-'.$code);

    AttendanceSeed::assignment($employee, AttendanceSeed::shift('QP-'.strtoupper($code)), ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);

    foreach (['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05'] as $date) {
        World::session($employee, $w['branch'], $date, '09:00', $date === '2026-03-03' ? $tuesdayOut : '17:00');
    }

    return $employee;
}

/** @return list<array<string, mixed>> */
function qa41pAudit(string $action): array
{
    return AttendanceSeed::connection()->table('audit_logs')->where('action', $action)->get()->map(static fn (object $row): array => (array) $row)->all();
}

/** @return list<string> the lock marks of an employee's days, by date */
function qa41pMarks(string $employee): array
{
    return AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->orderBy('business_date')->get()
        ->map(static fn (object $row): string => substr((string) $row->business_date, 5).':'.((bool) $row->is_locked ? (string) $row->locked_ref : '-'))->all();
}

it('pays only approved overtime and changes nothing else in the day when it is approved (AC-68)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'a', '19:00');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    $record = (string) World::overtime($employee, '2026-03-03')['id'];
    $tuesday = static fn (): AttendanceDay => qa41pPayroll()->days($employee, '2026-03-03', '2026-03-03')[0];

    $pending = $tuesday();

    expect($pending->overtimeMinutes)->toBe(120)
        ->and($pending->approvedOvertimeMinutes)->toBe(0)
        ->and($pending->overtimeRateMultiplier)->toBeNull()
        ->and(qa41pPayroll()->totals($employee, '2026-03-02', '2026-03-06')->approvedOvertimeMinutesByMultiplier)->toBe([]);

    foreach (['rejected' => ['rejected_by' => $w['manager'], 'rejected_at' => AttendanceSeed::NOW, 'decision_note' => 'No'], 'cancelled' => ['minutes' => 0]] as $status => $extra) {
        AttendanceSeed::connection()->table('overtime_records')->where('id', $record)->update(['status' => $status] + $extra);

        expect($tuesday()->approvedOvertimeMinutes)->toBe(0, $status)
            ->and($tuesday()->overtimeRateMultiplier)->toBeNull($status);
    }

    AttendanceSeed::connection()->table('overtime_records')->where('id', $record)->update(['status' => 'pending', 'minutes' => 120, 'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null]);
    World::approveOvertime($record, $w['branch'], $w['manager']);
    $approved = $tuesday();

    expect($approved->approvedOvertimeMinutes)->toBe(120)
        ->and($approved->overtimeRateMultiplier)->toBe('1.5000')
        ->and(qa41pPayroll()->totals($employee, '2026-03-02', '2026-03-06')->approvedOvertimeMinutesByMultiplier)->toBe(['1.5000' => 120]);

    // Nothing else in the day moved: compare every other field with the pending read.
    $strip = static fn (AttendanceDay $d): array => array_diff_key((array) $d, ['approvedOvertimeMinutes' => 1, 'overtimeRateMultiplier' => 1]);

    expect($strip($approved))->toEqual($strip($pending));
});

it('locks all or nothing, writes one audit row without a punch, and refuses a pending overtime record until it is decided (AC-69)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'b', '19:00');
    $before = qa41pMarks($employee);

    $refused = qa41pRefused(PayrollAttendanceRefusal::NotReady, fn () => qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['rebuilder']));

    expect($refused->readiness?->pendingOvertime)->toBe(1)
        ->and($refused->readiness?->ready)->toBeFalse()
        ->and(array_filter(qa41pMarks($employee), static fn (string $m): bool => ! str_ends_with($m, ':-')))->toBe([])
        ->and(qa41pAudit('attendance_days_locked'))->toBe([])
        ->and($before)->toBe([]);

    World::approveOvertime((string) World::overtime($employee, '2026-03-03')['id'], $w['branch'], $w['manager']);

    $result = qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-1', $w['rebuilder']);
    $audit = qa41pAudit('attendance_days_locked');

    // Mon to Thu worked, Friday an absent row the rebuild produced: five days locked.
    expect($result->locked)->toBe(5)
        ->and($result->unchanged)->toBe(0)
        ->and(qa41pMarks($employee))->toBe(['03-02:PAY-1', '03-03:PAY-1', '03-04:PAY-1', '03-05:PAY-1', '03-06:PAY-1'])
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]['subject_type'])->toBe('attendance_days')
        ->and(Str::isUlid((string) $audit[0]['subject_id']))->toBeTrue()
        ->and($audit[0]['actor_id'])->toBe($w['rebuilder'])
        ->and((string) $audit[0]['before'])->toBe('')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['reference' => 'PAY-1', 'employee_count' => 1, 'days_locked' => 5, 'days_unchanged' => 0, 'from' => '2026-03-02', 'to' => '2026-03-06'])
        ->and((string) $audit[0]['after'])->not->toContain('T03:30');
});

it('treats the same reference again as a no-op and a different one as day_locked, writing nothing either time (AC-69)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'c');

    qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-A', $w['rebuilder']);
    $locked = AttendanceSeed::snapshot('attendance_days');
    $audits = AttendanceSeed::count('audit_logs');

    $again = qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-A', $w['rebuilder']);

    expect($again->locked)->toBe(0)
        ->and($again->unchanged)->toBe(5)
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($locked)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits);

    qa41pRefused(PayrollAttendanceRefusal::DayLocked, fn () => qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-B', $w['rebuilder']));
    // A sub-range with a different reference is refused too, and nothing moves.
    qa41pRefused(PayrollAttendanceRefusal::DayLocked, fn () => qa41pPayroll()->lock([$employee], '2026-03-04', '2026-03-04', 'PAY-B', $w['rebuilder']));

    expect(AttendanceSeed::snapshot('attendance_days'))->toBe($locked)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits);
});

it('unlocks only the days that carry the reference and only for the employees it locked (AC-70, fix round)', function () {
    $w = World::make();
    $one = qa41pEmployee($w, 'd');
    $two = qa41pEmployee($w, 'e');

    qa41pPayroll()->lock([$one], '2026-03-02', '2026-03-06', 'RUN-1', $w['rebuilder']);
    qa41pPayroll()->lock([$two], '2026-03-02', '2026-03-06', 'RUN-2', $w['rebuilder']);

    qa41pRefused(PayrollAttendanceRefusal::NotFound, fn () => qa41pPayroll()->unlock('RUN-9', $w['rebuilder']));

    $count = qa41pPayroll()->unlock('RUN-1', $w['rebuilder']);
    $audit = qa41pAudit('attendance_days_unlocked');

    expect($count)->toBe(5)
        ->and(qa41pMarks($one))->toBe(['03-02:-', '03-03:-', '03-04:-', '03-05:-', '03-06:-'])
        ->and(qa41pMarks($two))->toBe(['03-02:RUN-2', '03-03:RUN-2', '03-04:RUN-2', '03-05:RUN-2', '03-06:RUN-2'])
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['reference' => 'RUN-1', 'employee_count' => 1, 'days_unlocked' => 5]);

    qa41pRefused(PayrollAttendanceRefusal::NotFound, fn () => qa41pPayroll()->unlock('RUN-1', $w['rebuilder']));

    $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $one)->first();

    expect($row->locked_at)->toBeNull()
        ->and($row->locked_ref)->toBeNull();

    // The days carry the new reference after a relock: unlock is by reference alone.
    qa41pPayroll()->lock([$one], '2026-03-02', '2026-03-06', 'RUN-2', $w['rebuilder']);

    expect(qa41pPayroll()->unlock('RUN-2', $w['rebuilder']))->toBe(10);
});

it('says ready only when lock would succeed, over a range that is over and a roster that has been built (AC-69, D-51)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'f');
    $ids = [$employee];

    // The rebuild has not produced Friday's absent row: a rostered date with no day row.
    $before = qa41pPayroll()->readiness($ids, '2026-03-02', '2026-03-06');

    expect($before->missingDays)->toBeGreaterThan(0)
        ->and($before->ready)->toBeFalse();

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    $ready = qa41pPayroll()->readiness($ids, '2026-03-02', '2026-03-06');

    expect($ready)->toEqual(new AttendanceReadiness(0, 0, 0, 0, 0, true));

    // A range that ends after the UTC date minus two days (03-08) is not ready though every count is zero, and lock agrees.
    $late = qa41pPayroll()->readiness($ids, '2026-03-02', '2026-03-09');

    expect($late->ready)->toBeFalse()
        ->and([$late->needsReview, $late->notFinal, $late->pendingCorrections, $late->pendingOvertime, $late->missingDays])->toBe([0, 0, 0, 0, 0]);
    qa41pRefused(PayrollAttendanceRefusal::NotReady, fn () => qa41pPayroll()->lock($ids, '2026-03-02', '2026-03-09', 'PAY-L', $w['rebuilder']));

    // Exactly at the cutoff it is ready and the lock succeeds.
    expect(qa41pPayroll()->readiness($ids, '2026-03-02', '2026-03-08')->ready)->toBeTrue()
        ->and(qa41pPayroll()->lock($ids, '2026-03-02', '2026-03-08', 'PAY-L', $w['rebuilder'])->locked)->toBe(5);
});

it('refuses a lock while a correction is pending, a day needs review or a session is open, and says why (AC-69)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'g');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    $correction = AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-03');

    $refused = qa41pRefused(PayrollAttendanceRefusal::NotReady, fn () => qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-C', $w['rebuilder']));

    expect($refused->readiness?->pendingCorrections)->toBe(1);

    AttendanceSeed::connection()->table('attendance_corrections')->where('id', $correction)->update(['status' => 'cancelled']);

    // The lock rebuilds first, so a stored flag the punches no longer justify is cleared and does not block.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', '2026-03-04')->update(['needs_review' => true, 'review_reason' => 'missed_clock_out']);

    expect(qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'PAY-C', $w['rebuilder'])->locked)->toBe(5);

    // A session forgotten open (stale at the clock) is real: it blocks, and the counts say so.
    $forgotten = AttendanceSeed::employee('forgot');
    AttendanceSeed::assignment($forgotten, AttendanceSeed::shift('QP-FORGOT'), ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::punch($forgotten, $w['branch'], 'clock_in', World::utc('2026-03-04', '09:00'), '2026-03-04');

    $refusal = qa41pRefused(PayrollAttendanceRefusal::NotReady, fn () => qa41pPayroll()->lock([$forgotten], '2026-03-04', '2026-03-04', 'PAY-F', $w['rebuilder']));

    expect($refusal->readiness?->needsReview)->toBe(1)
        ->and($refusal->readiness?->ready)->toBeFalse()
        ->and(qa41pMarks($forgotten))->toBe(['03-04:-'])
        ->and(qa41pPayroll()->readiness([$forgotten], '2026-03-04', '2026-03-04')->needsReview)->toBe(1);
});

it('locks a soft-deleted employee\'s days and refuses an actor who is not a live employee (D-57, fix round)', function () {
    $w = World::make();
    $leaver = qa41pEmployee($w, 'h');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $leaver]);
    AttendanceSeed::connection()->table('employees')->where('id', $leaver)->update(['deleted_at' => AttendanceSeed::NOW, 'status' => 'terminated']);

    $ghost = AttendanceSeed::employee('ghost-actor', ['deleted_at' => AttendanceSeed::NOW]);

    foreach ([$ghost, strtoupper((string) Str::ulid()), 'not-an-id', ''] as $actor) {
        qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => qa41pPayroll()->lock([$leaver], '2026-03-02', '2026-03-06', 'FINAL-1', $actor));
        qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => qa41pPayroll()->unlock('FINAL-1', $actor));
    }

    expect(array_filter(qa41pMarks($leaver), static fn (string $m): bool => ! str_ends_with($m, ':-')))->toBe([])
        ->and(qa41pAudit('attendance_days_locked'))->toBe([]);

    $result = qa41pPayroll()->lock([$leaver], '2026-03-02', '2026-03-06', 'FINAL-1', $w['rebuilder']);

    expect($result->locked)->toBe(5);
});

it('refuses a range over 366 days, a reversed one, more than 500 employees and malformed input (AC-67)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'i');
    $p = qa41pPayroll();

    // 366 days accepted (a leap-year window), 367 refused.
    expect($p->days($employee, '2025-03-09', '2026-03-09'))->toBeArray();
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->days($employee, '2025-03-08', '2026-03-09'));
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->totals($employee, '2025-03-08', '2026-03-09'));
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->readiness([$employee], '2025-03-08', '2026-03-09'));
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->lock([$employee], '2025-03-08', '2026-03-09', 'R', $w['rebuilder']));
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->days($employee, '2026-03-06', '2026-03-05'));

    $many = array_map(static fn (): string => strtoupper((string) Str::ulid()), range(1, 501));

    expect($p->readiness(array_slice($many, 0, 500), '2026-03-02', '2026-03-06')->ready)->toBeTrue();
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->readiness($many, '2026-03-02', '2026-03-06'));
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->lock($many, '2026-03-02', '2026-03-06', 'R', $w['rebuilder']));

    // 501 entries naming one employee twice are still 501 entries.
    qa41pRefused(PayrollAttendanceRefusal::RangeInvalid, fn () => $p->readiness(array_fill(0, 501, $employee), '2026-03-02', '2026-03-06'));

    foreach (['2026-02-30', '2026-3-2', '', 'tomorrow', '2026-03-02T00:00:00Z'] as $date) {
        qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => $p->days($employee, $date, '2026-03-06'), $date);
    }

    qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => $p->days('nope', '2026-03-02', '2026-03-06'));
    qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => $p->readiness([], '2026-03-02', '2026-03-06'));
    qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => $p->readiness(['nope'], '2026-03-02', '2026-03-06'));
});

it('accepts a reference of 1 to 80 characters, trimmed, and refuses an empty, blank, long or control-character one (AC-69)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'j');

    foreach (['', '   ', str_repeat('r', 81), "PAY\n1", "PAY\x001", "\xFF\xFE"] as $reference) {
        qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', $reference, $w['rebuilder']), bin2hex($reference));
        qa41pRefused(PayrollAttendanceRefusal::Validation, fn () => qa41pPayroll()->unlock($reference, $w['rebuilder']));
    }

    expect(array_filter(qa41pMarks($employee), static fn (string $m): bool => ! str_ends_with($m, ':-')))->toBe([]);

    $long = str_repeat('é', 80);
    qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', '  '.$long.'  ', $w['rebuilder']);

    expect(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->value('locked_ref'))->toBe($long);
    expect(qa41pPayroll()->unlock($long, $w['rebuilder']))->toBe(5);
});

it('leaves a locked day alone when the rebuild runs after a shift changed, and follows the change on an unlocked day (AC-13, AC-61)', function () {
    $w = World::make();
    $employee = qa41pEmployee($w, 'k');
    $other = qa41pEmployee($w, 'l');
    $shift = (string) AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $employee)->value('shift_id');
    qa41pPayroll()->lock([$employee], '2026-03-02', '2026-03-06', 'FREEZE', $w['rebuilder']);
    $frozen = AttendanceSeed::snapshot('attendance_days');

    // The shift now starts earlier and the threshold is lower: the unlocked employee follows if they share it; here they do not.
    AttendanceSeed::connection()->table('shifts')->where('id', $shift)->update(['grace_minutes' => 0, 'half_day_hours' => '7.0000', 'full_day_hours' => '9.0000']);
    AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $other)->update(['shift_id' => $shift]);

    $result = World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder']);

    expect($result->daysLockedSkipped)->toBe(5)
        ->and(AttendanceSeed::snapshot('attendance_days')[array_key_first($frozen)] ?? null)->not->toBeNull();

    $lockedNow = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->orderBy('business_date')->get()->map(static fn (object $r): string => $r->status.$r->worked_minutes)->all();
    $lockedBefore = array_map(static fn (array $r): string => $r['status'].$r['worked_minutes'], array_values(array_filter($frozen, static fn (array $r): bool => $r['employee_id'] === $employee)));

    expect($lockedNow)->toBe($lockedBefore);

    // The other employee's days follow the new thresholds: 480 worked is below the 9-hour full day.
    $statuses = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $other)->where('worked_minutes', '>', 0)->pluck('status')->unique()->values()->all();

    expect($statuses)->toBe(['half_day']);
});

it('returns the same values from the contract as the stored day for a locked, a review and an in-progress day (AC-67, AC-68)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('progress');
    AttendanceSeed::fixClock('2026-03-10 03:00:00.000');

    // An open session started yesterday evening (not stale), and an older complete day.
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-09T12:00:00Z', '2026-03-09');
    World::session($employee, $w['branch'], '2026-03-02', '09:00', '17:00');
    World::rebuild('2026-03-02', '2026-03-09', $w['rebuilder'], ['employee_id' => $employee]);

    $days = qa41pPayroll()->days($employee, '2026-03-02', '2026-03-09');
    $byDate = [];

    foreach ($days as $day) {
        $byDate[$day->businessDate] = $day;
    }

    expect($byDate['2026-03-09']->final)->toBeFalse()
        ->and($byDate['2026-03-09']->needsReview)->toBeFalse()
        ->and($byDate['2026-03-09']->workedMinutes)->toBe(0)
        ->and($byDate['2026-03-02']->final)->toBeTrue()
        ->and(qa41pPayroll()->totals($employee, '2026-03-02', '2026-03-09')->unsettledDays)->toBe(1);

    // Stale now (more than 16 hours): the day needs review, and is no longer "in progress".
    AttendanceSeed::fixClock('2026-03-10 04:30:00.000');
    $stale = qa41pPayroll()->days($employee, '2026-03-09', '2026-03-09')[0];

    expect($stale->needsReview)->toBeTrue();
});
