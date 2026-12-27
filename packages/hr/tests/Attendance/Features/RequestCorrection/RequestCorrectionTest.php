<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RequestCorrection;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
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
| T-041 plan step 16 - RequestCorrection (AC-47, AC-48, AC-73, D-38, D-50)
|--------------------------------------------------------------------------
|
| The request writes the correction row and one audit row and nothing else: no
| punch, no void, no day. Every refusal leaves every attendance table and the
| audit table exactly as it was.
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

it('writes one pending correction and one audit row, and changes no punch, void or day (AC-47)', function () {
    $w = World::make();
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $punches = AttendanceSeed::snapshot('attendance_records');

    $result = World::request(World::fields($w), $w['requester']);

    $row = AttendanceSeed::row('attendance_corrections', $result->id);

    expect($result->status)->toBe('pending')
        ->and($row)->toMatchArray([
            'employee_id' => $w['employee'],
            'branch_id' => $w['branch'],
            'business_date' => World::DATE,
            'reason' => 'Forgot to clock out.',
            'status' => 'pending',
            'requested_by' => $w['requester'],
            'requested_at' => World::NOW,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
        ])
        ->and(json_decode((string) $row['changes'], true))->toBe([['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00.000Z']])
        ->and(AttendanceSeed::snapshot('attendance_records'))->toBe($punches)
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(0)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0)
        ->and($in)->not->toBe('');

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('attendance_correction_requested')
        ->and($audit['subject_type'])->toBe('attendance_correction')
        ->and($audit['subject_id'])->toBe($result->id)
        ->and($audit['actor_id'])->toBe($w['requester'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe([
            'employee_id' => $w['employee'],
            'branch_id' => $w['branch'],
            'business_date' => World::DATE,
            'status' => 'pending',
            'requested_by' => $w['requester'],
            'decided_by' => null,
            'add_count' => 1,
            'void_count' => 0,
        ]);
});

it('keeps the reason and the items out of the audit row (AC-73)', function () {
    $w = World::make();
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    World::request(World::fields($w, ['reason' => 'A very private reason', 'changes' => [
        ['op' => 'void', 'record_id' => $in],
        ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:00:00Z'],
    ]]), $w['requester']);

    $raw = json_encode(HrSeed::onlyAuditRow());

    expect($raw)->not->toContain('private')
        ->and($raw)->not->toContain($in)
        ->and($raw)->not->toContain('2026-03-02T03:00')
        ->and(HrSeed::onlyAuditRow()['after'])->toMatchArray(['add_count' => 1, 'void_count' => 1]);
});

it('lets the employee ask for a correction of their own punches (D-38)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    $result = World::request(World::fields($w), $w['employee']);

    expect(AttendanceSeed::row('attendance_corrections', $result->id))->toMatchArray(['employee_id' => $w['employee'], 'requested_by' => $w['employee']]);
});

it('accepts ten items and refuses eleven (AC-47)', function () {
    $w = World::make();
    $ten = [];

    // Ten adds at ten different minutes: a clock-in, then breaks alternating, which is a valid open session.
    $ten[] = ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z'];

    for ($i = 1; $i < 10; $i++) {
        $ten[] = ['op' => 'add', 'type' => $i % 2 === 1 ? 'break_start' : 'break_end', 'at' => sprintf('2026-03-02T03:%02d:00Z', 30 + $i)];
    }

    World::request(World::fields($w, ['changes' => $ten]), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);

    $before = World::counts();

    HrRefusals::expect(HrRefusal::Validation, fn () => World::request(World::fields($w, ['changes' => [...$ten, ['op' => 'add', 'type' => 'break_end', 'at' => '2026-03-02T04:00:00Z']]]), $w['requester']));

    expect(World::counts())->toBe($before);
});

