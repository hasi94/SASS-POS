<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, the basics (AC-28 to AC-32, AC-34,
| AC-44, AC-45)
|--------------------------------------------------------------------------
|
| What a clock event stores and answers, who may clock whom, the sources and
| terminals, the state machine with each refusal beside its correcting punch,
| breaks, the business date in the branch's own zone. The order of the checks is
| `RecordClockEventOrderTest`; replay, time, stale sessions and atomicity have
| their own files.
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

it('records a clock in as the spec states, answers it, refreshes the day and writes no audit row (AC-28)', function () {
    $w = World::make();

    $result = World::self($w, 'clock_in');

    expect(World::punches())->toHaveCount(1);

    $punch = World::punches()[0];

    expect($punch)->toMatchArray([
        'id' => $result->recordId, 'employee_id' => $w['worker'], 'branch_id' => $w['branch'], 'type' => 'clock_in',
        'punched_at' => '2026-03-02 03:30:00.000', 'business_date' => '2026-03-02', 'source' => 'web', 'terminal_id' => null,
        'time_source' => 'server', 'is_manual' => 0, 'entered_by' => $w['worker'], 'note' => null, 'created_at' => '2026-03-02 03:30:00.000',
    ])
        ->and($result->type)->toBe('clock_in')
        ->and($result->stateAfter)->toBe('in')
        ->and($result->businessDate)->toBe('2026-03-02')
        ->and($result->punchedAt)->toBe('2026-03-02T03:30:00.000Z')
        ->and($result->timeSource)->toBe('server')
        ->and($result->replayed)->toBeFalse()
        ->and(World::day($w['worker'], '2026-03-02'))->toMatchArray(['first_in' => '2026-03-02 03:30:00.000', 'worked_minutes' => 0, 'recalculated_at' => '2026-03-02 03:30:00.000'])
        // The punch is its own append-only log (D-14): no audit row.
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses the same request one second later as already_clocked_in, naming the open session\'s start (AC-28, AC-31)', function () {
    $w = World::make();
    World::self($w, 'clock_in');
    World::at('2026-03-02T03:30:01Z');

    $refused = World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    expect($refused->context)->toBe(['open_since' => '2026-03-02T03:30:00.000Z'])
        ->and(World::punches())->toHaveCount(1);
});

it('refuses a note, a terminal id in the body and any other field the event does not carry, writing nothing (AC-28, D-56)', function (array $extra, string $field) {
    $w = World::make();

    $refused = World::refused(HrRefusal::Validation, fn () => World::self($w, 'clock_in', $extra));

    expect($refused->context['fields'])->toBe([$field])
        ->and(World::punches())->toBe([]);
})->with([
    'a note' => [['note' => 'late bus'], 'note'],
    'a terminal id' => [['terminal_id' => '01HZZZZZZZZZZZZZZZZZZZZZZT'], 'terminal_id'],
    'an entered_by' => [['entered_by' => '01HZZZZZZZZZZZZZZZZZZZZZZT'], 'entered_by'],
]);

it('lets an employee clock themselves with clock, and another with clock_others, recording who entered it (AC-29)', function () {
    $w = World::make();

    $own = World::self($w, 'clock_in');
    $other = AttendanceSeed::employee('colleague');
    $theirs = World::send(World::web($other, $w['branch'], 'clock_in'), $w['manager']);

    $rows = array_column(World::punches(), null, 'id');

    expect($rows[$own->recordId]['entered_by'])->toBe($w['worker'])
        ->and($rows[$theirs->recordId])->toMatchArray(['employee_id' => $other, 'entered_by' => $w['manager']]);
});

it('refuses clock_others alone clocking oneself, and clock alone clocking another, as not_permitted (AC-29)', function () {
    $w = World::make();
    $colleague = AttendanceSeed::employee('colleague');

    $refusedSelf = World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($w['manager'], $w['branch'], 'clock_in'), $w['manager']));
    $refusedOther = World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($colleague, $w['branch'], 'clock_in'), $w['worker']));

    expect($refusedSelf->context)->toBe(['permission' => AttendancePermissions::ATTENDANCE_CLOCK])
        ->and($refusedOther->context)->toBe(['permission' => AttendancePermissions::ATTENDANCE_CLOCK_OTHERS])
        ->and(World::punches())->toBe([]);
});

