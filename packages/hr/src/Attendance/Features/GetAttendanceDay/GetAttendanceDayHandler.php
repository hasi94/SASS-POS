<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetAttendanceDay;

use Flexipos\Hr\Attendance\Days\DayReads;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Read one stored day (T-041 plan step 17, AC-66): the day row, its overtime
 * record if it has one (`overtime`, null otherwise) and the two flags the row
 * cannot carry, `needs_review` and `final`, computed as the clock stands (D-52).
 * An unknown id is `not_found`.
 */
final class GetAttendanceDayHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DayRows $rows,
        private readonly OvertimeRows $overtime,
        private readonly DayReads $reads,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetAttendanceDay $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $row = $this->rows->byIdUnlocked(Input::id($query->dayId, 'day_id'));

        if ($row === null) {
            throw Refusals::notFound('attendance day', 'day_id');
        }

        $record = $this->overtime->forDayUnlocked((string) $row->employee_id, $this->rows->dateOf($row));

        return $this->reads->session(AttendanceClock::millis($this->clock))->present($row) + [
            'overtime' => $record === null ? null : $this->overtime->present($record),
        ];
    }
}
