<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrection;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrectionHandler;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecord;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecordHandler;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrections;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrectionsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecords;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - the seven lists and the by-id reads (AC-20, AC-26, AC-42, AC-53,
| AC-54, AC-66, AC-75)
|--------------------------------------------------------------------------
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
 * Three rows in every list, seeded directly, and a viewer holding every read key.
 *
 * @return array<string, mixed>
 */
function qa41qWorld(): array
{
    $w = AttendanceClockWorld::make('2026-03-10 03:00:00.000');
    $viewer = AttendanceSeed::actor('qa41q-viewer', [AttendancePermissions::ATTENDANCE_VIEW, AttendancePermissions::SHIFTS_VIEW]);
    $e = [AttendanceSeed::employee('qa-e1'), AttendanceSeed::employee('qa-e2'), AttendanceSeed::employee('qa-e3')];
    $b = $w['branch'];
    $o = $w['other'];

    $shifts = [
        AttendanceSeed::shift('LS-A', ['name' => 'Alpha early', 'branch_id' => null]),
        AttendanceSeed::shift('LS-B', ['name' => 'Beta 100% late', 'branch_id' => $b, 'is_active' => false]),
        AttendanceSeed::shift('LS-C', ['name' => 'GAMMA_x', 'branch_id' => $o]),
    ];

    $assignments = [
        AttendanceSeed::assignment($e[0], $shifts[0], ['effective_from' => '2026-01-01', 'effective_to' => '2026-01-31']),
        AttendanceSeed::assignment($e[0], $shifts[1], ['effective_from' => '2026-02-01', 'effective_to' => '2026-02-28']),
        AttendanceSeed::assignment($e[0], $shifts[2], ['effective_from' => '2026-03-01']),
    ];

    // Three open sessions at different instants (the first two stale at the clock 2026-03-10 03:00Z, the last live), and a closed one.
    AttendanceSeed::punch($e[0], $b, 'clock_in', '2026-03-05T01:00:00Z', '2026-03-05');
    AttendanceSeed::punch($e[0], $b, 'break_start', '2026-03-05T01:10:00Z', '2026-03-05');
    AttendanceSeed::punch($e[0], $b, 'break_end', '2026-03-05T01:20:00Z', '2026-03-05');
    AttendanceSeed::punch($e[1], $o, 'clock_in', '2026-03-05T01:00:00Z', '2026-03-05');
    AttendanceSeed::punch($e[2], $b, 'clock_in', '2026-03-10T01:00:00Z', '2026-03-10');

    $corrections = [
        AttendanceSeed::correction($e[0], $b, $e[1], '2026-03-02', ['requested_at' => '2026-03-03 01:00:00.000', 'status' => 'pending']),
        AttendanceSeed::correction($e[1], $o, $e[0], '2026-03-03', ['requested_at' => '2026-03-03 02:00:00.000', 'status' => 'rejected', 'decided_by' => $e[2], 'decided_at' => '2026-03-04 00:00:00.000', 'decision_note' => 'No.']),
        AttendanceSeed::correction($e[2], $b, $e[0], '2026-03-04', ['requested_at' => '2026-03-03 03:00:00.000', 'status' => 'pending']),
    ];

    $days = [
        AttendanceSeed::day($e[0], '2026-03-02', ['status' => 'present']),
        AttendanceSeed::day($e[1], '2026-03-02', ['status' => 'late']),
        AttendanceSeed::day($e[0], '2026-03-03', ['status' => 'absent', 'needs_review' => true, 'review_reason' => 'missed_clock_out']),
        // No stored flag, but this date holds the employee's open session, stale at the clock: the effective flag is on.
        AttendanceSeed::day($e[0], '2026-03-05', ['status' => 'present']),
    ];

    $overtime = [
        AttendanceSeed::overtime($e[0], '2026-03-02', $days[0], $b, ['status' => 'pending']),
        AttendanceSeed::overtime($e[1], '2026-03-02', $days[1], $o, ['status' => 'approved', 'approved_by' => $e[2], 'approved_at' => '2026-03-04 00:00:00.000']),
        AttendanceSeed::overtime($e[0], '2026-03-03', $days[2], $b, ['status' => 'rejected', 'rejected_by' => $e[2], 'rejected_at' => '2026-03-04 00:00:00.000', 'decision_note' => 'No.']),
    ];

    return compact('w', 'viewer', 'e', 'b', 'o', 'shifts', 'assignments', 'corrections', 'days', 'overtime');
}

