<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ApproveCorrection;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 16 - ApproveCorrection (AC-48 to AC-50, AC-52, AC-53, AC-73,
| D-12, D-44; worked example W18)
|--------------------------------------------------------------------------
|
| The stale session of W17 (a clock-in at 08:00Z whose clock-out the system
| closed at the same instant) is the fixture of the fix: void the system
| clock-out, add the true one at 16:00Z, and the day is a full day with no
| review flag. Every refusal leaves the correction pending and every table as
| it was.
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
 * W17 as stored: a clock-in at 08:00Z on Monday, the system's clock-out at the same instant, and the day it left flagged.
 *
 * @param  array<string, string>  $w
 * @return array{in: string, system: string, day: string}
 */
function attStaleSessionClosedBySystem(array $w): array
{
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T08:00:00Z', World::DATE);
    $system = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T08:00:00Z', World::DATE, ['source' => 'system', 'note' => 'missed_clock_out']);
    $day = AttendanceSeed::day($w['employee'], World::DATE, [
        'first_in' => '2026-03-02 08:00:00.000', 'last_out' => '2026-03-02 08:00:00.000', 'status' => 'absent', 'needs_review' => true, 'review_reason' => 'missed_clock_out',
    ]);

    return ['in' => $in, 'system' => $system, 'day' => $day];
}

