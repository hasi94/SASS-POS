<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetShiftForDate;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Days\ShiftResolver;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * The shift in force for an employee on a business date (T-041 plan step 12,
 * AC-26): the shift of the one assignment whose range contains the date and
 * whose weekdays contain the date's own ISO weekday, or "no shift". An unknown
 * or soft-deleted employee is `not_found` (the spec states no case; the answer
 * "no shift" would hide a mistyped id).
 */
final class GetShiftForDateHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly ShiftResolver $resolver,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(GetShiftForDate $query): GetShiftForDateResult
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $date = Input::date($query->date, 'date');

        if ($this->employees->standingOf($employeeId) === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $resolved = $this->resolver->forDate($employeeId, $date);

        return new GetShiftForDateResult($resolved?->shift, $resolved?->assignmentId);
    }
}
