<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEvent;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - overtime from the punches to the decision (AC-59, AC-63 to AC-66)
|--------------------------------------------------------------------------
|
| End to end: punches, the rebuild, a correction approval and the decisions,
| through the real handlers. Tuesday 2026-03-03 at a Colombo branch, shift
| 09:00 to 17:00 with overtime after 480 minutes, the clock at 2026-03-10.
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

/**
 * A world with a shift and an assignment for the employee, a requester of corrections and a worked Tuesday of ten hours.
 *
 * @return array<string, string>
 */
function qa41oWorld(?int $overtimeAfter = 480, string $out = '19:00'): array
{
    $w = World::make();
    $w['requester'] = AttendanceSeed::employee('requester');
    AttendanceSeed::grant($w['requester'], [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);

    $shift = AttendanceSeed::shift('QA-'.strtoupper(substr(uniqid(), -8)), ['overtime_after_minutes' => $overtimeAfter]);
    AttendanceSeed::assignment($w['employee'], $shift);

    $session = World::session($w['employee'], $w['branch'], '2026-03-03', '09:00', $out);
    $w['in'] = $session['in'];
    $w['out'] = $session['out'];

    World::rebuild('2026-03-03', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    return $w;
}

/**
 * The overtime record of an employee and date with the multiplier as four decimals (the stand-in hands a decimal back as a float).
 *
 * @return array<string, mixed>|null
 */
function qa41oOvertime(string $employee, string $date): ?array
{
    $row = World::overtime($employee, $date);

    if ($row !== null) {
        $row['rate_multiplier'] = number_format((float) $row['rate_multiplier'], 4, '.', '');
    }

    return $row;
}

/**
 * @param  array<string, string>  $w
 * @param  list<array<string, string>>  $changes
 */
function qa41oCorrect(array $w, array $changes): void
{
    $id = AttendanceCorrectionWorld::request(AttendanceCorrectionWorld::fields(['employee' => $w['employee'], 'branch' => $w['branch']], ['business_date' => '2026-03-03', 'changes' => $changes]), $w['requester'])->id;

    AttendanceCorrectionWorld::approve($id, $w['branch'], $w['manager']);
}

/** @return list<array<string, mixed>> */
function qa41oAudit(string $action): array
{
    return AttendanceSeed::connection()->table('audit_logs')->where('action', $action)->get()->map(static fn (object $row): array => (array) $row)->all();
}

it('creates one pending record with the multiplier of the moment and never rewrites it when the setting moves (AC-63)', function () {
    $w = qa41oWorld();
    $record = qa41oOvertime($w['employee'], '2026-03-03');

    expect($record['minutes'])->toBe(120)
        ->and($record['status'])->toBe('pending')
        ->and($record['rate_multiplier'])->toBe('1.5000')
        ->and($record['branch_id'])->toBe($w['branch'])
        ->and($record['type'])->toBe('normal')
        ->and($record['attendance_day_id'])->toBe(World::days($w['employee'])['2026-03-03']['id']);

    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 2);
    World::rebuild('2026-03-03', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(qa41oOvertime($w['employee'], '2026-03-03')['rate_multiplier'])->toBe('1.5000')
        ->and(AttendanceSeed::count('overtime_records'))->toBe(1);

    World::session($w['employee'], $w['branch'], '2026-03-04', '09:00', '19:00');
    World::rebuild('2026-03-04', '2026-03-04', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(qa41oOvertime($w['employee'], '2026-03-04')['rate_multiplier'])->toBe('2.0000');
});

it('accrues no overtime on a shift with a null threshold however long the day, and the boundary is exact (AC-59)', function () {
    $w = qa41oWorld(null, '21:00');

    $day = World::days($w['employee'])['2026-03-03'];

    expect($day['worked_minutes'])->toBe(720)
        ->and($day['overtime_minutes'])->toBe(0)
        ->and(qa41oOvertime($w['employee'], '2026-03-03'))->toBeNull();
});

it('accrues no overtime at exactly the threshold and one minute over is one minute (AC-59)', function () {
    $w = qa41oWorld(480, '17:00');

    expect(World::days($w['employee'])['2026-03-03']['overtime_minutes'])->toBe(0)
        ->and(qa41oOvertime($w['employee'], '2026-03-03'))->toBeNull();

    AttendanceSeed::connection()->table('attendance_records')->where('id', $w['out'])->update(['punched_at' => gmdate('Y-m-d H:i:s.000', strtotime(World::utc('2026-03-03', '17:01')))]);
    World::rebuild('2026-03-03', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(World::days($w['employee'])['2026-03-03']['overtime_minutes'])->toBe(1)
        ->and(qa41oOvertime($w['employee'], '2026-03-03')['minutes'])->toBe(1);
});

it('reopens an approved record when a correction changes the minutes, with a fresh multiplier and one audit row by the approver (AC-65)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];
    World::approveOvertime($id, $w['branch'], $w['manager']);
    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 2);

    qa41oCorrect($w, [['op' => 'void', 'record_id' => $w['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-03', '18:30')]]);

    $record = qa41oOvertime($w['employee'], '2026-03-03');
    $audit = qa41oAudit('overtime_reopened');

    expect($record['id'])->toBe($id)
        ->and($record['status'])->toBe('pending')
        ->and($record['minutes'])->toBe(90)
        ->and($record['rate_multiplier'])->toBe('2.0000')
        ->and($record['approved_by'])->toBeNull()
        ->and($record['approved_at'])->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]['actor_id'])->toBe($w['manager'])
        ->and(qa41oAudit('overtime_cancelled'))->toBe([]);
});

