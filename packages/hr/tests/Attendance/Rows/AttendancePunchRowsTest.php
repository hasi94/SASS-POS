<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Rows;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\CorrectionChanges;
use Flexipos\Hr\Attendance\Rules\CorrectionDay;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 13 - the punch gateway (AC-5, AC-37, AC-38, Ruling 4)
|--------------------------------------------------------------------------
|
| Append-only is a property of the class, not of its callers: it has no method
| that updates or removes a punch. What it does have is proved here: effective
| punches are those with no void; the reads that count (the limit, the unique
| key) include the voided ones; the neighbour reads return exactly what a
| candidate's predecessor, successor and session start are chosen from; and each
| write-path read is a locking read while each plain read is not.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function attPunchRows(): PunchRows
{
    return app(PunchRows::class);
}

/**
 * @param  list<object>  $rows
 * @return list<string>
 */
function attPunchTypes(array $rows): array
{
    return array_map(static fn (object $row): string => $row->type, $rows);
}

it('has no method that updates or removes a punch (AC-5)', function () {
    $names = array_map(static fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(PunchRows::class))->getMethods(ReflectionMethod::IS_PUBLIC));

    expect($names)->toContain('insert')
        ->and(array_values(array_filter($names, static fn (string $name): bool => preg_match('/update|delete|remove|destroy|truncate|upsert|void/i', $name) === 1)))->toBe([]);
});

it('reads the effective punches only, with voided ones left out and reported as voided where the day is read whole (AC-42, AC-55)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $in = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $out = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');
    AttendanceSeed::void($out, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02'), $employee);

    $whole = AttendanceSeed::connection()->transaction(fn () => attPunchRows()->forDateShared($employee, '2026-03-02'));

    $voidedFlags = array_map(static fn (object $row): bool => $row->voided_at !== null, $whole);
    $correctionFlags = array_map(static fn (object $row): bool => $row->void_correction_id !== null, $whole);
    $effective = array_map(static fn (Punch $punch): string => $punch->id ?? '', attPunchRows()->effectivePunches($whole));

    expect(array_map(static fn (object $row): string => (string) $row->id, $whole))->toBe([$in, $out]);
    expect($voidedFlags)->toBe([false, true]);
    expect($correctionFlags)->toBe([false, true]);
    expect($effective)->toBe([$in]);
});

it('counts every punch row of a date for the limit, voided ones included, and only that employee\'s and date\'s (AC-38)', function () {
    $employee = AttendanceSeed::employee('worker');
    $other = AttendanceSeed::employee('other');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $out = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-03T03:30:00Z', '2026-03-03');
    AttendanceSeed::punch($other, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::void($out, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02'), $employee);

    $count = AttendanceSeed::connection()->transaction(fn () => attPunchRows()->countForDateShared($employee, '2026-03-02'));

    expect($count)->toBe(2);
});

it('finds the punch holding the unique key, a voided one included, and no other type or instant (AC-38)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $out = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:30:00.250Z', '2026-03-02');
    AttendanceSeed::void($out, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02'), $employee);

    $find = static function (PunchType $type, string $iso) use ($employee): ?string {
        $row = AttendanceSeed::connection()->transaction(fn () => attPunchRows()->byKeyShared($employee, $type, AttendanceSeed::ms($iso)));

        return $row === null ? null : (string) $row->id;
    };

    expect($find(PunchType::ClockOut, '2026-03-02T11:30:00.250Z'))->toBe($out);
    expect($find(PunchType::ClockIn, '2026-03-02T11:30:00.250Z'))->toBeNull();
    expect($find(PunchType::ClockOut, '2026-03-02T11:30:00.251Z'))->toBeNull();
});

it('answers a punch by id, voided or not, to the replay lookup (AC-37)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $id = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::void($id, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02'), $employee);

    $unlocked = attPunchRows()->byIdUnlocked($id);
    $shared = AttendanceSeed::connection()->transaction(fn () => attPunchRows()->byIdShared($id));

    expect($unlocked === null ? null : (string) $unlocked->employee_id)->toBe($employee);
    expect(attPunchRows()->byIdUnlocked(strtoupper((string) Str::ulid())))->toBeNull();
    expect($shared === null ? null : (string) $shared->id)->toBe($id);
});