it('voids the system clock-out and adds the true one, and the day follows (W18, AC-50, AC-60)', function () {
    $w = World::make();
    $stale = attStaleSessionClosedBySystem($w);
    $id = World::pending($w, [['op' => 'void', 'record_id' => $stale['system']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T16:00:00.000Z']], ['reason' => 'Left at four.']);

    World::approve($id, $w['branch'], $w['approver']);

    $day = AttendanceSeed::row('attendance_days', $stale['day']);

    expect($day)->toMatchArray(['worked_minutes' => 480, 'needs_review' => 0, 'review_reason' => null, 'last_out' => '2026-03-02 16:00:00.000', 'recalculated_at' => World::NOW])
        ->and(AttendanceSeed::row('attendance_corrections', $id))->toMatchArray([
            'status' => 'approved', 'decided_by' => $w['approver'], 'decided_at' => World::NOW, 'decision_note' => null,
        ])
        ->and(AttendanceSeed::connection()->table('attendance_record_voids')->get()->map(fn (object $row): array => (array) $row)->all())->toBe([[
            'record_id' => $stale['system'], 'correction_id' => $id, 'voided_by' => $w['approver'], 'voided_at' => World::NOW,
        ]]);

    $manual = AttendanceSeed::connection()->table('attendance_records')->where('source', 'manual')->get()->map(fn (object $row): array => (array) $row)->all();

    expect($manual)->toHaveCount(1)
        ->and($manual[0])->toMatchArray([
            'employee_id' => $w['employee'], 'branch_id' => $w['branch'], 'type' => 'clock_out', 'punched_at' => '2026-03-02 16:00:00.000',
            'business_date' => World::DATE, 'source' => 'manual', 'terminal_id' => null, 'time_source' => 'correction', 'is_manual' => 1,
            'entered_by' => $w['requester'], 'note' => $id.' Left at four.', 'created_at' => World::NOW,
        ]);
});

it('shows the voided original flagged and the manual punch in the punch list (AC-50)', function () {
    $w = World::make();
    $stale = attStaleSessionClosedBySystem($w);
    $id = World::pending($w, [['op' => 'void', 'record_id' => $stale['system']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T16:00:00Z']]);

    World::approve($id, $w['branch'], $w['approver']);

    $page = app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($w['employee'], ['from' => World::DATE, 'to' => World::DATE], null, null, $w['viewer']));
    $byId = array_column($page->items, null, 'id');

    expect($page->items)->toHaveCount(3)
        ->and($byId[$stale['system']])->toMatchArray(['voided' => true, 'void_correction_id' => $id])
        ->and(array_values(array_filter($page->items, static fn (array $item): bool => $item['source'] === 'manual')))->toHaveCount(1)
        ->and($byId[$stale['in']]['voided'])->toBeFalse();
});

it('takes a stale open session off the missed clock-out report, and clears the review flag (AC-53, AC-60)', function () {
    $w = World::make();
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T08:00:00Z', World::DATE);
    $list = static fn () => app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions(['stale_only' => true], null, null, $w['viewer']))->items;

    expect(array_column($list(), 'employee_id'))->toBe([$w['employee']]);

    $result = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T16:00:00Z']]]), $w['requester']);
    World::approve($result->id, $w['branch'], $w['approver']);

    expect($list())->toBe([])
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->value('needs_review'))->toBe(0)
        ->and($in)->not->toBe('');
});

it('writes one audit row with ids and counts and no reason, and none for the punches (AC-50, AC-73)', function () {
    $w = World::make();
    $stale = attStaleSessionClosedBySystem($w);
    $id = World::pending($w, [['op' => 'void', 'record_id' => $stale['system']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T16:00:00Z']], ['reason' => 'A private reason.']);

    World::approve($id, $w['branch'], $w['approver']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('attendance_correction_approved')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['approver'])
        ->and($audit['before']['status'])->toBe('pending')
        ->and($audit['after'])->toMatchArray(['status' => 'approved', 'decided_by' => $w['approver'], 'add_count' => 1, 'void_count' => 1])
        ->and(json_encode($audit))->not->toContain('private')
        ->and(json_encode($audit))->not->toContain($stale['system']);
});

it('refuses the requester and the employee concerned as approver, leaves the correction pending, and lets a third person decide (AC-49, D-12)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['requester'], [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($id, $w['branch'], $w['requester']), 'requester');
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($id, $w['branch'], $w['employee']), 'subject');

    expect(World::counts())->toBe($before)
        ->and(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending');

    World::approve($id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved');
});

it('lets the employee who requested their own correction be approved by someone else only (D-38, AC-49)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $result = World::request(World::fields($w), $w['employee']);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($result->id, $w['branch'], $w['employee']));

    World::approve($result->id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $result->id)['status'])->toBe('approved');
});

it('refuses a second approval as not_pending, and a correction that was rejected or cancelled (AC-49, AC-50)', function (string $status) {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']], ['status' => $status]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approve($id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($before);
})->with(['approved', 'rejected', 'cancelled']);

it('refuses a replayed approval as not_pending (AC-50)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);

    World::approve($id, $w['branch'], $w['approver']);

    $after = World::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approve($id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($after);
});

it('refuses a locked day, keeps the correction pending, and still lets it be rejected (AC-52)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $day = AttendanceSeed::day($w['employee'], World::DATE, ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);
    $before = World::counts();
    $dayRow = AttendanceSeed::row('attendance_days', $day);

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approve($id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($before)
        ->and(AttendanceSeed::row('attendance_days', $day))->toBe($dayRow)
        ->and(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending');

    World::reject($id, $w['branch'], 'The period is closed.', $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('rejected');
});

it('judges the sequence again at approval: the second of two conflicting requests is sequence_invalid and stays pending (AC-48)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $first = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]]), $w['requester']);
    $second = World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:30:00Z']]]), $w['requester']);

    World::approve($first->id, $w['branch'], $w['approver']);

    $after = World::counts();

    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::approve($second->id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($after)
        ->and(AttendanceSeed::row('attendance_corrections', $second->id)['status'])->toBe('pending');
});

it('never writes a second void row for a record another correction voided meanwhile (AC-52)', function () {
    $w = World::make();
    $punches = World::session($w['employee'], $w['branch']);
    $first = World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $punches['out']]]]), $w['requester']);
    $second = World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $punches['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:00:00Z']]]), $w['requester']);

    World::approve($first->id, $w['branch'], $w['approver']);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::approve($second->id, $w['branch'], $w['approver']));

    expect($refused->field)->toBe('changes[0]')
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(1)
        ->and(AttendanceSeed::row('attendance_corrections', $second->id)['status'])->toBe('pending');
});

it('is not permitted for a holder at another branch, a stated branch that is not the correction\'s, and no branch at all (AC-49, D-44)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);
    $wide = AttendanceSeed::actor('wide-approver', [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w['branch'], $w['rival']), 'the rival states the correction\'s branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w['other'], $w['rival']), 'the rival states their own branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w['other'], $wide), 'a company-wide holder states another branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, null, $wide), 'no branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, 'not-a-branch', $wide), 'a malformed branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w['branch'], null), 'no actor');

    expect(World::counts())->toBe($before);

    // The controls: the same call with the correction's own branch succeeds for each kind of holder.
    World::approve($id, $w['branch'], $wide);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved');
});

