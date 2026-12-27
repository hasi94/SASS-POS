<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetOvertimeRecord;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one overtime record (T-041 plan step 18, AC-66). An unknown id is `not_found`.
 */
final class GetOvertimeRecordHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly OvertimeRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetOvertimeRecord $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $row = $this->rows->byIdUnlocked(Input::id($query->overtimeId, 'overtime_id'));

        if ($row === null) {
            throw Refusals::notFound('overtime record', 'overtime_id');
        }

        return $this->rows->present($row);
    }
}
