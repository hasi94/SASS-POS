<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetClockStatus;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * The clock-status read (T-041 plan step 15, AC-41, D-30).
 *
 * **Two keys, by whose state it is**: one's **own** state needs
 * `hr.attendance.clock` at the branch asked (the branch the caller names; a
 * missing or malformed one is asked at no branch and refused, as any
 * branch-scoped key is); another employee's needs `hr.attendance.view`. This is
 * the only attendance read an employee has about themselves: there is no
 * history self-service (T-038 D-14).
 *
 * The state is read from the employee's latest effective punches, so a voided
 * clock-out reopens a session and a voided clock-in closes it. An open session
 * is stale when it is older than `max_session_hours` **now**, read at the
 * session's own branch.
 */
final class GetClockStatusHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_CLOCK;

    public const PERMISSION_OTHERS = AttendancePermissions::ATTENDANCE_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly PunchRows $punches,
        private readonly AttendancePolicyReader $policies,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(GetClockStatus $query): GetClockStatusResult
    {
        $actorId = $query->actorId === null ? null : strtoupper($query->actorId);

        if ($actorId !== null && strtoupper($query->employeeId) === $actorId) {
            $this->authorize->requireAt($actorId, self::PERMISSION, $this->branchField($query->branchId));
        } else {
            $this->authorize->require($actorId, self::PERMISSION_OTHERS);
        }

        $employeeId = Input::id($query->employeeId, 'employee_id');

        if ($this->employees->standingOf($employeeId) === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $latest = array_map($this->punches->punchOf(...), $this->punches->latestEffectiveUnlocked($employeeId));
        $state = PunchSequence::stateOf($latest);
        $start = $state === ClockState::Out ? null : $this->punches->latestEffectiveClockInUnlocked($employeeId);

        if ($start === null) {
            return new GetClockStatusResult(ClockState::Out->value, null, null, false, null);
        }

        $session = $this->punches->punchOf($start);
        $policy = $this->policies->at($session->branchId);

        return new GetClockStatusResult(
            $state->value,
            WallClock::formatIso($session->at),
            $session->branchId,
            PunchSequence::isStale($session, AttendanceClock::millis($this->clock), $policy->maxSessionHours),
            $this->punches->dateOf($start),
        );
    }

    /**
     * The branch the caller names, upper-cased, or null when it is missing or
     * not a well-formed id (which the resolver then refuses, asked at no branch).
     */
    private function branchField(mixed $branch): ?string
    {
        try {
            return Input::id($branch, 'branch_id');
        } catch (HrRefused) {
            return null;
        }
    }
}