/**
 * Every list as a callable of (viewer, size, cursor, filters), with the ids its three seeded rows come in, in the order the spec fixes.
 *
 * @param  array<string, mixed>  $x
 * @return array<string, array{0: callable(string, mixed, mixed, array<array-key, mixed>): Page, 1: callable(array<string, mixed>): string, 2: int}>
 */
function qa41qLists(array $x): array
{
    $handler = static fn (string $class, object $query): Page => app($class)->handle($query);

    return [
        'shifts' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListShiftsHandler::class, new ListShifts($f, $size, $cursor, $a)),
            static fn (array $item): string => (string) $item['code'],
            3,
        ],
        'assignments' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListShiftAssignmentsHandler::class, new ListShiftAssignments($x['e'][0], $f, $size, $cursor, $a)),
            static fn (array $item): string => (string) $item['id'],
            3,
        ],
        'records' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListAttendanceRecordsHandler::class, new ListAttendanceRecords($x['e'][0], $f + ['from' => '2026-03-01', 'to' => '2026-03-31'], $size, $cursor, $a)),
            static fn (array $item): string => (string) $item['id'],
            3,
        ],
        'open sessions' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListOpenSessionsHandler::class, new ListOpenSessions($f, $size, $cursor, $a)),
            static fn (array $item): string => $item['employee_id'].'@'.$item['since'],
            3,
        ],
        'corrections' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListCorrectionsHandler::class, new ListCorrections($f, $size, $cursor, $a)),
            static fn (array $item): string => (string) $item['id'],
            3,
        ],
        'days' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListAttendanceDaysHandler::class, new ListAttendanceDays($f, $size, $cursor, $a)),
            static fn (array $item): string => $item['business_date'].'/'.$item['employee_id'],
            4,
        ],
        'overtime' => [
            fn (string $a, mixed $size, mixed $cursor, array $f) => $handler(ListOvertimeRecordsHandler::class, new ListOvertimeRecords($f, $size, $cursor, $a)),
            static fn (array $item): string => (string) $item['id'],
            3,
        ],
    ];
}

it('walks each list a page at a time, once per row and in a stable order, with no cursor on the last page (AC-75)', function () {
    $x = qa41qWorld();

    foreach (qa41qLists($x) as $name => [$list, $key, $count]) {
        $whole = array_map($key, $list($x['viewer'], 50, null, [])->items);
        $walked = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $list($x['viewer'], 1, $cursor, []);
            $walked = [...$walked, ...array_map($key, $page->items)];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 20);

        expect($whole)->toHaveCount($count, $name)
            ->and($walked)->toBe($whole, $name)
            ->and(count(array_unique($whole)))->toBe($count, $name);
    }
});

it('refuses a page size outside 1 to 200 and anything that is not an integer, never clamping it (AC-75)', function () {
    $x = qa41qWorld();

    foreach (qa41qLists($x) as $name => [$list]) {
        foreach ([0, -1, 201, 100000, '10', 1.5, true, [], 'many'] as $size) {
            HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => $list($x['viewer'], $size, null, []), $name.' '.json_encode($size));
        }

        expect($list($x['viewer'], 1, null, [])->items)->toHaveCount(1, $name)
            ->and($list($x['viewer'], 200, null, [])->items)->not->toBe([], $name)
            // The default is 50 when none is asked.
            ->and($list($x['viewer'], null, null, [])->items)->not->toBe([], $name);
    }
});

it('refuses a cursor that is garbage, from another list or altered, and does not repair it (AC-75)', function () {
    $x = qa41qWorld();
    $lists = qa41qLists($x);
    $cursors = [];

    foreach ($lists as $name => [$list]) {
        $cursors[$name] = $list($x['viewer'], 1, null, [])->nextCursor;

        expect($cursors[$name])->not->toBeNull($name);
    }

    foreach ($lists as $name => [$list]) {
        foreach (['', 'garbage', '!!!', str_repeat('a', 4000), 12345, ['x']] as $bad) {
            HrRefusals::expect(HrRefusal::CursorInvalid, fn () => $list($x['viewer'], 1, $bad, []), $name.' '.json_encode($bad));
        }

        foreach ($cursors as $from => $cursor) {
            if ($from !== $name) {
                HrRefusals::expect(HrRefusal::CursorInvalid, fn () => $list($x['viewer'], 1, $cursor, []), "{$from} cursor into {$name}");
            }
        }

        $own = (string) $cursors[$name];
        $altered = substr($own, 0, -2).(str_ends_with($own, 'AA') ? 'BB' : 'AA');

        if ($altered !== $own) {
            // An altered cursor is refused, or it decodes to another valid key: never an error of another kind.
            try {
                $list($x['viewer'], 1, $altered, []);
            } catch (HrRefused $refusal) {
                expect($refusal->reason)->toBe(HrRefusal::CursorInvalid, $name);
            }
        }
    }
});

