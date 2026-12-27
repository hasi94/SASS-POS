<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - corrections (AC-47 to AC-54), the cross-date cases of the fix round
|--------------------------------------------------------------------------
|
| A correction is judged against the punches of the neighbouring business dates
| both when it is requested and when it is approved. Dates here: Monday
| 2026-03-02 and Tuesday 2026-03-03 at a Colombo branch (UTC+05:30), the clock
| at Wednesday 2026-03-04 03:30Z.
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

/** @return list<string> the types of the effective punches of the employee, in time order */
function qa41cEffectiveTypes(string $employee): array
{
    $rows = AttendanceSeed::connection()->table('attendance_records as r')
        ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
        ->whereNull('v.record_id')
        ->where('r.employee_id', $employee)
        ->orderBy('r.punched_at')
        ->get(['r.type']);

    return $rows->map(static fn (object $row): string => (string) $row->type)->all();
}

function qa41cPending(string $id): bool
{
    return AttendanceSeed::row('attendance_corrections', $id)['status'] === 'pending';
}

it('lets a third person approve, and refuses the requester and the employee as self approval, leaving the correction pending (AC-49)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $out = AttendanceSeed::connection()->table('attendance_records')->where('type', 'clock_out')->value('id');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $out], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]]), $w['requester'])->id;

    // The employee holds the approve key (so the guard is the rule, not the permission) and so could the requester.
    AttendanceSeed::grant($w['requester'], ['hr.attendance.approve_corrections'], $w['branch']);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($id, $w['branch'], $w['requester']));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($id, $w['branch'], $w['employee']));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($id, $w['branch'], 'No thanks.', $w['requester']));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($id, $w['branch'], 'No thanks.', $w['employee']));

    expect(World::counts())->toBe($before)
        ->and(qa41cPending($id))->toBeTrue();

    World::approve($id, $w['branch'], $w['approver']);

    expect(qa41cPending($id))->toBeFalse()
        ->and(AttendanceSeed::row('attendance_corrections', $id)['decided_by'])->toBe($w['approver']);
    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approve($id, $w['branch'], $w['approver']));
});

it('refuses approval after the day was locked, keeps the correction pending, and still lets it be rejected (AC-52)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;
    AttendanceSeed::day($w['employee'], '2026-03-02', ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approve($id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($before)
        ->and(qa41cPending($id))->toBeTrue();

    // A new request for a locked date is refused at request time, too.
    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request(World::fields($w), $w['requester']));

    World::reject($id, $w['branch'], 'Locked meanwhile.', $w['approver']);
    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('rejected');
});

it('refuses an added clock-out that reaches past the next date\'s clock-in, and accepts one millisecond short of it, at request and at approval (fix round, AC-48)', function () {
    $w = World::make();
    // Monday: a session with its clock-out missing; Tuesday: a normal session starting at 03-03T03:30Z.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-03T03:30:00Z', '2026-03-03');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-03T11:30:00Z', '2026-03-03');
    $add = static fn (string $at): array => World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => $at]]]);

    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($add('2026-03-03T04:00:00Z'), $w['requester']));
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($add('2026-03-03T03:30:00.000Z'), $w['requester']));
    expect(AttendanceSeed::count('attendance_corrections'))->toBe(0);

    $id = World::request($add('2026-03-03T03:29:59.999Z'), $w['requester'])->id;

    // Approval is judged again: after Tuesday gains an earlier clock-in the same request is refused and stays pending.
    AttendanceSeed::connection()->table('attendance_records')->where('type', 'clock_in')->where('business_date', '2026-03-03')->update(['punched_at' => '2026-03-03 03:00:00.000']);
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::approve($id, $w['branch'], $w['approver']));
    expect(qa41cPending($id))->toBeTrue()
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(0);

    AttendanceSeed::connection()->table('attendance_records')->where('type', 'clock_in')->where('business_date', '2026-03-03')->update(['punched_at' => '2026-03-03 03:30:00.000']);
    World::approve($id, $w['branch'], $w['approver']);

    expect(qa41cEffectiveTypes($w['employee']))->toBe(['clock_in', 'clock_out', 'clock_in', 'clock_out']);
});