it('leaves an approved record, its decision and its multiplier alone when a correction does not change the minutes (AC-65)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];
    World::approveOvertime($id, $w['branch'], $w['manager']);
    $approved = qa41oOvertime($w['employee'], '2026-03-03');
    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 3);

    // Thirty seconds earlier: 600.5 minutes floors to the same 600.
    qa41oCorrect($w, [['op' => 'void', 'record_id' => $w['in']], ['op' => 'add', 'type' => 'clock_in', 'at' => gmdate('Y-m-d\TH:i:s\Z', strtotime(World::utc('2026-03-03', '09:00')) - 30)]]);

    expect(qa41oOvertime($w['employee'], '2026-03-03'))->toBe($approved)
        ->and(qa41oAudit('overtime_reopened'))->toBe([]);
});

it('cancels an approved record when the overtime vanishes, then revives it as pending when it returns (AC-65)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];
    World::approveOvertime($id, $w['branch'], $w['manager']);

    qa41oCorrect($w, [['op' => 'void', 'record_id' => $w['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-03', '17:00')]]);

    $cancelled = qa41oOvertime($w['employee'], '2026-03-03');

    expect($cancelled['id'])->toBe($id)
        ->and($cancelled['status'])->toBe('cancelled')
        ->and($cancelled['minutes'])->toBe(0)
        ->and($cancelled['approved_by'])->toBeNull()
        ->and(qa41oAudit('overtime_cancelled'))->toHaveCount(1);

    // The unique key allows one row per date and type: the next overtime reuses it.
    $newOut = (string) AttendanceSeed::connection()->table('attendance_records')->where('employee_id', $w['employee'])->where('type', 'clock_out')->orderByDesc('created_at')->orderByDesc('punched_at')->value('id');
    $effectiveOut = (string) AttendanceSeed::connection()->table('attendance_records as r')->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')->whereNull('v.record_id')->where('r.employee_id', $w['employee'])->where('r.type', 'clock_out')->value('r.id');
    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 2.5);

    qa41oCorrect($w, [['op' => 'void', 'record_id' => $effectiveOut], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-03', '18:00')]]);

    $revived = qa41oOvertime($w['employee'], '2026-03-03');

    expect($revived['id'])->toBe($id)
        ->and($revived['status'])->toBe('pending')
        ->and($revived['minutes'])->toBe(60)
        ->and($revived['rate_multiplier'])->toBe('2.5000')
        ->and(AttendanceSeed::count('overtime_records'))->toBe(1)
        ->and($newOut)->not->toBe('');
});