it('refuses unknown filters and windows that are reversed, over 366 days or not real dates (AC-75)', function () {
    $x = qa41qWorld();

    foreach (qa41qLists($x) as $name => [$list]) {
        HrRefusals::expect(HrRefusal::Validation, fn () => $list($x['viewer'], 5, null, ['colour' => 'red']), $name);
    }

    foreach (['records', 'assignments', 'corrections', 'overtime', 'days'] as $name) {
        $list = qa41qLists($x)[$name][0];

        HrRefusals::expect(HrRefusal::DateOrder, fn () => $list($x['viewer'], 5, null, ['from' => '2026-03-06', 'to' => '2026-03-05']), $name);
        HrRefusals::expect(HrRefusal::RangeInvalid, fn () => $list($x['viewer'], 5, null, ['from' => '2025-03-08', 'to' => '2026-03-09']), $name);
        HrRefusals::expect(HrRefusal::Validation, fn () => $list($x['viewer'], 5, null, ['from' => '2026-02-30', 'to' => '2026-03-09']), $name);

        // 366 days both ends counted is the longest accepted.
        expect($list($x['viewer'], 5, null, ['from' => '2025-03-09', 'to' => '2026-03-09']))->toBeInstanceOf(Page::class);
    }
});

it('filters each list as the spec says (AC-20, AC-53, AC-54, AC-66)', function () {
    $x = qa41qWorld();
    $lists = qa41qLists($x);
    $ids = static fn (string $name, array $filters) => array_map($lists[$name][1], $lists[$name][0]($x['viewer'], 50, null, $filters)->items);

    // Shifts: a name contains is case-insensitive and takes % and _ literally; is_active and branch.
    expect($ids('shifts', ['name' => 'ALPHA']))->toBe(['LS-A'])
        ->and($ids('shifts', ['name' => '100%']))->toBe(['LS-B'])
        ->and($ids('shifts', ['name' => '%']))->toBe(['LS-B'])
        ->and($ids('shifts', ['name' => '_']))->toBe(['LS-C'])
        ->and($ids('shifts', ['name' => 'gamma_x']))->toBe(['LS-C'])
        ->and($ids('shifts', ['is_active' => false]))->toBe(['LS-B'])
        ->and($ids('shifts', ['is_active' => true]))->toBe(['LS-A', 'LS-C'])
        ->and($ids('shifts', ['branch_id' => $x['o']]))->toBe(['LS-C']);

    // Assignments: ordered by effective_from; a date window keeps the assignments that overlap it.
    expect($ids('assignments', []))->toBe($x['assignments'])
        ->and($ids('assignments', ['from' => '2026-02-15', 'to' => '2026-02-20']))->toBe([$x['assignments'][1]]);

    // Open sessions: stale only, and one branch.
    $sessions = static fn (array $f) => array_map(static fn (array $i): string => $i['employee_id'], $lists['open sessions'][0]($x['viewer'], 50, null, $f)->items);

    expect($sessions(['stale_only' => true]))->not->toContain($x['e'][2])
        ->and($sessions(['stale_only' => true]))->toContain($x['e'][0])
        ->and($sessions(['branch_id' => $x['o']]))->toBe([$x['e'][1]])
        ->and($sessions(['stale_only' => false]))->toContain($x['e'][2]);

    // Corrections and overtime: by employee, branch, status and window.
    expect($ids('corrections', ['status' => 'pending']))->toBe([$x['corrections'][0], $x['corrections'][2]])
        ->and($ids('corrections', ['employee_id' => $x['e'][1]]))->toBe([$x['corrections'][1]])
        ->and($ids('corrections', ['branch_id' => $x['o']]))->toBe([$x['corrections'][1]])
        ->and($ids('corrections', ['from' => '2026-03-03', 'to' => '2026-03-03']))->toBe([$x['corrections'][1]])
        ->and($ids('overtime', ['status' => 'approved']))->toBe([$x['overtime'][1]])
        ->and($ids('overtime', ['employee_id' => $x['e'][0]]))->toBe([$x['overtime'][0], $x['overtime'][2]])
        ->and($ids('overtime', ['branch_id' => $x['b'], 'status' => 'rejected']))->toBe([$x['overtime'][2]]);

    // Days: by employee, status and the effective review flag.
    $days = static fn (array $f) => $ids('days', $f);

    expect($days(['status' => 'late']))->toBe(['2026-03-02/'.$x['e'][1]])
        ->and($days(['needs_review' => true]))->toBe(['2026-03-03/'.$x['e'][0], '2026-03-05/'.$x['e'][0]])
        ->and($days(['needs_review' => false]))->toBe(['2026-03-02/'.$x['e'][0], '2026-03-02/'.$x['e'][1]])
        ->and($days(['employee_id' => $x['e'][0], 'from' => '2026-03-03']))->toBe(['2026-03-03/'.$x['e'][0], '2026-03-05/'.$x['e'][0]]);

    foreach (['status' => 'sleeping', 'needs_review' => 'maybe', 'employee_id' => 'nope'] as $field => $value) {
        HrRefusals::expect(HrRefusal::Validation, fn () => $days([$field => $value]), $field);
    }
});