it('refuses an added clock-in that starts before the previous night session ended, and accepts one just after it (fix round, AC-48)', function () {
    $w = World::make();
    // Sunday night: in 22:00 local (03-01T16:30Z), out 06:00 local Monday (03-02T00:30Z), both on business date 03-01.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-01T16:30:00Z', '2026-03-01');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T00:30:00Z', '2026-03-02'.'');
    AttendanceSeed::connection()->table('attendance_records')->where('type', 'clock_out')->update(['business_date' => '2026-03-01']);

    $session = static fn (string $in): array => World::fields($w, ['changes' => [
        ['op' => 'add', 'type' => 'clock_in', 'at' => $in],
        ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z'],
    ]]);

    // 00:00Z Monday is 05:30 local on Monday, so the clock-in itself is on the right date, but the night session is still open then.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($session('2026-03-02T00:00:00Z'), $w['requester']));
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($session('2026-03-02T00:30:00Z'), $w['requester']));

    $id = World::request($session('2026-03-02T00:30:00.001Z'), $w['requester'])->id;
    World::approve($id, $w['branch'], $w['approver']);

    expect(qa41cEffectiveTypes($w['employee']))->toBe(['clock_in', 'clock_out', 'clock_in', 'clock_out']);
});

it('refuses a void that would leave an old session open ahead of later punches, and accepts it when nothing follows (fix round, AC-48)', function () {
    $w = World::make();
    $monday = World::session($w['employee'], $w['branch']);
    $voidOut = World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $monday['out']]]]);

    // Nothing follows Monday: the session simply reopens, which is a valid last session.
    $ok = World::request($voidOut, $w['requester'])->id;
    World::reject($ok, $w['branch'], 'Only a control.', $w['approver']);

    // Tuesday has a clock-in: Monday's session would stay open across it.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-03T03:30:00Z', '2026-03-03');

    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($voidOut, $w['requester']));
});

it('refuses a pending request approved after another correction voided the same punch, and writes no second void row (AC-52)', function () {
    $w = World::make();
    $monday = World::session($w['employee'], $w['branch']);
    $void = static fn (): array => World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $monday['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:00:00Z']]]);

    $first = World::request($void(), $w['requester'])->id;
    $second = World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $monday['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:30:00Z']]]), $w['requester'])->id;

    World::approve($first, $w['branch'], $w['approver']);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::approve($second, $w['branch'], $w['approver']));

    expect($refused->getMessage())->not->toBe('')
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(1)
        ->and(qa41cPending($second))->toBeTrue()
        ->and(qa41cEffectiveTypes($w['employee']))->toBe(['clock_in', 'clock_out']);
});

it('accepts two conflicting pending requests and refuses the second one approved (AC-48)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $a = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]]), $w['requester'])->id;
    $b = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:30:00Z']]]), $w['requester'])->id;

    World::approve($a, $w['branch'], $w['approver']);
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::approve($b, $w['branch'], $w['approver']));

    expect(qa41cPending($b))->toBeTrue()
        ->and(qa41cEffectiveTypes($w['employee']))->toBe(['clock_in', 'clock_out']);
});

it('accepts ten items and refuses eleven, and judges each item\'s shape naming the item (AC-47)', function () {
    $w = World::make();
    $items = [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T01:00:00Z']];

    for ($i = 0; $i < 4; $i++) {
        $items[] = ['op' => 'add', 'type' => 'break_start', 'at' => gmdate('Y-m-d\TH:i:s\Z', strtotime('2026-03-02T02:00:00Z') + $i * 3600)];
        $items[] = ['op' => 'add', 'type' => 'break_end', 'at' => gmdate('Y-m-d\TH:i:s\Z', strtotime('2026-03-02T02:30:00Z') + $i * 3600)];
    }

    $items[] = ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T09:00:00Z'];

    expect($items)->toHaveCount(10);

    $id = World::request(World::fields($w, ['changes' => $items]), $w['requester'])->id;

    World::approve($id, $w['branch'], $w['approver']);

    expect(count(qa41cEffectiveTypes($w['employee'])))->toBe(10);

    // Eleven items: validation naming changes, nothing stored.
    $before = World::counts();
    $eleven = [...$items, ['op' => 'add', 'type' => 'break_start', 'at' => '2026-03-02T09:30:00Z']];
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['changes' => $eleven]), $w['requester']));

    expect($refused->getMessage())->not->toBe('')
        ->and(World::counts())->toBe($before);

    $bad = [
        'empty' => [],
        'not a list' => ['a' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T01:00:00Z']],
        'string item' => ['void'],
        'unknown op' => [['op' => 'edit', 'type' => 'clock_in', 'at' => '2026-03-02T01:00:00Z']],
        'extra key' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T01:00:00Z', 'note' => 'x']],
        'void with type' => [['op' => 'void', 'record_id' => qa41cId(), 'type' => 'clock_in']],
        'void malformed id' => [['op' => 'void', 'record_id' => 'nope']],
        'void int id' => [['op' => 'void', 'record_id' => 5]],
        'add offset instant' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T06:30:00+05:30']],
        'add unknown type' => [['op' => 'add', 'type' => 'lunch', 'at' => '2026-03-02T01:00:00Z']],
        'add type array' => [['op' => 'add', 'type' => ['clock_in'], 'at' => '2026-03-02T01:00:00Z']],
        'add at int' => [['op' => 'add', 'type' => 'clock_in', 'at' => 1772413200]],
        'add clock_in on another local date' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T19:00:00Z']],
    ];

    foreach ($bad as $label => $changes) {
        HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['changes' => $changes]), $w['requester']), $label);
    }

    expect(World::counts())->toBe($before);
});

