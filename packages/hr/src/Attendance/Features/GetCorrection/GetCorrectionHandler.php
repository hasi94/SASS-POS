<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetCorrection;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one correction with the items as stored (T-041 plan step 16, AC-54).
 * An unknown id is `not_found`.
 */
final class GetCorrectionHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly CorrectionRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetCorrection $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $row = $this->rows->byIdUnlocked(Input::id($query->correctionId, 'correction_id'));

        if ($row === null) {
            throw Refusals::notFound('correction', 'correction_id');
        }

        return $this->rows->present($row);
    }
}