it('refuses every read to a caller without its key before looking, and answers a known and an unknown id alike (AC-11, AC-41)', function () {
    $x = qa41qWorld();
    $clocker = $x['w']['worker'];

    $reads = [
        'GetShift' => fn (?string $a, string $id) => app(GetShiftHandler::class)->handle(new GetShift($id, $a)),
        'GetCorrection' => fn (?string $a, string $id) => app(GetCorrectionHandler::class)->handle(new GetCorrection($id, $a)),
        'GetAttendanceDay' => fn (?string $a, string $id) => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $a)),
        'GetOvertimeRecord' => fn (?string $a, string $id) => app(GetOvertimeRecordHandler::class)->handle(new GetOvertimeRecord($id, $a)),
    ];
    $known = ['GetShift' => $x['shifts'][0], 'GetCorrection' => $x['corrections'][0], 'GetAttendanceDay' => $x['days'][0], 'GetOvertimeRecord' => $x['overtime'][0]];

    foreach ($reads as $name => $read) {
        foreach ([$clocker, $x['w']['manager'], null, strtoupper((string) Str::ulid())] as $caller) {
            $a = HrRefusals::expect(HrRefusal::NotPermitted, fn () => $read($caller, $known[$name]), $name);
            $b = HrRefusals::expect(HrRefusal::NotPermitted, fn () => $read($caller, strtoupper((string) Str::ulid())), $name);

            expect($a->getMessage())->toBe($b->getMessage());
        }

        // The viewer finds the known row and is told "not found" for an unknown one; a malformed id is a validation refusal.
        $found = $read($x['viewer'], $known[$name]);

        expect($found)->not->toBeNull();
        HrRefusals::expect(HrRefusal::NotFound, fn () => $read($x['viewer'], strtoupper((string) Str::ulid())), $name);
        HrRefusals::expect(HrRefusal::Validation, fn () => $read($x['viewer'], 'nope'), $name);
    }

    foreach (qa41qLists($x) as $name => [$list]) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => $list($clocker, 5, null, []), $name);
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => $list(strtoupper((string) Str::ulid()), 5, null, []), $name);
    }
});

it('shows a voided punch flagged and never hides it, and reports the open session of an employee whose clock-out was voided (AC-42, AC-53)', function () {
    $w = AttendanceClockWorld::make('2026-03-10 03:00:00.000');
    $viewer = AttendanceSeed::actor('qa41q-viewer-two', [AttendancePermissions::ATTENDANCE_VIEW]);
    $employee = AttendanceSeed::employee('voided-one');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $out = AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    $sessions = static fn (): array => array_map(static fn (array $i): string => $i['employee_id'], app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], null, null, $viewer))->items);

    expect($sessions())->not->toContain($employee);

    $correction = AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-02');
    AttendanceSeed::void($out, $correction, $w['manager']);

    $rows = app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($employee, ['from' => '2026-03-02', 'to' => '2026-03-02'], null, null, $viewer))->items;

    expect($sessions())->toContain($employee)
        ->and(array_column($rows, 'voided'))->toBe([false, true])
        ->and($rows[1]['void_correction_id'])->toBe($correction)
        ->and($rows[0]['void_correction_id'])->toBeNull();
});