function qa41cId(): string
{
    return strtoupper((string) Str::ulid());
}

it('refuses a void naming a punch of another employee, branch, date or one already voided as validation, never not_found (AC-47, D-27)', function () {
    $w = World::make();
    $mine = World::session($w['employee'], $w['branch']);
    $stranger = AttendanceSeed::employee('stranger');
    $theirs = World::session($stranger, $w['branch']);
    $otherBranch = AttendanceSeed::punch($w['employee'], $w['other'], 'clock_in', '2026-03-02T12:00:00Z', '2026-03-02');
    $otherDate = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-03T03:30:00Z', '2026-03-03');
    $voided = AttendanceSeed::punch($w['employee'], $w['branch'], 'break_start', '2026-03-02T05:00:00Z', '2026-03-02');
    AttendanceSeed::void($voided, AttendanceSeed::correction($w['employee'], $w['branch'], $w['requester'], '2026-03-02'), $w['approver']);

    $void = static fn (string $record) => World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $record]]]);
    $probes = ['another employee' => $theirs['in'], 'another branch' => $otherBranch, 'another date' => $otherDate, 'already voided' => $voided, 'unknown id' => qa41cId()];

    foreach ($probes as $label => $record) {
        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($void($record), $w['requester']), $label);
        expect($refused->getMessage())->not->toContain($record);
    }

    // The control: an employee's own punch of that date and branch can be named.
    $clean = AttendanceSeed::employee('clean');
    $own = World::session($clean, $w['branch']);

    expect(World::request(World::fields($w, ['employee_id' => $clean, 'changes' => [['op' => 'void', 'record_id' => $own['out']]]]), $w['requester'])->status)->toBe('pending')
        ->and($mine['in'])->not->toBe('');
});

