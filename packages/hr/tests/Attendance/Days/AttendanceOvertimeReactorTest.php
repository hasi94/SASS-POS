<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Days\OvertimeReactor;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 13 - the overtime reactor (AC-63, AC-65, D-21, Q-8)
|--------------------------------------------------------------------------
|
| `AttendanceOvertimeReactionTest` proves the table of reactions as a pure
| function. What is proved here is what the reactor does with the answer: the
| row it writes, which of its columns a reaction clears and which it keeps, the
| audit row an approved record's reopening or cancelling writes (and the ones a
| pending or rejected record's does not), whose actor it carries, and that the
| audit row holds ids, a date, a status and counts only.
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

/**
 * A day row and a branch to hang an overtime record on.
 *
 * @return array{employee: string, branch: string, day: string, approver: string}
 */
function attOtWorld(): array
{
    $employee = AttendanceSeed::employee('worker');

    return [
        'employee' => $employee,
        'branch' => AttendanceSeed::branch(),
        'day' => AttendanceSeed::day($employee, '2026-03-02', ['status' => 'present', 'worked_minutes' => 540, 'overtime_minutes' => 60]),
        'approver' => AttendanceSeed::employee('approver'),
    ];
}

/**
 * Run the reactor in a transaction at a fixed later instant and return the record afterwards.
 *
 * @param  array{employee: string, branch: string, day: string, approver: string}  $w
 * @return array<string, mixed>|null
 */
function attReact(array $w, int $minutes, string $multiplier = '2.0000', ?string $actor = null, ?string $branch = 'branch'): ?array
{
    AttendanceSeed::connection()->transaction(fn () => app(OvertimeReactor::class)->react(
        $w['employee'], '2026-03-02', $w['day'], $minutes, $multiplier, $branch === null ? null : $w[$branch], $actor, AttendanceSeed::ms('2026-03-03T10:00:00Z'),
    ));

    $row = AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $w['employee'])->first();

    return $row === null ? null : (array) $row;
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $overrides
 */
function attOtRecord(array $w, string $status, array $overrides = []): string
{
    return AttendanceSeed::overtime($w['employee'], '2026-03-02', $w['day'], $w['branch'], ['status' => $status] + $overrides);
}

it('creates a pending record from none when the day has overtime, at the branch, the day and the multiplier of now (AC-63)', function () {
    $w = attOtWorld();

    $row = attReact($w, 60);

    expect($row)->toMatchArray([
        'employee_id' => $w['employee'], 'business_date' => '2026-03-02', 'attendance_day_id' => $w['day'], 'branch_id' => $w['branch'],
        'minutes' => 60, 'rate_multiplier' => '2.0000', 'type' => 'normal', 'status' => 'pending',
        'approved_by' => null, 'rejected_by' => null, 'decision_note' => null, 'note' => null,
        'created_at' => '2026-03-03 10:00:00.000', 'updated_at' => '2026-03-03 10:00:00.000',
    ])
        ->and(HrSeed::audit())->toBe([]);
});

it('creates nothing for a day with no overtime (AC-63)', function () {
    $w = attOtWorld();

    expect(attReact($w, 0))->toBeNull()
        ->and(AttendanceSeed::count('overtime_records'))->toBe(0);
});

it('refuses to create a record for a day with no branch to name (AC-63)', function () {
    $w = attOtWorld();

    expect(fn () => attReact($w, 60, '2.0000', null, null))->toThrow(LogicException::class)
        ->and(AttendanceSeed::count('overtime_records'))->toBe(0);
});

it('updates a pending record\'s minutes and keeps the multiplier it was created with, writing no audit row (AC-65)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'pending', ['minutes' => 60, 'rate_multiplier' => '1.5000']);

    // The same minutes: the record is untouched, its stamp included.
    $same = attReact($w, 60, '3.0000');

    expect($same['updated_at'])->toBe(AttendanceSeed::NOW);

    $row = attReact($w, 45, '3.0000');

    expect($row)->toMatchArray(['id' => $id, 'status' => 'pending', 'minutes' => 45, 'rate_multiplier' => '1.5000', 'updated_at' => '2026-03-03 10:00:00.000'])
        ->and(HrSeed::audit())->toBe([]);
});

it('cancels a pending record whose minutes fall to zero, with no audit row (AC-65)', function () {
    $w = attOtWorld();
    attOtRecord($w, 'pending');

    expect(attReact($w, 0))->toMatchArray(['status' => 'cancelled', 'minutes' => 0])
        ->and(HrSeed::audit())->toBe([]);
});