it('requires the employee to exist and be live, and in an acting status (AC-29)', function () {
    $w = World::make();
    $ghost = AttendanceSeed::employee('ghost', ['deleted_at' => AttendanceSeed::NOW]);

    World::refused(HrRefusal::NotFound, fn () => World::send(World::web(strtoupper((string) Str::ulid()), $w['branch'], 'clock_in'), $w['manager']));
    World::refused(HrRefusal::NotFound, fn () => World::send(World::web($ghost, $w['branch'], 'clock_in'), $w['manager']));

    foreach (['on_leave', 'suspended', 'resigned', 'terminated'] as $status) {
        $someone = AttendanceSeed::employee('s-'.$status, ['status' => $status]);

        World::refused(HrRefusal::EmployeeNotActive, fn () => World::send(World::web($someone, $w['branch'], 'clock_in'), $w['manager']));
    }

    expect(World::punches())->toBe([]);
});

it('accepts an active and a probation employee with no profile, and the same request once the status is acting (AC-29)', function () {
    $w = World::make();
    $cashier = AttendanceSeed::employee('cashier', ['status' => 'probation']);
    $suspended = AttendanceSeed::employee('later', ['status' => 'suspended']);

    World::send(World::web($cashier, $w['branch'], 'clock_in'), $w['manager']);
    World::refused(HrRefusal::EmployeeNotActive, fn () => World::send(World::web($suspended, $w['branch'], 'clock_in'), $w['manager']));

    AttendanceSeed::connection()->table('employees')->where('id', $suspended)->update(['status' => 'active']);

    World::send(World::web($suspended, $w['branch'], 'clock_in'), $w['manager']);

    expect(World::punches())->toHaveCount(2);
});

it('records a till\'s own branch from its terminal, never the one the request names (AC-30)', function () {
    $w = World::make();

    $result = World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], $w['terminal']);

    expect(World::punches()[0])->toMatchArray(['id' => $result->recordId, 'branch_id' => $w['branch'], 'source' => 'pos_terminal', 'terminal_id' => $w['terminal'], 'time_source' => 'server']);

    // The same till, asked about another branch, is a mismatch and writes nothing.
    AttendanceSeed::grant($w['manager'], [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $w['other']);
    $colleague = AttendanceSeed::employee('colleague');

    World::refused(HrRefusal::BranchMismatch, fn () => World::send(['employee_id' => $colleague, 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['other']], $w['manager'], $w['terminal']));

    // The control: stating the terminal's own branch is accepted.
    World::send(['employee_id' => $colleague, 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['branch']], $w['manager'], $w['terminal']);

    expect(World::punches())->toHaveCount(2);
});

it('records the new branch of a terminal that was moved, and refuses a revoked or paused one (AC-30)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);

    AttendanceSeed::connection()->table('terminals')->where('id', $w['terminal'])->update(['branch_id' => $w['other']]);

    $moved = World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], $w['terminal']);

    expect(World::punches()[0]['branch_id'])->toBe($w['other'])
        ->and($moved->type)->toBe('clock_in');

    // A paused terminal's status is `inactive`; the authority does not tell it from a revoked one.
    foreach (['revoked', 'inactive'] as $status) {
        AttendanceSeed::connection()->table('terminals')->where('id', $w['terminal'])->update(['status' => $status]);

        // With a well-formed branch the actor holds the key at, the refusal is the terminal's own.
        World::refused(HrRefusal::TerminalNotActive, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_out', 'source' => 'pos_terminal', 'branch_id' => $w['other']], $w['worker'], $w['terminal']));

        // Without one, the event is asked at no branch: not_permitted, not terminal_not_active (AC-11).
        World::refused(HrRefusal::NotPermitted, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_out', 'source' => 'pos_terminal'], $w['worker'], $w['terminal']));
    }

    expect(World::punches())->toHaveCount(1);
});

it('refuses a pos_terminal event that comes with no terminal, and a web or mobile event that names one (AC-30)', function () {
    $w = World::make();

    World::refused(HrRefusal::Validation, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['branch']], $w['worker']));
    World::refused(HrRefusal::Validation, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in'), $w['worker'], $w['terminal']));
    World::refused(HrRefusal::Validation, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['source' => 'mobile']), $w['worker'], $w['terminal']));

    expect(World::punches())->toBe([]);
});

