<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Registry;

use Flexipos\Hr\Attendance\Days\OvertimeReactor;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrectionHandler;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertimeHandler;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\CancelCorrection\CancelCorrectionHandler;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\RejectCorrection\RejectCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RejectOvertime\RejectOvertimeHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShiftHandler;
use Flexipos\Hr\Attendance\Payroll\DatabasePayrollAttendance;
use Flexipos\Hr\Registry\HrAuditActions;

/**
 * The audit actions attendance's handlers write through `AuditTrail::record()`
 * (T-041 plan Ruling 10, AC-72, D-28).
 *
 * **Built from each handler's own `ACTION` constant, so no literal is
 * copied** (the {@see HrAuditActions} precedent): this
 * list cannot drift from what the handlers actually pass. It **grows with each
 * slice**: the plan's full set of eighteen (eight shift and assignment
 * actions, four correction actions, four overtime actions, and the lock and
 * unlock pair) is complete when the last slice lands, and the sweep of step 20
 * pins the whole set. A punch itself writes no audit row (D-14).
 *
 * The module is the same one HR's T-038 actions use: attendance is part of the
 * `hr` module.
 */
final class AttendanceAuditActions
{
    /** The module every action below belongs to. */
    public const MODULE = 'hr';

    public const SUBJECT_SHIFT = 'shift';

    public const SUBJECT_ASSIGNMENT = 'shift_assignment';

    public const SUBJECT_CORRECTION = 'attendance_correction';

    public const SUBJECT_OVERTIME = 'overtime_record';

    /** The subject of a lock or an unlock: a ULID minted per call, never a day id (D-55). */
    public const SUBJECT_DAYS = 'attendance_days';

    /**
     * @var list<string>
     */
    public const ALL = [
        CreateShiftHandler::ACTION,
        UpdateShiftHandler::ACTION,
        DeactivateShiftHandler::ACTION,
        ReactivateShiftHandler::ACTION,
        DeleteShiftHandler::ACTION,
        AssignShiftHandler::ACTION,
        EndShiftAssignmentHandler::ACTION,
        DeleteShiftAssignmentHandler::ACTION,
        RequestCorrectionHandler::ACTION,
        ApproveCorrectionHandler::ACTION,
        RejectCorrectionHandler::ACTION,
        CancelCorrectionHandler::ACTION,
        ApproveOvertimeHandler::ACTION,
        RejectOvertimeHandler::ACTION,
        OvertimeReactor::ACTION_REOPENED,
        OvertimeReactor::ACTION_CANCELLED,
        DatabasePayrollAttendance::ACTION_LOCKED,
        DatabasePayrollAttendance::ACTION_UNLOCKED,
    ];

    private function __construct() {}
}