it('leaves an approved record with the same minutes untouched: status, decision and multiplier (AC-65)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'approved', ['minutes' => 60, 'rate_multiplier' => '1.5000', 'approved_by' => $w['approver'], 'approved_at' => AttendanceSeed::NOW, 'decision_note' => 'fine']);
    $before = AttendanceSeed::row('overtime_records', $id);

    attReact($w, 60, '3.0000');

    expect(AttendanceSeed::row('overtime_records', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('reopens an approved record at the new minutes: pending, a fresh multiplier, the decision cleared, one audit row with the actor (AC-65)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'approved', ['minutes' => 60, 'rate_multiplier' => '1.5000', 'approved_by' => $w['approver'], 'approved_at' => AttendanceSeed::NOW, 'decision_note' => 'fine']);
    $actor = AttendanceSeed::employee('clerk');

    expect(attReact($w, 30, '2.0000', $actor))->toMatchArray([
        'id' => $id, 'status' => 'pending', 'minutes' => 30, 'rate_multiplier' => '2.0000',
        'approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null,
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('overtime_reopened')
        ->and($audit['module'])->toBe('hr')
        ->and($audit['subject_type'])->toBe('overtime_record')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before'])->toBe(['employee_id' => $w['employee'], 'business_date' => '2026-03-02', 'status' => 'approved', 'minutes' => 60, 'rate_multiplier' => '1.5000'])
        ->and($audit['after'])->toBe(['employee_id' => $w['employee'], 'business_date' => '2026-03-02', 'status' => 'pending', 'minutes' => 30, 'rate_multiplier' => '2.0000']);
});

it('cancels an approved record whose minutes fall to zero, clearing the decision, with one audit row (AC-65)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'approved', ['approved_by' => $w['approver'], 'approved_at' => AttendanceSeed::NOW, 'decision_note' => 'fine']);

    expect(attReact($w, 0, '2.0000', $w['approver']))->toMatchArray(['status' => 'cancelled', 'minutes' => 0, 'approved_by' => null, 'approved_at' => null, 'decision_note' => null]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('overtime_cancelled')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['approver'])
        ->and($audit['before']['status'])->toBe('approved')
        ->and($audit['after']['status'])->toBe('cancelled');
});

it('leaves a rejected record with the same minutes untouched, and reopens it at new minutes with one audit row (AC-65)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'rejected', ['minutes' => 60, 'rejected_by' => $w['approver'], 'rejected_at' => AttendanceSeed::NOW, 'decision_note' => 'no']);
    $before = AttendanceSeed::row('overtime_records', $id);

    attReact($w, 60);

    expect(AttendanceSeed::row('overtime_records', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);

    expect(attReact($w, 20, '2.0000', $w['approver']))->toMatchArray([
        'status' => 'pending', 'minutes' => 20, 'rate_multiplier' => '2.0000', 'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null,
    ])
        ->and(HrSeed::onlyAuditRow()['action'])->toBe('overtime_reopened');
});

it('cancels a rejected record whose minutes fall to zero with no audit row, and keeps its rejected fields (AC-65, lead ruling)', function () {
    $w = attOtWorld();
    attOtRecord($w, 'rejected', ['rejected_by' => $w['approver'], 'rejected_at' => '2026-03-02 12:00:00.000', 'decision_note' => 'no']);

    expect(attReact($w, 0))->toMatchArray([
        'status' => 'cancelled', 'minutes' => 0, 'rejected_by' => $w['approver'], 'rejected_at' => '2026-03-02 12:00:00.000', 'decision_note' => 'no',
    ])
        ->and(HrSeed::audit())->toBe([]);
});

it('leaves a cancelled record at zero untouched, and revives it as pending with the rejected fields cleared (AC-65, lead ruling)', function () {
    $w = attOtWorld();
    $id = attOtRecord($w, 'cancelled', ['minutes' => 0, 'rejected_by' => $w['approver'], 'rejected_at' => '2026-03-02 12:00:00.000', 'decision_note' => 'no']);
    $before = AttendanceSeed::row('overtime_records', $id);

    attReact($w, 0);

    expect(AttendanceSeed::row('overtime_records', $id))->toBe($before);

    expect(attReact($w, 25, '2.0000'))->toMatchArray([
        'id' => $id, 'status' => 'pending', 'minutes' => 25, 'rate_multiplier' => '2.0000',
        'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null,
    ])
        ->and(HrSeed::audit())->toBe([]);
});

it('moves a record to the current branch of its day when it is reopened or revived, and leaves the branch of one that is updated, cancelled or untouched (AC-63)', function () {
    $w = attOtWorld();
    $moved = $w + ['elsewhere' => AttendanceSeed::branch()];

    $approved = attOtRecord($w, 'approved', ['minutes' => 60, 'rate_multiplier' => '1.5000', 'approved_by' => $w['approver'], 'approved_at' => AttendanceSeed::NOW]);

    // Untouched at the same minutes: the branch stays, whatever branch the day is at now.
    expect(attReact($moved, 60, '2.0000', null, 'elsewhere')['branch_id'])->toBe($w['branch']);

    // Reopened: the decision is cleared and the record follows the day to its branch.
    expect(attReact($moved, 30, '2.0000', null, 'elsewhere'))->toMatchArray(['id' => $approved, 'status' => 'pending', 'branch_id' => $moved['elsewhere']]);

    // Updated and then cancelled: the record keeps the branch it has, though the day is at the first one again.
    expect(attReact($w, 20, '2.0000'))->toMatchArray(['id' => $approved, 'minutes' => 20, 'branch_id' => $moved['elsewhere']]);
    expect(attReact($w, 0, '2.0000'))->toMatchArray(['status' => 'cancelled', 'branch_id' => $moved['elsewhere']]);

    // Revived: it follows the day back.
    expect(attReact($w, 25, '2.0000'))->toMatchArray(['id' => $approved, 'status' => 'pending', 'minutes' => 25, 'branch_id' => $w['branch']]);
});

it('keeps one record per employee and date: a revive reuses the row the unique key allows (AC-65)', function () {
    $w = attOtWorld();
    attOtRecord($w, 'cancelled', ['minutes' => 0]);

    attReact($w, 10);

    expect(AttendanceSeed::count('overtime_records'))->toBe(1);
});

it('writes only ids, a date, a status and counts to the audit row, never a note or a decision text (AC-73)', function () {
    $w = attOtWorld();
    attOtRecord($w, 'approved', ['decision_note' => 'a decision text', 'note' => 'a private note', 'approved_by' => $w['approver'], 'approved_at' => AttendanceSeed::NOW]);

    attReact($w, 5);

    $audit = HrSeed::onlyAuditRow();

    expect(array_keys($audit['before']))->toBe(['employee_id', 'business_date', 'status', 'minutes', 'rate_multiplier'])
        ->and(array_keys($audit['after']))->toBe(['employee_id', 'business_date', 'status', 'minutes', 'rate_multiplier'])
        ->and(str_contains((string) json_encode($audit), 'a decision text'))->toBeFalse()
        ->and(str_contains((string) json_encode($audit), 'a private note'))->toBeFalse();
});

it('declares the two automatic actions it writes (AC-72)', function () {
    expect(AttendanceAuditActions::ALL)->toContain(OvertimeReactor::ACTION_REOPENED, OvertimeReactor::ACTION_CANCELLED)
        ->and(OvertimeReactor::ACTION_REOPENED)->toBe('overtime_reopened')
        ->and(OvertimeReactor::ACTION_CANCELLED)->toBe('overtime_cancelled');
});

it('reopens an approved record from a recalculation that removes 30 of 60 minutes, and reopens nothing when the minutes stay (AC-65, AC-40)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $clerk = AttendanceSeed::employee('clerk');

    // No shift: defaults 240 / 480 / 480. 08:00 to 17:00 local is 540 minutes, so 60 of overtime.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T02:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    $recalculate = static function (?string $actor) use ($employee): void {
        AttendanceSeed::connection()->transaction(function () use ($employee, $actor): void {
            $recalculator = app(DayRecalculator::class);
            $recalculator->recalculate($recalculator->context(), $employee, '2026-03-02', AttendanceSeed::ms('2026-03-05T00:00:00Z'), $actor);
        });
    };

    $recalculate(null);

    $record = AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $employee)->first();

    expect($record->status)->toBe('pending')
        ->and($record->minutes)->toBe(60)
        ->and($record->branch_id)->toBe($branch)
        ->and($record->rate_multiplier)->toEqual('1.5000');

    $approver = AttendanceSeed::employee('approver');
    AttendanceSeed::connection()->table('overtime_records')->where('id', $record->id)->update(['status' => 'approved', 'approved_by' => $approver, 'approved_at' => AttendanceSeed::NOW]);

    // The control: nothing changed in the punches, so the approval stands and no audit row is written.
    $recalculate($clerk);

    expect(AttendanceSeed::row('overtime_records', (string) $record->id)['status'])->toBe('approved')
        ->and(HrSeed::audit())->toBe([]);

    // A break of 30 minutes comes in (a correction, say): 30 minutes of overtime are gone.
    AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T06:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_end', '2026-03-02T06:30:00Z', '2026-03-02');

    $recalculate($clerk);

    expect(AttendanceSeed::row('overtime_records', (string) $record->id))->toMatchArray(['status' => 'pending', 'minutes' => 30, 'approved_by' => null])
        ->and(HrSeed::onlyAuditRow())->toMatchArray(['action' => 'overtime_reopened', 'actor_id' => $clerk, 'subject_id' => (string) $record->id]);
});
