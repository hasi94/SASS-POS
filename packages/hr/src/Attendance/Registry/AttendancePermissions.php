<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The ten permission keys attendance adds to the HR module (T-041 AC-9, D-5,
 * plan Ruling 10).
 *
 * **Five are branch-scoped, five company-wide.** A punch, a correction and an
 * overtime record each carry one branch, so the five *acts* are asked at that
 * branch (`is_branch_scoped = true`): a holder granted at branch X is refused at
 * branch Y, a company-wide grant satisfies any branch, and a branch-scoped key
 * asked with no branch is refused. Reads and definitions (shifts, the roster,
 * who is in) stay company-wide, because a day row spans branches and a shift
 * roster is company data.
 *
 * The declarations are values, not rows: the registry sync is the only writer
 * of `permissions`. Module `hr`, groups `shifts` and `attendance`.
 */
final class AttendancePermissions
{
    public const SHIFTS_VIEW = 'hr.shifts.view';

    public const SHIFTS_MANAGE = 'hr.shifts.manage';

    public const SHIFTS_ASSIGN = 'hr.shifts.assign';

    public const ATTENDANCE_VIEW = 'hr.attendance.view';

    public const ATTENDANCE_RECALCULATE = 'hr.attendance.recalculate';

    public const ATTENDANCE_CLOCK = 'hr.attendance.clock';

    public const ATTENDANCE_CLOCK_OTHERS = 'hr.attendance.clock_others';

    public const ATTENDANCE_REQUEST_CORRECTIONS = 'hr.attendance.request_corrections';

    public const ATTENDANCE_APPROVE_CORRECTIONS = 'hr.attendance.approve_corrections';

    public const ATTENDANCE_APPROVE_OVERTIME = 'hr.attendance.approve_overtime';

    /** The module every declaration here carries (the same module as T-038's ten). */
    public const MODULE = 'hr';

    public const GROUP_SHIFTS = 'shifts';

    public const GROUP_ATTENDANCE = 'attendance';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::SHIFTS_VIEW,
        self::SHIFTS_MANAGE,
        self::SHIFTS_ASSIGN,
        self::ATTENDANCE_VIEW,
        self::ATTENDANCE_RECALCULATE,
        self::ATTENDANCE_CLOCK,
        self::ATTENDANCE_CLOCK_OTHERS,
        self::ATTENDANCE_REQUEST_CORRECTIONS,
        self::ATTENDANCE_APPROVE_CORRECTIONS,
        self::ATTENDANCE_APPROVE_OVERTIME,
    ];

    /**
     * The five asked at a branch (D-5).
     *
     * @var list<string>
     */
    public const BRANCH_SCOPED = [
        self::ATTENDANCE_CLOCK,
        self::ATTENDANCE_CLOCK_OTHERS,
        self::ATTENDANCE_REQUEST_CORRECTIONS,
        self::ATTENDANCE_APPROVE_CORRECTIONS,
        self::ATTENDANCE_APPROVE_OVERTIME,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::SHIFTS_VIEW, self::MODULE, self::GROUP_SHIFTS, 'List and read work shifts, shift assignments and the shift in force for a date.', false),
            new PermissionDeclaration(self::SHIFTS_MANAGE, self::MODULE, self::GROUP_SHIFTS, 'Create, update, deactivate, reactivate and delete work shifts.', false),
            new PermissionDeclaration(self::SHIFTS_ASSIGN, self::MODULE, self::GROUP_SHIFTS, 'Assign shifts to employees, end an assignment, delete a mistaken one.', false),
            new PermissionDeclaration(self::ATTENDANCE_VIEW, self::MODULE, self::GROUP_ATTENDANCE, 'Read punches, attendance days, open sessions, corrections, overtime records and another employee\'s clock state.', false),
            new PermissionDeclaration(self::ATTENDANCE_RECALCULATE, self::MODULE, self::GROUP_ATTENDANCE, 'Rebuild attendance days for a date range.', false),
            new PermissionDeclaration(self::ATTENDANCE_CLOCK, self::MODULE, self::GROUP_ATTENDANCE, 'Clock oneself in and out, start and end a break, and read one\'s own clock state, at a branch.', true),
            new PermissionDeclaration(self::ATTENDANCE_CLOCK_OTHERS, self::MODULE, self::GROUP_ATTENDANCE, 'Clock another employee in and out, and start and end their break, at a branch.', true),
            new PermissionDeclaration(self::ATTENDANCE_REQUEST_CORRECTIONS, self::MODULE, self::GROUP_ATTENDANCE, 'Request a correction to a punch, and cancel one\'s own request, at a branch.', true),
            new PermissionDeclaration(self::ATTENDANCE_APPROVE_CORRECTIONS, self::MODULE, self::GROUP_ATTENDANCE, 'Approve or reject an attendance correction at a branch.', true),
            new PermissionDeclaration(self::ATTENDANCE_APPROVE_OVERTIME, self::MODULE, self::GROUP_ATTENDANCE, 'Approve or reject an overtime record at a branch.', true),
        ];
    }

    private function __construct() {}
}
