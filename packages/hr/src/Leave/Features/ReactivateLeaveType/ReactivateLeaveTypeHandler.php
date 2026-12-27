<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ReactivateLeaveType;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Reactivate a leave type (T-044 plan step 10, AC-17): it can be requested,
 * granted and adjusted again. Reactivating an active type is `already_active`,
 * with no audit row.
 */
final class ReactivateLeaveTypeHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_TYPES;

    public const ACTION = 'leave_type_reactivated';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound, HrRefusal::AlreadyActive];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly TypeRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ReactivateLeaveType $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $id = Input::id($command->leaveTypeId, 'leave_type_id');

        $this->tenant->get()->transaction(function () use ($actorId, $id, $now): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('leave type', 'leave_type_id');
            }

            if ((bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyActive, 'The leave type is already active.', 'leave_type_id');
            }

            $this->rows->update($id, ['is_active' => true, 'updated_at' => $now]);

            $after = $this->rows->liveForUpdate($id);

            $this->audit->record(
                LeaveAuditActions::MODULE,
                $actorId,
                self::ACTION,
                LeaveAuditActions::SUBJECT_TYPE,
                $id,
                $this->rows->auditShape($row),
                $after === null ? null : $this->rows->auditShape($after),
            );
        }, LeaveLimits::TRANSACTION_ATTEMPTS);
    }
}
