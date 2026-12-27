<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrection;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrectionHandler;
use Flexipos\Hr\Attendance\Features\CancelCorrection\CancelCorrection;
use Flexipos\Hr\Attendance\Features\CancelCorrection\CancelCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RejectCorrection\RejectCorrection;
use Flexipos\Hr\Attendance\Features\RejectCorrection\RejectCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrection;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionResult;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;

/**
 * The world the correction tests share (T-041 plan step 16).
 *
 * One Colombo branch (`Asia/Colombo`, UTC+05:30, no daylight saving) and a
 * second, a subject employee who may ask for a correction of their own punches,
 * a requester, an approver (the branch's third person), a rival approver who
 * holds the key at the other branch only, and the clock stood at Wednesday
 * 2026-03-04 03:30:00Z (09:00 at the branch). The business date the corrections
 * are about is Monday 2026-03-02: 09:00 at the branch is 03:30Z, 17:00 is 11:30Z.
 */
final class AttendanceCorrectionWorld
{
    /** Wednesday 09:00 at the Colombo branch. */
    public const NOW = '2026-03-04 03:30:00.000';

    /** The Monday the corrections are about. */
    public const DATE = '2026-03-02';

    /**
     * @return array{branch: string, other: string, employee: string, requester: string, approver: string, rival: string, viewer: string}
     */
    public static function make(string $now = self::NOW): array
    {
        AttendanceSeed::fixClock($now);
        AttendanceSeed::registerSettings();

        $branch = AttendanceSeed::branch();
        $other = AttendanceSeed::branch();

        $employee = AttendanceSeed::employee('subject');
        $requester = AttendanceSeed::employee('requester');
        $approver = AttendanceSeed::employee('approver');
        $rival = AttendanceSeed::employee('rival');
        $viewer = AttendanceSeed::employee('viewer');

        AttendanceSeed::grant($employee, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS, AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $branch);
        AttendanceSeed::grant($requester, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $branch);
        AttendanceSeed::grant($approver, [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $branch);
        AttendanceSeed::grant($rival, [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $other);
        AttendanceSeed::grant($viewer, [AttendancePermissions::ATTENDANCE_VIEW]);

        return ['branch' => $branch, 'other' => $other, 'employee' => $employee, 'requester' => $requester, 'approver' => $approver, 'rival' => $rival, 'viewer' => $viewer];
    }

    /**
     * Seed a finished session on 2026-03-02 at the branch: in at 09:00, out at 17:00 (local), as punch ids.
     *
     * @return array{in: string, out: string}
     */
    public static function session(string $employee, string $branch, string $in = '2026-03-02T03:30:00Z', string $out = '2026-03-02T11:30:00Z'): array
    {
        return [
            'in' => AttendanceSeed::punch($employee, $branch, 'clock_in', $in, self::DATE),
            'out' => AttendanceSeed::punch($employee, $branch, 'clock_out', $out, self::DATE),
        ];
    }

    /**
     * The fields of a request for the subject at the branch, the Monday, one add by default.
     *
     * @param  array<string, string>  $w  a world from {@see self::make()}
     * @param  array<array-key, mixed>  $overrides
     * @return array<array-key, mixed>
     */
    public static function fields(array $w, array $overrides = []): array
    {
        return array_merge([
            'employee_id' => $w['employee'],
            'branch_id' => $w['branch'],
            'business_date' => self::DATE,
            'reason' => 'Forgot to clock out.',
            'changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']],
        ], $overrides);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public static function request(array $fields, ?string $actor): RequestCorrectionResult
    {
        return app(RequestCorrectionHandler::class)->handle(new RequestCorrection($fields, $actor));
    }

    public static function approve(string $id, ?string $branch, ?string $actor): void
    {
        app(ApproveCorrectionHandler::class)->handle(new ApproveCorrection($id, $branch, $actor));
    }

    public static function reject(string $id, ?string $branch, mixed $note, ?string $actor): void
    {
        app(RejectCorrectionHandler::class)->handle(new RejectCorrection($id, $branch, $note, $actor));
    }

    public static function cancel(string $id, ?string $branch, ?string $actor): void
    {
        app(CancelCorrectionHandler::class)->handle(new CancelCorrection($id, $branch, $actor));
    }

    /**
     * A pending correction written directly (a decision test must not depend on the request slice).
     *
     * @param  array<string, string>  $w  a world from {@see self::make()}
     * @param  array<array-key, mixed>  $changes
     * @param  array<string, mixed>  $overrides
     */
    public static function pending(array $w, array $changes, array $overrides = []): string
    {
        return AttendanceSeed::correction($w['employee'], $w['branch'], $w['requester'], self::DATE, array_merge(['changes' => $changes], $overrides));
    }

    /**
     * Row counts of the tables a correction may touch, to prove a refusal wrote nothing.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = [];

        foreach (['attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records', 'audit_logs'] as $table) {
            $counts[$table] = AttendanceSeed::count($table);
        }

        return $counts;
    }
}