it('treats a web or mobile event with a missing or malformed branch as asked at no branch: not_permitted (AC-11, AC-30)', function (array $override) {
    $w = World::make();
    $body = ['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $w['branch']];
    $body = array_replace($body, $override);

    if (($override['branch_id'] ?? 0) === '(absent)') {
        unset($body['branch_id']);
    }

    World::refused(HrRefusal::NotPermitted, fn () => World::send($body, $w['worker']));

    expect(World::punches())->toBe([]);
})->with([
    'a missing branch' => [['branch_id' => '(absent)']],
    'a malformed branch' => [['branch_id' => 'nope']],
    'a null branch' => [['branch_id' => null]],
    'a branch that is a number' => [['branch_id' => 12]],
]);

it('refuses every source but pos_terminal, web and mobile as validation (AC-30)', function (string $source) {
    $w = World::make();

    World::refused(HrRefusal::Validation, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['source' => $source]), $w['worker']));
})->with(['manual', 'system', 'biometric', 'import', 'carrier-pigeon', 'WEB']);

it('requires an existing, active branch for a web event, and succeeds once it is reactivated (AC-30)', function () {
    $w = World::make();
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $inactive);

    World::refused(HrRefusal::ReferenceInactive, fn () => World::self(['worker' => $w['worker'], 'branch' => $inactive], 'clock_in'));

    AttendanceSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);

    World::self(['worker' => $w['worker'], 'branch' => $inactive], 'clock_in');

    expect(World::punches())->toHaveCount(1);
});

it('refuses a branch the directory does not know, to a holder of the key at every branch, as reference_not_found (AC-30)', function () {
    $w = World::make();
    $everywhere = AttendanceSeed::employee('area-manager');
    AttendanceSeed::grant($everywhere, [AttendancePermissions::ATTENDANCE_CLOCK]);

    World::refused(HrRefusal::ReferenceNotFound, fn () => World::send(World::web($everywhere, strtoupper((string) Str::ulid()), 'clock_in'), $everywhere));
});

it('refuses each wrong next punch with its own reason and accepts the single correcting punch (AC-31, AC-44)', function () {
    $w = World::make();

    // Out: only a clock in. Each other type is not_clocked_in, nothing written.
    foreach (['clock_out', 'break_start', 'break_end'] as $type) {
        World::refused(HrRefusal::NotClockedIn, fn () => World::self($w, $type));
    }

    World::self($w, 'clock_in');
    World::at('2026-03-02T04:00:00Z');

    // In: break_end is not_on_break and clock_in is already_clocked_in; the correcting punch is a break start.
    World::refused(HrRefusal::NotOnBreak, fn () => World::self($w, 'break_end'));
    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));
    World::self($w, 'break_start');
    World::at('2026-03-02T04:30:00Z');

    // On a break: another break start is already_on_break; the correcting punch is the break end.
    World::refused(HrRefusal::AlreadyOnBreak, fn () => World::self($w, 'break_start'));
    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));
    World::self($w, 'break_end');
    World::at('2026-03-02T11:30:00Z');

    World::self($w, 'clock_out');

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out']);
});

it('allows a second session on the same business date after the first closes (AC-31, D-35)', function () {
    $w = World::make();

    World::self($w, 'clock_in');
    World::at('2026-03-02T05:30:00Z');
    World::self($w, 'clock_out');
    World::at('2026-03-02T07:30:00Z');
    World::self($w, 'clock_in');

    expect(array_column(World::punches(), 'business_date'))->toBe(['2026-03-02', '2026-03-02', '2026-03-02']);
});

it('ends a break implicitly at the clock-out, counts it, and refuses a break end afterwards (AC-45, D-10)', function () {
    $w = World::make();
    World::self($w, 'clock_in');
    World::at('2026-03-02T07:30:00Z');
    World::self($w, 'break_start');
    World::at('2026-03-02T08:00:00Z');
    World::self($w, 'clock_out');

    // No break_end punch exists, and the half hour of break is in the day's break minutes.
    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-02'))->toMatchArray(['break_minutes' => 30, 'worked_minutes' => 240]);

    World::at('2026-03-02T08:01:00Z');

    World::refused(HrRefusal::NotClockedIn, fn () => World::self($w, 'break_end'));
});

it('allows several breaks in one session, each with the session\'s business date (AC-44)', function () {
    $w = World::make();
    World::self($w, 'clock_in');

    foreach (['04:00', '06:00'] as $start) {
        World::at("2026-03-02T{$start}:00Z");
        World::self($w, 'break_start');
        World::at(str_replace(':00:00', ':15:00', "2026-03-02T{$start}:00Z"));
        World::self($w, 'break_end');
    }

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'break_start', 'break_end'])
        ->and(array_unique(array_column(World::punches(), 'business_date')))->toBe(['2026-03-02']);
});

