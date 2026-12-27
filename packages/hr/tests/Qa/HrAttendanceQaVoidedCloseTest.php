<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrection;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrectionHandler;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatus;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrection;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA round 2 - a system close written at an offset instant (BUG-1 fix)
|--------------------------------------------------------------------------
|
| The session began at 2026-03-01T18:29:59.999Z (23:59:59.999 at the Colombo
| branch, business date the 1st). The unique key (employee, clock_out, instant)
| was already held by one or two voided system closes, so the next clock-in at
| 2026-03-02T11:00Z closes the session one or two milliseconds after it. These
| tests ask what the rest of the attendance code does with such a close:
| corrections of its own date and of the next date, the day figures, readiness,
| the payroll lock, the reads and a device event timed inside the gap.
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

const QA41V_START = '2026-03-01T18:29:59.999Z';

/**
 * The stale session, `$voided` voided system closes at its instant and the following milliseconds, then the clock-in that closes it.
 *
 * @return array<string, string>
 */
function qa41vWorld(int $voided = 1): array
{
    $w = World::make('2026-03-02 11:00:00.000');
    $w['requester'] = AttendanceSeed::employee('v-requester');
    $w['approver'] = AttendanceSeed::employee('v-approver');
    $w['viewer'] = AttendanceSeed::actor('v-viewer', [AttendancePermissions::ATTENDANCE_VIEW]);
    AttendanceSeed::grant($w['requester'], [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
    AttendanceSeed::grant($w['approver'], [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);

    $start = AttendanceSeed::ms(QA41V_START);
    $w['in'] = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', QA41V_START, '2026-03-01');

    for ($i = 0; $i < $voided; $i++) {
        $close = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_out', WallClock::formatIso($start + $i), '2026-03-01', ['source' => 'system', 'note' => 'missed_clock_out']);
        AttendanceSeed::void($close, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-01', ['status' => 'approved', 'decided_by' => $w['approver'], 'decided_at' => AttendanceSeed::NOW]), $w['approver']);
    }

    $w['next'] = World::self($w, 'clock_in')->recordId;
    $w['close'] = (string) AttendanceSeed::connection()->table('attendance_records')
        ->where('employee_id', $w['worker'])->where('source', 'system')->orderByDesc('punched_at')->value('id');

    return $w;
}

/**
 * @param  array<string, string>  $w
 * @param  list<array<string, string>>  $changes
 */
function qa41vRequest(array $w, string $date, array $changes): string
{
    return app(RequestCorrectionHandler::class)->handle(new RequestCorrection([
        'employee_id' => $w['worker'], 'branch_id' => $w['branch'], 'business_date' => $date, 'reason' => 'Fixing the forgotten clock-out.', 'changes' => $changes,
    ], $w['requester']))->id;
}

/** @param  array<string, string>  $w */
function qa41vApprove(array $w, string $id): void
{
    app(ApproveCorrectionHandler::class)->handle(new ApproveCorrection($id, $w['branch'], $w['approver']));
}

/**
 * @param  array<string, string>  $w
 * @return list<string> the effective punches of the worker as `type@instant`, in time order
 */
function qa41vEffective(array $w): array
{
    return AttendanceSeed::connection()->table('attendance_records as r')
        ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
        ->whereNull('v.record_id')->where('r.employee_id', $w['worker'])
        ->orderBy('r.punched_at')->get(['r.type', 'r.punched_at'])
        ->map(static fn (object $row): string => $row->type.'@'.substr((string) $row->punched_at, 5, 14))->all();
}

it('writes the close one millisecond after the session began, with zero worked minutes, flagged for review (BUG-1 fix, AC-36, AC-60)', function () {
    $w = qa41vWorld();
    $close = AttendanceSeed::row('attendance_records', $w['close']);
    $day = World::day($w['worker'], '2026-03-01');

    expect($close['punched_at'])->toBe('2026-03-01 18:30:00.000')
        ->and($close['source'])->toBe('system')
        ->and($close['note'])->toBe('missed_clock_out')
        ->and($close['business_date'])->toBe('2026-03-01')
        ->and($day['worked_minutes'])->toBe(0)
        ->and($day['status'])->toBe('absent')
        ->and($day['first_in'])->toBe('2026-03-01 18:29:59.999')
        ->and($day['last_out'])->toBe('2026-03-01 18:30:00.000')
        ->and($day['needs_review'])->toBeIn([1, true])
        ->and(World::day($w['worker'], '2026-03-02')['needs_review'])->toBeIn([0, false]);
});

it('judges a correction of the closed date by the neighbour rules: a break needs the close voided, a void alone is refused, a held instant is a duplicate (fix round, AC-48)', function () {
    $w = qa41vWorld();
    $before = World::punches($w['worker']);

    // Keeping the offset close: a break after it cannot be placed.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => qa41vRequest($w, '2026-03-01', [
        ['op' => 'add', 'type' => 'break_start', 'at' => '2026-03-01T21:00:00Z'], ['op' => 'add', 'type' => 'break_end', 'at' => '2026-03-01T21:30:00Z'],
    ]));

    // Voiding it and adding nothing would leave the session open ahead of the next date's clock-in.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => qa41vRequest($w, '2026-03-01', [['op' => 'void', 'record_id' => $w['close']]]));

    // The instants of the voided close and of the offset close are held, voided rows included.
    foreach (['2026-03-01T18:29:59.999Z', '2026-03-01T18:30:00.000Z'] as $held) {
        HrRefusals::expect(HrRefusal::DuplicatePunch, fn () => qa41vRequest($w, '2026-03-01', [['op' => 'void', 'record_id' => $w['close']], ['op' => 'add', 'type' => 'clock_out', 'at' => $held]]), $held);
    }

    // A clock-out past the next date's clock-in overlaps it.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => qa41vRequest($w, '2026-03-01', [['op' => 'void', 'record_id' => $w['close']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:00:00.000Z']]));
    expect(World::punches($w['worker']))->toBe($before);

    // The fix: void the offset close, add the true break and the true clock-out.
    $id = qa41vRequest($w, '2026-03-01', [
        ['op' => 'void', 'record_id' => $w['close']],
        ['op' => 'add', 'type' => 'break_start', 'at' => '2026-03-01T21:00:00Z'],
        ['op' => 'add', 'type' => 'break_end', 'at' => '2026-03-01T21:30:00Z'],
        ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T02:00:00Z'],
    ]);
    qa41vApprove($w, $id);
    $day = World::day($w['worker'], '2026-03-01');

    // 18:29:59.999 to 02:00:00.000 is 7 h 30 min and 1 ms; the break is 30 minutes.
    expect($day['worked_minutes'])->toBe(420)
        ->and($day['break_minutes'])->toBe(30)
        ->and($day['needs_review'])->toBeIn([0, false])
        ->and($day['last_out'])->toBe('2026-03-02 02:00:00.000')
        ->and(qa41vEffective($w))->toBe(['clock_in@03-01 18:29:59', 'break_start@03-01 21:00:00', 'break_end@03-01 21:30:00', 'clock_out@03-02 02:00:00', 'clock_in@03-02 11:00:00']);
});

it('keeps the offset close as the earlier neighbour of the next date: one instant before it is refused, one millisecond after it is accepted (fix round, AC-48)', function () {
    $w = qa41vWorld();
    $session = static fn (string $in): array => [
        ['op' => 'add', 'type' => 'clock_in', 'at' => $in],
        ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-01T19:00:00.000Z'],
    ];

    // 18:30:00.000Z is the instant of the close itself and a clock-in sorts before a clock-out: the old session would still be open.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => qa41vRequest($w, '2026-03-02', $session('2026-03-01T18:30:00.000Z')));
    // At the close's own predecessor instant it would sit inside the old session.
    HrRefusals::expect(HrRefusal::Validation, fn () => qa41vRequest($w, '2026-03-02', $session('2026-03-01T18:29:59.999Z')));

    $id = qa41vRequest($w, '2026-03-02', $session('2026-03-01T18:30:00.001Z'));

    // Approval judges it again against the punches as they stand, and passes.
    qa41vApprove($w, $id);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved')
        ->and(qa41vEffective($w))->toBe(['clock_in@03-01 18:29:59', 'clock_out@03-01 18:30:00', 'clock_in@03-01 18:30:00', 'clock_out@03-01 19:00:00', 'clock_in@03-02 11:00:00']);

    // The old day is untouched by a correction of the next one.
    expect(World::day($w['worker'], '2026-03-01')['needs_review'])->toBeIn([1, true])
        ->and(World::day($w['worker'], '2026-03-01')['worked_minutes'])->toBe(0);
});

it('refuses the payroll lock while the offset close stands, and locks once a correction replaced it (AC-69, AC-70)', function () {
    $w = qa41vWorld();
    AttendanceSeed::fixClock('2026-03-10 03:00:00.000');
    $payroll = static function (): PayrollAttendance {
        app()->forgetInstance(PayrollAttendance::class);

        return app(PayrollAttendance::class);
    };

    $days = $payroll()->days($w['worker'], '2026-03-01', '2026-03-01');

    expect($days)->toHaveCount(1)
        ->and([$days[0]->workedMinutes, $days[0]->status, $days[0]->needsReview, $days[0]->final])->toBe([0, 'absent', true, true])
        ->and($payroll()->readiness([$w['worker']], '2026-03-01', '2026-03-01')->needsReview)->toBe(1);

    try {
        $payroll()->lock([$w['worker']], '2026-03-01', '2026-03-01', 'PAY-V', $w['manager']);
        Assert::fail('The lock was expected to be refused.');
    } catch (PayrollAttendanceRefused $refused) {
        expect($refused->reason)->toBe(PayrollAttendanceRefusal::NotReady)
            ->and($refused->readiness?->needsReview)->toBe(1);
    }

    expect((bool) World::day($w['worker'], '2026-03-01')['is_locked'])->toBeFalse();

    qa41vApprove($w, qa41vRequest($w, '2026-03-01', [['op' => 'void', 'record_id' => $w['close']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T02:00:00.000Z']]));

    $ready = $payroll()->readiness([$w['worker']], '2026-03-01', '2026-03-01');

    expect($ready->ready)->toBeTrue()
        ->and($payroll()->lock([$w['worker']], '2026-03-01', '2026-03-01', 'PAY-V', $w['manager'])->locked)->toBe(1)
        ->and($payroll()->days($w['worker'], '2026-03-01', '2026-03-01')[0]->workedMinutes)->toBe(450);
});

it('shows the closed session as closed and the new one as open in the status, the open-session list and the punch list (AC-41, AC-42, AC-53)', function () {
    $w = qa41vWorld();

    $status = app(GetClockStatusHandler::class)->handle(new GetClockStatus($w['worker'], $w['branch'], $w['worker']));
    $open = app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], 50, null, $w['viewer']))->items;
    $rows = app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($w['worker'], ['from' => '2026-03-01', 'to' => '2026-03-01'], 50, null, $w['viewer']))->items;

    expect([$status->state, $status->since, $status->stale, $status->businessDate])->toBe(['in', '2026-03-02T11:00:00.000Z', false, '2026-03-02'])
        ->and(array_column($open, 'since'))->toBe(['2026-03-02T11:00:00.000Z'])
        ->and(array_column($open, 'employee_id'))->toBe([$w['worker']])
        ->and(array_map(static fn (array $r): string => $r['type'].'@'.substr($r['punched_at'], 11, 12).($r['voided'] ? ' voided' : ''), $rows))
        ->toBe(['clock_in@18:29:59.999', 'clock_out@18:29:59.999 voided', 'clock_out@18:30:00.000'])
        ->and($rows[2]['source'])->toBe('system');

    // Later, with the new session closed too, nobody is open and the status says out.
    World::at('2026-03-02T12:00:00Z');
    World::self($w, 'clock_out');

    expect(app(GetClockStatusHandler::class)->handle(new GetClockStatus($w['worker'], $w['branch'], $w['worker']))->state)->toBe('out')
        ->and(app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], 50, null, $w['viewer']))->items)->toBe([]);
});