it('returns the neighbours of an instant: effective only, at or before and at or after, nearest first (Ruling 7)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T05:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_end', '2026-03-02T05:30:00Z', '2026-03-02');
    $voided = AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T06:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T09:00:00Z', '2026-03-02');
    // Voided punches on both sides of the instant: a clock-in (the session start must not be it) and a break end.
    $voidedClockIn = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T05:20:00Z', '2026-03-02');
    $voidedBreakEnd = AttendanceSeed::punch($employee, $branch, 'break_end', '2026-03-02T05:40:00Z', '2026-03-02');
    $correction = AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02');
    foreach ([$voided, $voidedClockIn, $voidedBreakEnd] as $record) {
        AttendanceSeed::void($record, $correction, $employee);
    }
    // Another employee's punches never appear.
    AttendanceSeed::punch(AttendanceSeed::employee('other'), $branch, 'clock_in', '2026-03-02T05:15:00Z', '2026-03-02');

    [$before, $after, $session] = AttendanceSeed::connection()->transaction(fn (): array => [
        attPunchRows()->effectiveAtOrBeforeShared($employee, AttendanceSeed::ms('2026-03-02T05:45:00Z')),
        attPunchRows()->effectiveAtOrAfterShared($employee, AttendanceSeed::ms('2026-03-02T05:45:00Z')),
        attPunchRows()->latestEffectiveClockInAtOrBeforeShared($employee, AttendanceSeed::ms('2026-03-02T05:45:00Z')),
    ]);

    // Latest first before the instant; earliest first after it; the three voided punches are in none of them.
    $beforeIds = array_map(static fn (object $row): string => (string) $row->id, $before);

    expect(attPunchTypes($before))->toBe(['break_end', 'break_start', 'clock_in']);
    expect(attPunchTypes($after))->toBe(['clock_out']);
    expect($session === null ? null : (string) $session->punched_at)->toBe('2026-03-02 03:00:00.000');
    expect(array_values(array_intersect($beforeIds, [$voidedClockIn, $voidedBreakEnd, $voided])))->toBe([]);
});

it('includes the punches at the very instant on both sides, so ties are seen whole (AC-35)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T05:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T05:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T05:00:00Z', '2026-03-02');

    [$before, $after, $session] = AttendanceSeed::connection()->transaction(fn (): array => [
        attPunchRows()->effectiveAtOrBeforeShared($employee, AttendanceSeed::ms('2026-03-02T05:00:00Z')),
        attPunchRows()->effectiveAtOrAfterShared($employee, AttendanceSeed::ms('2026-03-02T05:00:00Z')),
        attPunchRows()->latestEffectiveClockInAtOrBeforeShared($employee, AttendanceSeed::ms('2026-03-02T05:00:00Z')),
    ]);

    expect(attPunchTypes($before))->toContain('clock_in', 'break_start', 'clock_out');
    expect(attPunchTypes($after))->toContain('clock_in', 'break_start', 'clock_out');
    expect($session === null ? null : (string) $session->type)->toBe('clock_in');
});

it('hands the pure rules a stored punch with its type, instant to the millisecond, branch, source and id (Ruling 8)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $id = AttendanceSeed::punch($employee, $branch, 'break_end', '2026-03-02T05:30:00.125Z', '2026-03-02', ['source' => 'pos_terminal']);

    $punch = attPunchRows()->punchOf((object) AttendanceSeed::row('attendance_records', $id));

    expect($punch->type)->toBe(PunchType::BreakEnd)
        ->and($punch->at)->toBe(AttendanceSeed::ms('2026-03-02T05:30:00.125Z'))
        ->and($punch->branchId)->toBe($branch)
        ->and($punch->source)->toBe(PunchSource::PosTerminal)
        ->and($punch->id)->toBe($id);
});

it('reads the latest effective punches of an employee, and the latest clock-in, with no lock (AC-41)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T03:30:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T11:30:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');

    $log = AttendanceLockProbe::during(function () use ($employee, &$latest, &$clockIn): void {
        $latest = attPunchRows()->latestEffectiveUnlocked($employee);
        $clockIn = attPunchRows()->latestEffectiveClockInUnlocked($employee);
    });

    $locking = array_values(array_filter($log, static fn (string $sql): bool => str_contains($sql, LockMarkingGrammar::FOR_UPDATE) || str_contains($sql, LockMarkingGrammar::SHARED)));

    expect(attPunchTypes($latest))->toBe(['clock_in', 'clock_out', 'clock_in']);
    expect($clockIn === null ? null : (string) $clockIn->business_date)->toBe('2026-03-02');
    expect($locking)->toBe([]);
});

