<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetShift;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Read one shift (T-041 plan step 11, AC-20): the list's fields plus
 * `live_assignment_count`, the assignments still in force today (open-ended, or
 * ending on or after the clock's UTC date). An unknown or soft-deleted id is
 * `not_found`.
 */
final class GetShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly ShiftRows $rows,
        private readonly AssignmentRows $assignments,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetShift $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->shiftId, 'shift_id');
        $row = $this->rows->liveByIdUnlocked($id);

        if ($row === null) {
            throw Refusals::notFound('shift', 'shift_id');
        }

        $today = WallClock::dateOf(AttendanceClock::millis($this->clock));

        return $this->rows->present($row) + [
            'live_assignment_count' => $this->assignments->liveCountForShiftUnlocked($id, $today),
        ];
    }
}