it('moves a reopened or revived record to the branch the day is at now (fix round, AC-65)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];

    // The record was filed at the other branch (a leftover of an earlier recompute) and has been approved there.
    AttendanceSeed::connection()->table('overtime_records')->where('id', $id)->update(['branch_id' => $w['other'], 'status' => 'approved', 'approved_by' => $w['manager'], 'approved_at' => AttendanceSeed::NOW]);
    // Two more hours at the real branch change the minutes on the next rebuild.
    AttendanceSeed::connection()->table('attendance_records')->where('id', $w['out'])->update(['punched_at' => gmdate('Y-m-d H:i:s.000', strtotime(World::utc('2026-03-03', '21:00')))]);

    World::rebuild('2026-03-03', '2026-03-03', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $record = qa41oOvertime($w['employee'], '2026-03-03');

    expect($record['status'])->toBe('pending')
        ->and($record['minutes'])->toBe(240)
        ->and($record['branch_id'])->toBe($w['branch']);
});

it('reopens a rejected record too, and cancels one that falls to zero without an audit row (AC-65)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];
    World::rejectOvertime($id, $w['branch'], 'Not authorised.', $w['manager']);

    qa41oCorrect($w, [['op' => 'void', 'record_id' => $w['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-03', '18:00')]]);

    $record = qa41oOvertime($w['employee'], '2026-03-03');

    expect($record['status'])->toBe('pending')
        ->and($record['minutes'])->toBe(60)
        ->and($record['rejected_by'])->toBeNull()
        ->and($record['decision_note'])->toBeNull()
        ->and(qa41oAudit('overtime_reopened'))->toHaveCount(1);

    World::rejectOvertime($id, $w['branch'], 'Not authorised again.', $w['manager']);
    $effectiveOut = (string) AttendanceSeed::connection()->table('attendance_records as r')->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')->whereNull('v.record_id')->where('r.employee_id', $w['employee'])->where('r.type', 'clock_out')->value('r.id');
    qa41oCorrect($w, [['op' => 'void', 'record_id' => $effectiveOut], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-03', '17:00')]]);

    expect(qa41oOvertime($w['employee'], '2026-03-03')['status'])->toBe('cancelled')
        ->and(qa41oAudit('overtime_cancelled'))->toBe([])
        ->and(qa41oAudit('overtime_reopened'))->toHaveCount(1);
});

it('decides a record once, by someone else, at its own branch, and never on a locked day (AC-64)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];
    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME], $w['branch']);
    $before = AttendanceSeed::count('audit_logs');

    // The employee concerned, a holder at the other branch, no branch, a malformed branch.
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approveOvertime($id, $w['branch'], $w['employee']));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::rejectOvertime($id, $w['branch'], 'Mine to refuse?', $w['employee']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($id, $w['other'], $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($id, $w['branch'], $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($id, $w['other'], $w['manager']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($id, null, $w['manager']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($id, 'nope', $w['manager']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approveOvertime(strtoupper((string) Str::ulid()), $w['branch'], $w['manager']));

    expect(AttendanceSeed::count('audit_logs'))->toBe($before)
        ->and(qa41oOvertime($w['employee'], '2026-03-03')['status'])->toBe('pending');

    World::approveOvertime($id, $w['branch'], $w['manager']);
    $approved = qa41oOvertime($w['employee'], '2026-03-03');

    expect($approved['minutes'])->toBe(120)
        ->and($approved['rate_multiplier'])->toBe('1.5000')
        ->and($approved['approved_by'])->toBe($w['manager']);

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approveOvertime($id, $w['branch'], $w['manager']));
    HrRefusals::expect(HrRefusal::NotPending, fn () => World::rejectOvertime($id, $w['branch'], 'Too late for that.', $w['manager']));

    // A locked day refuses both decisions.
    AttendanceSeed::connection()->table('overtime_records')->where('id', $id)->update(['status' => 'pending', 'approved_by' => null, 'approved_at' => null]);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-03-03')->update(['is_locked' => true, 'locked_ref' => 'PAY-9', 'locked_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approveOvertime($id, $w['branch'], $w['manager']));
    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::rejectOvertime($id, $w['branch'], 'No, not this one.', $w['manager']));
});