it('refuses each malformed request with the reason it names and writes nothing (AC-47)', function (array $override, HrRefusal $reason, ?string $field) {
    $w = World::make();
    $other = AttendanceSeed::employee('stranger');
    $strangersPunch = AttendanceSeed::punch($other, $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $elsewhere = AttendanceSeed::punch($w['employee'], $w['other'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $otherDate = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-01T03:30:00Z', '2026-03-01');
    $voided = AttendanceSeed::punch($w['employee'], $w['branch'], 'break_start', '2026-03-02T05:00:00Z', World::DATE);
    $resolve = static fn (mixed $value): mixed => is_string($value) ? strtr($value, ['{stranger}' => $strangersPunch, '{elsewhere}' => $elsewhere, '{other_date}' => $otherDate, '{voided}' => $voided, '{ghost}' => strtoupper((string) Str::ulid())]) : $value;

    AttendanceSeed::void($voided, AttendanceSeed::correction($w['employee'], $w['branch'], $w['requester'], World::DATE, ['status' => 'approved']), $w['approver']);

    // A fixture that does not carry the overrides' placeholders as plain ids is resolved here.
    $fields = World::fields($w);

    foreach ($override as $key => $value) {
        $fields[$key] = $key === 'changes' && is_array($value)
            ? array_map(static fn (mixed $item): mixed => is_array($item) ? array_map($resolve, $item) : $item, $value)
            : $value;
    }

    $before = World::counts();

    $refused = HrRefusals::expect($reason, fn () => World::request($fields, $w['requester']));

    expect($refused->field)->toBe($field)
        ->and(World::counts())->toBe($before);
})->with([
    'a reason of four characters' => [['reason' => 'four'], HrRefusal::Validation, 'reason'],
    'a reason of 501 characters' => [['reason' => str_repeat('x', 501)], HrRefusal::Validation, 'reason'],
    'a blank reason' => [['reason' => '     '], HrRefusal::Validation, 'reason'],
    'no reason' => [['reason' => null], HrRefusal::Validation, 'reason'],
    'a date that is not real' => [['business_date' => '2026-02-30'], HrRefusal::Validation, 'business_date'],
    'a date after the branch\'s today' => [['business_date' => '2026-03-05'], HrRefusal::Validation, 'business_date'],
    'an employee that is no ULID' => [['employee_id' => 'nobody'], HrRefusal::Validation, 'employee_id'],
    'an unknown employee' => [['employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::NotFound, 'employee_id'],
    'no changes' => [['changes' => []], HrRefusal::Validation, 'changes'],
    'changes that is not a list' => [['changes' => ['op' => 'add']], HrRefusal::Validation, 'changes'],
    'an unknown op' => [['changes' => [['op' => 'edit', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]], HrRefusal::Validation, 'changes[0]'],
    'an extra key' => [['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z', 'note' => 'x']]], HrRefusal::Validation, 'changes[0]'],
    'an instant with an offset' => [['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T17:00:00+05:30']]], HrRefusal::Validation, 'changes[0]'],
    'a clock-in on another date' => [['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-03T03:30:00Z']]], HrRefusal::Validation, 'changes[0]'],
    'a void of a record that does not exist' => [['changes' => [['op' => 'void', 'record_id' => '{ghost}']]], HrRefusal::Validation, 'changes[0]'],
    'a void of another employee\'s record' => [['changes' => [['op' => 'void', 'record_id' => '{stranger}']]], HrRefusal::Validation, 'changes[0]'],
    'a void of a record at another branch' => [['changes' => [['op' => 'void', 'record_id' => '{elsewhere}']]], HrRefusal::Validation, 'changes[0]'],
    'a void of a record of another business date' => [['changes' => [['op' => 'void', 'record_id' => '{other_date}']]], HrRefusal::Validation, 'changes[0]'],
    'a void of a record already voided' => [['changes' => [['op' => 'void', 'record_id' => '{voided}']]], HrRefusal::Validation, 'changes[0]'],
    'an add later than the clock plus the skew' => [['business_date' => '2026-03-04', 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-04T03:35:01Z']]], HrRefusal::TimeInFuture, 'changes[0]'],
]);

it('names the item that is wrong, not the first (AC-47)', function () {
    $w = World::make();

    $refused = HrRefusals::capture(fn () => World::request(World::fields($w, ['changes' => [
        ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z'],
        ['op' => 'void', 'record_id' => strtoupper((string) Str::ulid())],
    ]]), $w['requester']));

    expect($refused->reason)->toBe(HrRefusal::Validation)
        ->and($refused->field)->toBe('changes[1]');
});

it('accepts an add exactly at the skew limit and refuses one a second beyond (AC-47, AC-75)', function () {
    $w = World::make();

    // Today's date at the branch is 2026-03-04; the skew default is 300 seconds past 03:30:00Z.
    $at = static fn (string $time): array => World::fields($w, ['business_date' => '2026-03-04', 'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => $time]]]);

    World::request($at('2026-03-04T03:35:00Z'), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);

    HrRefusals::expect(HrRefusal::TimeInFuture, fn () => World::request($at('2026-03-04T03:35:01Z'), $w['requester']));

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);
});

it('refuses an inactive and an unknown branch (AC-47)', function () {
    $w = World::make();
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    AttendanceSeed::grant($w['requester'], [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $inactive);

    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request(World::fields($w, ['branch_id' => $inactive]), $w['requester']));

    // A holder company-wide may state any branch, so the branch itself is judged.
    $wide = AttendanceSeed::actor('wide', [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS]);
    $ghost = strtoupper((string) Str::ulid());
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request(World::fields($w, ['branch_id' => $ghost]), $wide));

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(0);
});

it('refuses an unknown field and a missing one with every offender named (AC-47)', function () {
    $w = World::make();

    $unknown = HrRefusals::capture(fn () => World::request(World::fields($w, ['status' => 'approved', 'requested_by' => $w['approver']]), $w['requester']));
    $missing = HrRefusals::capture(fn () => World::request(array_diff_key(World::fields($w), ['reason' => 1]), $w['requester']));

    expect($unknown->reason)->toBe(HrRefusal::Validation)
        ->and($unknown->context)->toBe(['fields' => ['status', 'requested_by']])
        ->and($missing->reason)->toBe(HrRefusal::Validation)
        ->and($missing->field)->toBe('reason')
        ->and(AttendanceSeed::count('attendance_corrections'))->toBe(0);
});

it('refuses a correction for a locked day and leaves nothing (AC-47)', function () {
    $w = World::make();
    AttendanceSeed::day($w['employee'], World::DATE, ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    $before = World::counts();

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request(World::fields($w), $w['requester']));

    expect(World::counts())->toBe($before);
});

it('judges the sequence the punches would leave at request time (AC-48)', function (array $changes, HrRefusal $reason) {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    $before = World::counts();

    HrRefusals::expect($reason, fn () => World::request(World::fields($w, ['changes' => $changes]), $w['requester']));

    expect(World::counts())->toBe($before);
})->with([
    'a second clock-in while a session is open' => [[['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T05:00:00Z']], HrRefusal::SequenceInvalid],
    'an add equal to a stored punch' => [[['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']], HrRefusal::DuplicatePunch],
    'a break end with no break' => [[['op' => 'add', 'type' => 'break_end', 'at' => '2026-03-02T05:00:00Z']], HrRefusal::SequenceInvalid],
]);

it('accepts a missing clock-out added to an open session, and a void that makes room for a different clock-in (AC-48)', function () {
    $w = World::make();
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    World::request(World::fields($w), $w['requester']);
    World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $in], ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:00:00Z']]]), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(2);
});

it('refuses the 51st punch row of a date, voided rows counted (AC-48, D-31)', function () {
    $w = World::make();

    // Fifty rows on the date: a session of 50 punches (clock-in, then 48 break punches, then clock-out).
    AttendanceSeed::punchRun($w['employee'], $w['branch'], World::DATE, '2026-03-02T03:30:00Z', 49);
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T10:00:00Z', World::DATE);

    expect(AttendanceSeed::count('attendance_records'))->toBe(50);

    // The 49 run ends with a break_end (even count -> at work); clock-in again is not valid, but the limit is judged first.
    HrRefusals::expect(HrRefusal::PunchLimit, fn () => World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T11:00:00Z']]]), $w['requester']));
});

it('accepts two conflicting pending requests for one date (AC-48)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]]), $w['requester']);
    World::request(World::fields($w, ['changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T12:30:00Z']]]), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(2);
});