it('places a device event inside the gap between the session\'s clock-in and its close, and refuses the one the voided close holds (AC-35, AC-38)', function () {
    $w = qa41vWorld(2);
    $close = AttendanceSeed::row('attendance_records', $w['close']);
    $device = static fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    // Two voided closes at 18:29:59.999 and 18:30:00.000, so this one is at 18:30:00.001 and the gap holds 18:30:00.000.
    expect($close['punched_at'])->toBe('2026-03-01 18:30:00.001');

    // The voided close holds the clock-out key there; a clock-in inside the open session is out of sequence.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $device('clock_out', '2026-03-01T18:30:00.000Z'));
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $device('clock_in', '2026-03-01T18:30:00.000Z'));

    // A break there fits inside the session, which still counts as closed with no worked minutes (a zero-second break).
    $device('break_start', '2026-03-01T18:30:00.000Z');
    $device('break_end', '2026-03-01T18:30:00.000Z');

    expect(qa41vEffective($w))->toBe(['clock_in@03-01 18:29:59', 'break_start@03-01 18:30:00', 'break_end@03-01 18:30:00', 'clock_out@03-01 18:30:00', 'clock_in@03-02 11:00:00'])
        ->and(World::day($w['worker'], '2026-03-01')['worked_minutes'])->toBe(0)
        ->and(World::day($w['worker'], '2026-03-01')['break_minutes'])->toBe(0)
        ->and(World::day($w['worker'], '2026-03-01')['needs_review'])->toBeIn([1, true]);

    // A break at the instant of the close sorts before it (tie order) and fits too; one after it does not.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $device('break_start', '2026-03-01T18:30:00.002Z'));
});