it('refuses a rejection without a note of 3 to 500 characters and keeps the note out of the audit row (AC-64, AC-73)', function () {
    $w = qa41oWorld();
    $id = (string) qa41oOvertime($w['employee'], '2026-03-03')['id'];

    foreach ([null, '', 'no', ' no ', str_repeat('x', 501), ['no'], 7] as $note) {
        HrRefusals::expect(HrRefusal::Validation, fn () => World::rejectOvertime($id, $w['branch'], $note, $w['manager']), (string) json_encode($note));
    }

    expect(qa41oOvertime($w['employee'], '2026-03-03')['status'])->toBe('pending');

    World::rejectOvertime($id, $w['branch'], 'SECRETNOTE about a private matter', $w['manager']);
    $record = qa41oOvertime($w['employee'], '2026-03-03');

    expect($record['status'])->toBe('rejected')
        ->and($record['rejected_by'])->toBe($w['manager'])
        ->and($record['decision_note'])->toBe('SECRETNOTE about a private matter')
        ->and(json_encode(qa41oAudit('overtime_rejected')))->not->toContain('SECRETNOTE');
});

it('writes the overtime row of a clock event that changes an approved day, by that event\'s actor (D-48)', function () {
    $w = World::make();
    $worker = AttendanceSeed::employee('clocker');
    AttendanceSeed::grant($worker, [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    AttendanceSeed::assignment($worker, AttendanceSeed::shift('QA-CK'));
    $handler = new class
    {
        public function handle(RecordClockEvent $command): mixed
        {
            return app(RecordClockEventHandler::class)->handle($command);
        }
    };

    // 19:30 local on the 9th is 14:00Z: the employee clocks out of a session that began at 09:00 with a 30-minute break.
    AttendanceSeed::fixClock('2026-03-09 14:00:00.000');
    AttendanceSeed::punch($worker, $w['branch'], 'clock_in', World::utc('2026-03-09', '09:00'), '2026-03-09');
    AttendanceSeed::punch($worker, $w['branch'], 'break_start', World::utc('2026-03-09', '12:00'), '2026-03-09');
    AttendanceSeed::punch($worker, $w['branch'], 'break_end', World::utc('2026-03-09', '12:30'), '2026-03-09');
    $handler->handle(new RecordClockEvent(['employee_id' => $worker, 'type' => 'clock_out', 'source' => 'web', 'branch_id' => $w['branch']], null, $worker));

    $record = qa41oOvertime($worker, '2026-03-09');

    // 630 minutes in the session, 30 of break: 600 worked, 120 over the 480 threshold.
    expect($record['minutes'])->toBe(120)
        ->and($record['status'])->toBe('pending')
        ->and(qa41oAudit('overtime_reopened'))->toBe([]);

    World::approveOvertime((string) $record['id'], $w['branch'], $w['manager']);
    $terminal = AttendanceSeed::terminal($w['branch']);
    AttendanceSeed::fixClock('2026-03-09 14:30:00.000');

    // A till syncs an evening break late. With only its start, the break runs to the clock-out (90 minutes): 510 worked.
    $handler->handle(new RecordClockEvent(['employee_id' => $worker, 'type' => 'break_start', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-09T12:30:00.000Z'], $terminal, $worker));

    $mid = qa41oOvertime($worker, '2026-03-09');
    $reopened = qa41oAudit('overtime_reopened');

    expect($mid['status'])->toBe('pending')
        ->and($mid['minutes'])->toBe(30)
        ->and($mid['approved_by'])->toBeNull()
        ->and($reopened)->toHaveCount(1)
        ->and($reopened[0]['actor_id'])->toBe($worker)
        ->and($reopened[0]['module'])->toBe('hr');

    // Its end follows: a 30-minute break, 570 worked, 90 over. A pending record just takes the minutes, with no second row.
    $handler->handle(new RecordClockEvent(['employee_id' => $worker, 'type' => 'break_end', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-09T13:00:00.000Z'], $terminal, $worker));

    expect(qa41oOvertime($worker, '2026-03-09')['minutes'])->toBe(90)
        ->and(qa41oAudit('overtime_reopened'))->toHaveCount(1)
        ->and(AttendanceSeed::count('overtime_records'))->toBe(1);
});
