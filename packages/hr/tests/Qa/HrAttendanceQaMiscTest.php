<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrection;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrection;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceQueryLog;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - what a clock event may not touch (AC-28, AC-72, AC-73, AC-74)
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

it('writes no audit row, no access row and no identity change for a day of clock events, a stale close and a refusal (AC-28, AC-74)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    $db = AttendanceSeed::connection();
    $branches = static fn (): string => (string) json_encode($db->table('employee_branches')->orderBy('employee_id')->orderBy('branch_id')->get());
    $auditBefore = $db->table('audit_logs')->count();
    $identity = [AttendanceSeed::snapshot('employees'), $branches()];
    $accessLog = $db->getSchemaBuilder()->hasTable('access_log') ? $db->table('access_log')->count() : null;

    World::self($w, 'clock_in');
    World::at('2026-03-02T05:00:00Z');
    World::self($w, 'break_start');
    World::at('2026-03-02T05:30:00Z');
    World::self($w, 'break_end');
    World::at('2026-03-02T11:30:00Z');
    World::self($w, 'clock_out');

    // A forgotten clock-out: the next clock-in over a stale session writes the system close, and still no audit row.
    World::at('2026-03-03T03:30:00Z');
    World::self($w, 'clock_in');
    World::at('2026-03-04T03:31:00Z');
    World::self($w, 'clock_in');

    // A refusal writes nothing at all.
    World::at('2026-03-04T03:32:00Z');
    $punches = $db->table('attendance_records')->count();
    HrRefusals::expect(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    expect($db->table('attendance_records')->count())->toBe($punches)
        ->and($punches)->toBe(7)
        ->and($db->table('audit_logs')->count())->toBe($auditBefore)
        ->and([AttendanceSeed::snapshot('employees'), $branches()])->toBe($identity)
        ->and($accessLog === null ? null : $db->table('access_log')->count())->toBe($accessLog);
});

it('writes only attendance tables and the audit trail over a day of events, a correction and its approval, one table checked at a time (AC-74)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    $requester = AttendanceSeed::employee('misc-requester');
    $approver = AttendanceSeed::employee('misc-approver');
    AttendanceSeed::grant($requester, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
    AttendanceSeed::grant($approver, [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);
    $log = AttendanceQueryLog::attach();

    $log->during(function () use ($w, $requester, $approver): void {
        World::self($w, 'clock_in');
        World::at('2026-03-02T05:00:00Z');
        World::self($w, 'break_start');
        World::at('2026-03-02T05:30:00Z');
        World::self($w, 'break_end');
        World::at('2026-03-02T11:30:00Z');
        World::self($w, 'clock_out');
        World::at('2026-03-04T03:30:00Z');

        $id = app(RequestCorrectionHandler::class)->handle(new RequestCorrection([
            'employee_id' => $w['worker'], 'branch_id' => $w['branch'], 'business_date' => '2026-03-02', 'reason' => 'A second session.',
            'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T12:00:00Z'], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T13:00:00Z']],
        ], $requester))->id;

        app(ApproveCorrectionHandler::class)->handle(new ApproveCorrection($id, $w['branch'], $approver));
    });

    $written = [];

    foreach ($log->entries as $entry) {
        if (AttendanceQueryLog::isWrite($entry['sql'])) {
            $written[(string) AttendanceQueryLog::writeTarget($entry['sql'])] = true;
        }
    }

    $tables = array_keys($written);
    sort($tables);

    // The scan looked at something, and at the tables it should.
    expect($tables)->toContain('attendance_records')
        ->and($tables)->toContain('attendance_days')
        ->and($tables)->toContain('attendance_corrections')
        ->and($tables)->toContain('audit_logs');

    // One needle per assertion: a negated toContain with several needles passes when any one is absent.
    foreach (['employees', 'employee_profiles', 'access_log', 'departments', 'designations', 'employee_branches', 'roles', 'role_permissions', 'permissions', 'settings', 'branches', 'terminals'] as $table) {
        expect($tables)->not->toContain($table);
    }
});