it('issues a locking read for every write-path read (Ruling 4)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $id = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $rows = attPunchRows();
    $at = AttendanceSeed::ms('2026-03-02T03:30:00Z');

    $log = AttendanceLockProbe::during(function () use ($rows, $employee, $id, $at): void {
        AttendanceSeed::connection()->transaction(function () use ($rows, $employee, $id, $at): void {
            $rows->byIdShared($id);
            $rows->byKeyShared($employee, PunchType::ClockIn, $at);
            $rows->countForDateShared($employee, '2026-03-02');
            $rows->forDateShared($employee, '2026-03-02');
            $rows->effectiveAtOrBeforeShared($employee, $at);
            $rows->effectiveAtOrAfterShared($employee, $at);
            $rows->latestEffectiveClockInAtOrBeforeShared($employee, $at);
            $rows->effectiveOutsideDateAtOrBeforeShared($employee, '2026-03-03', $at);
            $rows->effectiveOutsideDateAtOrAfterShared($employee, '2026-03-03', $at);
        });
    });

    $reads = AttendanceLockProbe::inTransaction($log);

    expect($reads)->toHaveCount(9);

    foreach ($reads as $sql) {
        expect($sql)->toContain(LockMarkingGrammar::SHARED);
    }
});

it('reads the effective punches of other business dates beside an instant, whatever their date says, and none of the date itself (AC-48)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    // The night session of the 1st ends on the 2nd's calendar day; the date itself holds a session; the 3rd has a clock-in.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T14:30:00Z', '2026-03-01');
    $nightOut = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T20:30:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');
    $next = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-03T02:30:00Z', '2026-03-03');
    $voidedLater = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T22:00:00Z', '2026-03-03');
    AttendanceSeed::void($voidedLater, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-03'), $employee);
    // Another employee's punch beside the instant is never read.
    AttendanceSeed::punch(AttendanceSeed::employee('other'), $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');

    [$before, $after] = AttendanceSeed::connection()->transaction(fn (): array => [
        attPunchRows()->effectiveOutsideDateAtOrBeforeShared($employee, '2026-03-02', AttendanceSeed::ms('2026-03-02T03:30:00Z')),
        attPunchRows()->effectiveOutsideDateAtOrAfterShared($employee, '2026-03-02', AttendanceSeed::ms('2026-03-02T03:30:00Z')),
    ]);

    // Latest first before the instant, earliest first after it; the date's own punches and the voided one are in neither.
    expect(array_map(static fn (object $row): string => (string) $row->id, $before)[0])->toBe($nightOut)
        ->and(attPunchTypes($before))->toBe(['clock_out', 'clock_in'])
        ->and(array_map(static fn (object $row): string => (string) $row->id, $after))->toBe([$next]);
});

it('reads a date\'s neighbours beside the first punch the changes would leave, and none when nothing would remain (AC-48)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T14:30:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T20:30:00Z', '2026-03-01');
    $in = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-03T02:30:00Z', '2026-03-03');

    $changes = static fn (array $items): array => CorrectionChanges::parse($items);
    $day = static fn (array $items): CorrectionDay => attPunchRows()->correctionDayShared($employee, '2026-03-02', $branch, 'Asia/Colombo', $changes($items));
    $neighbourTypes = static fn (CorrectionDay $read): array => array_map(static fn (Punch $punch): string => $punch->type->value.'@'.$punch->at, $read->neighbours);

    // Unchanged first punch: the 1st's session before, the 3rd's clock-in after.
    $kept = AttendanceSeed::connection()->transaction(fn (): CorrectionDay => $day([['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]));

    expect($neighbourTypes($kept))->toContain('clock_out@'.AttendanceSeed::ms('2026-03-01T20:30:00Z'), 'clock_in@'.AttendanceSeed::ms('2026-03-03T02:30:00Z'));

    // Voiding the date's only punch leaves nothing to put the neighbours beside.
    $empty = AttendanceSeed::connection()->transaction(fn (): CorrectionDay => $day([['op' => 'void', 'record_id' => $in]]));

    expect($empty->neighbours)->toBe([])
        ->and(count($empty->effective))->toBe(1);

    // An add earlier than the date's first punch moves the instant the neighbours are read beside.
    $earlier = AttendanceSeed::connection()->transaction(fn (): CorrectionDay => $day([['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-01T19:30:00Z']]));

    expect($neighbourTypes($earlier))->toContain('clock_in@'.AttendanceSeed::ms('2026-03-01T14:30:00Z'), 'clock_out@'.AttendanceSeed::ms('2026-03-01T20:30:00Z'));
});