it('asks the key at the branch it states, before any read (AC-11, D-44)', function () {
    $w = World::make();
    $before = World::counts();

    // A holder at the other branch, stating the branch of the correction.
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request(World::fields($w), $w['rival']));

    // No branch at all, and a malformed one.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request(array_diff_key(World::fields($w), ['branch_id' => 1]), $w['requester']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request(World::fields($w, ['branch_id' => 'not-a-branch']), $w['requester']));

    expect($refused->context)->toBe(['permission' => 'hr.attendance.request_corrections'])
        ->and(World::counts())->toBe($before);
});

it('locks the subject and the requester exclusively in ascending id order before reading any attendance row (Ruling 4)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::request(World::fields($w), $w['requester'])));

    $ids = [$w['employee'], $w['requester']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::SHARED);

    $records = array_values(array_filter($inside, static fn (string $sql): bool => str_contains($sql, '"attendance_records"') && str_starts_with($sql, 'select')));

    expect($records)->not->toBe([])
        ->and(array_values(array_filter($records, static fn (string $sql): bool => ! str_contains($sql, LockMarkingGrammar::SHARED))))->toBe([]);
});

it('persists neither the correction nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);

    expect(fn () => HrFailingAudit::during(fn () => World::request(World::fields($w), $w['requester'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    // The control: the same request without the forced failure persists both.
    World::request(World::fields($w), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});

/**
 * Seed the two Mondays and Tuesdays the neighbour cases share: the 2nd (the date corrected) holds a
 * session 20:00 to 23:00 local, the 3rd holds one from 08:00 to 17:00 local, as ids.
 *
 * @param  array<string, string>  $w
 * @return array{in: string, out: string, nextIn: string, nextOut: string}
 */
function attNeighbourDays(array $w, bool $nextOpen = false): array
{
    $punches = World::session($w['employee'], $w['branch'], '2026-03-02T14:30:00Z', '2026-03-02T17:30:00Z');

    return [
        'in' => $punches['in'],
        'out' => $punches['out'],
        'nextIn' => AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-03T02:30:00Z', '2026-03-03'),
        'nextOut' => $nextOpen ? '' : AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-03T11:30:00Z', '2026-03-03'),
    ];
}

it('refuses an added clock-out placed after the next date\'s clock-in, however the date alone reads (AC-48)', function () {
    $w = World::make();
    $p = attNeighbourDays($w, true);
    $before = World::counts();

    // The date alone would read in, out: valid. Across dates it is in, in, out, with the next date's session left open.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request(World::fields($w, ['changes' => [
        ['op' => 'void', 'record_id' => $p['out']],
        ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-03T04:30:00Z'],
    ]]), $w['requester']));

    expect(World::counts())->toBe($before);
});

