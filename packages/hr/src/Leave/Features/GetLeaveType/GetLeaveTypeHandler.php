<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveType;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;

/**
 * Read one leave type (T-044 plan step 10, AC-19): the list's fields. An
 * unknown or soft-deleted id is `not_found`.
 */
final class GetLeaveTypeHandler
{
    public const PERMISSION = LeavePermissions::VIEW;

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly TypeRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetLeaveType $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $id = Input::id($query->leaveTypeId, 'leave_type_id');
        $row = $this->rows->liveByIdUnlocked($id);

        if ($row === null) {
            throw Refusals::notFound('leave type', 'leave_type_id');
        }

        return $this->rows->present($row);
    }
}