it('refuses an event at another branch than the open session\'s, and accepts it at the session\'s (AC-32)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);
    World::self($w, 'clock_in');
    World::at('2026-03-02T04:00:00Z');

    foreach (['break_start', 'clock_out'] as $type) {
        World::refused(HrRefusal::BranchMismatch, fn () => World::self(['worker' => $w['worker'], 'branch' => $w['other']], $type));
    }

    expect(World::punches())->toHaveCount(1);

    World::self($w, 'break_start');

    // Only after the session at A closes may one begin at B.
    World::self($w, 'clock_out');
    World::at('2026-03-02T04:30:00Z');
    World::self(['worker' => $w['worker'], 'branch' => $w['other']], 'clock_in');

    expect(array_column(World::punches(), 'branch_id'))->toBe([$w['branch'], $w['branch'], $w['branch'], $w['other']]);
});

it('gives a clock-in the date of the instant in the branch zone, to the second at the boundary (AC-34)', function (string $instant, string $date) {
    $w = World::make();
    World::at($instant);

    expect(World::self($w, 'clock_in')->businessDate)->toBe($date)
        ->and(World::punches()[0]['business_date'])->toBe($date);
})->with([
    'the last second of the day at UTC+05:30' => ['2026-03-01T18:29:59Z', '2026-03-01'],
    'the first second of the next' => ['2026-03-01T18:30:00Z', '2026-03-02'],
]);

it('gives every later punch of a session the clock-in\'s date, across midnight (AC-34)', function () {
    $w = World::make();
    World::at('2026-03-01T16:30:00Z');
    World::self($w, 'clock_in');
    // 01:30 the next local day.
    World::at('2026-03-01T20:00:00Z');
    World::self($w, 'break_start');
    World::at('2026-03-01T20:30:00Z');
    World::self($w, 'break_end');
    World::at('2026-03-02T01:30:00Z');
    $out = World::self($w, 'clock_out');

    expect($out->businessDate)->toBe('2026-03-01')
        ->and(array_unique(array_column(World::punches(), 'business_date')))->toBe(['2026-03-01']);
});

it('gives the same instant the date of each branch\'s own zone, and is independent of the process zone (AC-34)', function () {
    $w = World::make();
    $london = AttendanceSeed::branch('Europe/London');
    $auckland = AttendanceSeed::branch('Pacific/Auckland');
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $london);
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $auckland);
    $other = AttendanceSeed::employee('other');
    AttendanceSeed::grant($other, [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $london);
    AttendanceSeed::grant($other, [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $auckland);

    $previous = date_default_timezone_get();
    $dates = [];

    try {
        foreach (['UTC', 'Pacific/Kiritimati'] as $processZone) {
            // The clock is stood still first, under UTC, so the instant is the same whatever zone the process runs in.
            date_default_timezone_set('UTC');

            // 2026-03-01T18:30:00Z: 18:30 in London, 07:30 the next day in Auckland (UTC+13 in March).
            World::at('2026-03-01T18:30:00Z');

            date_default_timezone_set($processZone);

            foreach (['london' => $london, 'auckland' => $auckland] as $name => $branch) {
                $employee = AttendanceSeed::employee("{$name}-{$processZone}");
                $dates[$processZone][$name] = World::send(World::web($employee, $branch, 'clock_in'), $other)->businessDate;
            }
        }
    } finally {
        date_default_timezone_set($previous);
    }

    expect($dates['UTC'])->toBe(['london' => '2026-03-01', 'auckland' => '2026-03-02'])
        ->and($dates['Pacific/Kiritimati'])->toBe($dates['UTC']);
});

it('fails closed on a branch with an unreadable zone: an error, nothing written, never a fallback to UTC (AC-34)', function () {
    $w = World::make();
    $bad = AttendanceSeed::branch('Mars/Olympus_Mons');
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $bad);

    expect(fn () => World::self(['worker' => $w['worker'], 'branch' => $bad], 'clock_in'))->toThrow(LogicException::class)
        ->and(World::punches())->toBe([])
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
});

it('lets a stranger to the shop - an id that is no employee - do nothing, and tells it nothing (AC-11)', function () {
    $w = World::make();

    World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in'), strtoupper((string) Str::ulid())));
    World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in'), null));

    expect(World::punches())->toBe([]);
});