it('refuses a void of a past date\'s clock-out that would leave an open session behind later sessions (AC-48)', function () {
    $w = World::make();
    $p = attNeighbourDays($w);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $p['out']]]]), $w['requester']));

    expect(World::counts())->toBe($before);
});

it('accepts a void of a clock-out that leaves the last session open when nothing follows the date (AC-48)', function () {
    $w = World::make();
    $alone = World::session($w['employee'], $w['branch'], '2026-03-02T14:30:00Z', '2026-03-02T17:30:00Z');

    World::request(World::fields($w, ['changes' => [['op' => 'void', 'record_id' => $alone['out']]]]), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);
});

it('accepts an added clock-out one millisecond before the next date\'s clock-in and refuses one at that instant (AC-48)', function () {
    $w = World::make();
    $p = attNeighbourDays($w);

    $at = static fn (string $instant): array => World::fields($w, ['changes' => [
        ['op' => 'void', 'record_id' => $p['out']],
        ['op' => 'add', 'type' => 'clock_out', 'at' => $instant],
    ]]);

    // Tie order counts: a clock-out at the clock-in's instant sorts after it.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($at('2026-03-03T02:30:00.000Z'), $w['requester']));
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($at('2026-03-03T02:30:00.001Z'), $w['requester']));

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(0);

    World::request($at('2026-03-03T02:29:59.999Z'), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);
});

it('refuses an added clock-in placed before the previous night session\'s clock-out, and accepts one after it (AC-48)', function () {
    $w = World::make();
    // The night session of the 1st: in 20:00 local, out 02:00 local on the 2nd (20:30Z on the 1st); the 2nd holds 09:00 to 17:00.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-01T14:30:00Z', '2026-03-01');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-01T20:30:00Z', '2026-03-01');
    World::session($w['employee'], $w['branch']);

    $adds = static fn (string $in, string $out): array => World::fields($w, ['changes' => [
        ['op' => 'add', 'type' => 'clock_in', 'at' => $in],
        ['op' => 'add', 'type' => 'clock_out', 'at' => $out],
    ]]);

    // 01:00 local on the 2nd is before the night session ended at 02:00; the date alone reads in, out, in, out.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($adds('2026-03-01T19:30:00Z', '2026-03-01T19:45:00Z'), $w['requester']));
    // Ending exactly at the night session's clock-out is still not strictly after it.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => World::request($adds('2026-03-01T20:00:00Z', '2026-03-01T20:30:00Z'), $w['requester']));

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(0);

    World::request($adds('2026-03-01T20:30:00.001Z', '2026-03-01T21:00:00Z'), $w['requester']);

    expect(AttendanceSeed::count('attendance_corrections'))->toBe(1);
});
