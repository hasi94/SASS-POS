<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RebuildAttendanceDays;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Days\DayRebuilder;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\DateWindow;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Rebuild the day rows of a range (T-041 plan step 17, AC-58, AC-61, AC-62, D-22).
 *
 * **Order**: the permission; the clock, once; the shape (`from` and `to`
 * required and a real, ordered window of at most 366 days; at most one of
 * `employee_id` and `employee_ids`, the list of at most 500: `range_invalid`
 * beyond); the named employees (`not_found`); then {@see DayRebuilder} walks the
 * set, **one transaction per employee**, each opening with that employee's row
 * locked exclusively. With no employee named the set is the employees with a
 * punch or an assignment in the range.
 *
 * It writes no audit row of its own; an overtime reaction a recompute triggers
 * does, with this operation's actor (Q-8). A locked day is skipped and counted.
 */
final class RebuildAttendanceDaysHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_RECALCULATE;

    private const FIELDS = ['from', 'to', 'employee_id', 'employee_ids'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly DayRebuilder $rebuilder,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(RebuildAttendanceDays $command): RebuildAttendanceDaysResult
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $nowMs = AttendanceClock::millis($this->clock);
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        Fields::only($command->fields, self::FIELDS);

        foreach (['from', 'to'] as $required) {
            if (! array_key_exists($required, $command->fields)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        $window = DateWindow::of($command->fields);
        $named = $this->named($command->fields);

        $employees = $named ?? $this->rebuilder->employeesIn((string) $window['from'], (string) $window['to']);

        $counts = $this->rebuilder->rebuild($employees, (string) $window['from'], (string) $window['to'], $nowMs, $actorId);

        return new RebuildAttendanceDaysResult($counts->employees, $counts->daysWritten, $counts->daysLockedSkipped);
    }

    /**
     * The employees the caller named, in id order and without repeats, or null when none were.
     *
     * @param  array<array-key, mixed>  $fields
     * @return list<string>|null
     *
     * @throws HrRefused validation, range_invalid, not_found
     */
    private function named(array $fields): ?array
    {
        $one = array_key_exists('employee_id', $fields);
        $many = array_key_exists('employee_ids', $fields);

        if ($one && $many) {
            throw HrRefused::validation('employee_ids', 'Name one employee or a list of them, not both.');
        }

        if (! $one && ! $many) {
            return null;
        }

        $ids = $one ? [Input::id($fields['employee_id'], 'employee_id')] : $this->list($fields['employee_ids']);

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        foreach ($ids as $id) {
            if ($this->standings->standingOf($id) === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', $one ? 'employee_id' : 'employee_ids');
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     *
     * @throws HrRefused validation, range_invalid
     */
    private function list(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            throw HrRefused::validation('employee_ids', 'The employee_ids must be a non-empty list.');
        }

        if (count($value) > AttendanceLimits::EMPLOYEES_MAX) {
            throw HrRefused::because(HrRefusal::RangeInvalid, 'The employee_ids must name at most '.AttendanceLimits::EMPLOYEES_MAX.' employees.', 'employee_ids');
        }

        return array_map(static fn (mixed $id): string => Input::id($id, 'employee_ids'), $value);
    }
}