it('asks the permission before it looks the correction up, so an unknown id is learned only by a holder (AC-11)', function () {
    $w = World::make();
    $ghost = strtoupper((string) Str::ulid());

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($ghost, $w['branch'], $w['requester']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($ghost, $w['branch'], $w['approver']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::approve('nope', $w['branch'], $w['approver']));
});

it('locks the employees ascending, then the correction, the day, and reads the punches under shared locks (Ruling 4)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::approve($id, $w['branch'], $w['approver'])));

    $ids = [$w['employee'], $w['requester'], $w['approver']];
    sort($ids, SORT_STRING);

    foreach ([0, 1, 2] as $position) {
        expect($inside[$position])->toContain('"employees"')->and($inside[$position])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[$position])->toContain($ids[$position]);
    }

    expect(AttendanceLockProbe::firstOn($inside, 'attendance_corrections'))->toBe(3)
        ->and($inside[3])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(4)
        ->and($inside[4])->toContain(LockMarkingGrammar::FOR_UPDATE);

    $punchReads = array_values(array_filter($inside, static fn (string $sql): bool => str_contains($sql, '"attendance_records"') && str_starts_with($sql, 'select')));

    expect($punchReads)->not->toBe([])
        ->and(array_values(array_filter($punchReads, static fn (string $sql): bool => ! str_contains($sql, LockMarkingGrammar::SHARED))))->toBe([]);
});

it('persists nothing when a failure arrives after the punches, the void, the status and the audit row were written (AC-73)', function () {
    $w = World::make();
    $stale = attStaleSessionClosedBySystem($w);
    $id = World::pending($w, [['op' => 'void', 'record_id' => $stale['system']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T16:00:00Z']]);
    $before = World::counts();
    $day = AttendanceSeed::row('attendance_days', $stale['day']);

    expect(fn () => HrFailingAudit::during(fn () => World::approve($id, $w['branch'], $w['approver'])))->toThrow(\RuntimeException::class);

    expect(World::counts())->toBe($before)
        ->and(AttendanceSeed::row('attendance_days', $stale['day']))->toBe($day)
        ->and(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending');

    World::approve($id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved')
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(1);
});

it('writes the day the punches imply when there was no day row (AC-50)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);

    World::approve($id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', World::DATE)->value('worked_minutes'))->toBe(480);
});

it('approves a correction for a date whose branch was soft-deleted afterwards, in the zone the branch stored (AC-48)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);

    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['deleted_at' => AttendanceSeed::NOW]);

    World::approve($id, $w['branch'], $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('approved')
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(0)
        ->and(AttendanceSeed::count('attendance_records'))->toBe(2);
});

it('judges the neighbouring dates again at approval: a request that was valid is refused once the next date gained a clock-in, and stays pending (AC-48)', function () {
    $w = World::make();
    $out = World::session($w['employee'], $w['branch'], '2026-03-02T14:30:00Z', '2026-03-02T17:30:00Z')['out'];

    // At request time nothing follows the date: moving the clock-out past midnight is valid.
    $moved = World::request(World::fields($w, ['changes' => [
        ['op' => 'void', 'record_id' => $out],
        ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-03T04:30:00Z'],
    ]]), $w['requester']);
    // A void alone leaves the session open, which is valid while it is the last one.
    $voided = World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $out]]]), $w['requester']);

    // The next date then gains a clock-in at 08:00 local, inside the moved clock-out's reach.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-03T02:30:00Z', '2026-03-03');

    $before = World::counts();

    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::approve($moved->id, $w['branch'], $w['approver']));
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::approve($voided->id, $w['branch'], $w['approver']));

    expect(World::counts())->toBe($before)
        ->and(AttendanceSeed::row('attendance_corrections', $moved->id)['status'])->toBe('pending')
        ->and(AttendanceSeed::row('attendance_corrections', $voided->id)['status'])->toBe('pending');
});