it('refuses a request for an unknown or soft-deleted employee, a future date, a short or long reason, and a future add (AC-47)', function () {
    $w = World::make();
    $ghost = AttendanceSeed::employee('ghost', ['deleted_at' => AttendanceSeed::NOW]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::request(World::fields($w, ['employee_id' => $ghost]), $w['requester']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::request(World::fields($w, ['employee_id' => qa41cId()]), $w['requester']));
    // 2026-03-04 is the branch's date today (09:00); tomorrow is not allowed.
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['business_date' => '2026-03-05']), $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['business_date' => '2026-02-30']), $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['reason' => '1234']), $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['reason' => str_repeat('x', 501)]), $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['reason' => '    ab    ']), $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['reason' => ['long enough reason']]), $w['requester']));
    // An add later than the clock plus the skew (300 s past 03:30:00Z on the 4th): the date is today, the instant too far ahead.
    HrRefusals::expect(HrRefusal::TimeInFuture, fn () => World::request(World::fields($w, ['business_date' => '2026-03-04', 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-04T03:35:00.001Z']]]), $w['requester']));

    expect(World::counts())->toBe($before);

    // Controls: exactly at the skew is accepted; the 5-character and 500-character reasons are.
    $at = World::request(World::fields($w, ['business_date' => '2026-03-04', 'reason' => '12345', 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-04T03:35:00.000Z']]]), $w['requester']);
    $long = World::request(World::fields($w, ['business_date' => '2026-03-04', 'reason' => str_repeat('é', 500), 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-04T03:00:00Z']]]), $w['requester']);

    expect($at->status)->toBe('pending')->and($long->status)->toBe('pending');
});

it('asks approval, rejection and cancellation at the stated branch and leaves a foreign or malformed one untouched (AC-49, AC-51)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;
    $before = World::counts();

    // The rival holds the key at the other branch: stating the other branch is refused because the correction lies at the first,
    // and stating the right branch is refused because the rival does not hold it there.
    foreach ([$w['other'], $w['branch'], null, '', 'nope'] as $stated) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $stated, $w['rival']));
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $stated, 'Not mine to decide.', $w['rival']));
    }

    // The approver holds the key at the correction's branch only: stating the other branch is refused.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w['other'], $w['approver']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, null, $w['approver']));

    // Only the requester may cancel; the approver cannot, the employee cannot unless they requested it.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['branch'], $w['approver']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['branch'], $w['employee']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['other'], $w['requester']));

    expect(World::counts())->toBe($before)
        ->and(qa41cPending($id))->toBeTrue();

    World::cancel($id, $w['branch'], $w['requester']);
    HrRefusals::expect(HrRefusal::NotPending, fn () => World::cancel($id, $w['branch'], $w['requester']));
    HrRefusals::expect(HrRefusal::NotPending, fn () => World::reject($id, $w['branch'], 'Too late for this.', $w['approver']));

    // A cancelled correction can be asked for again as a new one.
    expect(World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->status)->toBe('pending');
});

it('refuses a rejection with a short, long or non-text decision note and accepts the boundaries (AC-51)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;

    foreach ([null, '', 'no', '  no  ', str_repeat('n', 501), ['note'], 12345] as $note) {
        HrRefusals::expect(HrRefusal::Validation, fn () => World::reject($id, $w['branch'], $note, $w['approver']), (string) json_encode($note));
    }

    expect(qa41cPending($id))->toBeTrue();

    World::reject($id, $w['branch'], str_repeat('n', 500), $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('rejected')
        ->and(AttendanceSeed::count('attendance_records'))->toBe(2);
});

it('keeps free text out of every audit row of a correction and cuts the stored punch note to 500 characters (AC-50, AC-73)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $reason = 'SECRETREASON '.str_repeat('é', 487);
    $id = World::request(World::fields($w, ['reason' => $reason, 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;
    $second = World::request(World::fields($w, ['reason' => 'SECRETREASON again', 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T13:00:00Z']]]), $w['requester'])->id;

    World::approve($id, $w['branch'], $w['approver']);
    World::reject($second, $w['branch'], 'SECRETDECISION text', $w['approver']);

    $audit = json_encode(AttendanceSeed::connection()->table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR);
    $note = (string) AttendanceSeed::connection()->table('attendance_records')->where('source', 'manual')->value('note');

    expect($audit)->not->toContain('SECRETREASON')
        ->and($audit)->not->toContain('SECRETDECISION')
        ->and($audit)->not->toContain('clock_in')
        ->and($audit)->not->toContain('12:00')
        ->and(mb_strlen($note))->toBe(500)
        ->and($note)->toStartWith($id.' SECRETREASON');

    $punch = AttendanceSeed::connection()->table('attendance_records')->where('source', 'manual')->first();

    expect($punch->is_manual)->toBeIn([1, true])
        ->and($punch->time_source)->toBe('correction')
        ->and($punch->entered_by)->toBe($w['requester'])
        ->and($punch->created_at)->toBe(World::NOW);
});

it('approves a correction for a branch that was soft-deleted afterwards without losing its time zone (fix round)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;

    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['deleted_at' => AttendanceSeed::NOW]);

    World::approve($id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved')
        ->and(qa41cEffectiveTypes($w['employee']))->toBe(['clock_in', 'clock_out', 'clock_in']);
});

it('refuses approval for a soft-deleted employee and leaves the correction pending (D-11)', function () {
    $w = World::make();
    World::session($w['employee'], $w['branch'], '2026-03-02T03:30:00Z', '2026-03-02T10:30:00Z');
    $id = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester'])->id;

    AttendanceSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($id, $w['branch'], $w['approver']));

    expect(qa41cPending($id))->toBeTrue();
});
