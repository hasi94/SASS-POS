<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\DeleteLeaveType;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Soft-delete a leave type (T-044 plan step 10, AC-18).
 *
 * Refused `in_use` while **any** request, balance or ledger entry references it,
 * active or not, whatever the status of the request; nothing changes. Otherwise
 * `deleted_at` is set, the code stays reserved and the row reads as `not_found`
 * thereafter. The type is locked `FOR UPDATE` first and the three counts are
 * shared-lock reads inside the transaction; a request takes the type under a
 * shared lock before it inserts, so a request and this delete serialise on the
 * type row (`[ENGINE]`, NOT VERIFIED on the stand-in).
 */
final class DeleteLeaveTypeHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_TYPES;

    public const ACTION = 'leave_type_deleted';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound, HrRefusal::InUse];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly TypeRows $rows,
        private readonly RequestRows $requests,
        private readonly LedgerRows $ledger,
        private readonly BalanceRows $balances,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteLeaveType $command): void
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

            $kinds = array_filter([
                'leave_requests' => $this->requests->countByTypeShared($id),
                'leave_ledger_entries' => $this->ledger->countByTypeShared($id),
                'leave_balances' => $this->balances->countByTypeShared($id),
            ]);

            if ($kinds !== []) {
                throw Refusals::inUse('leave type', $kinds);
            }

            $this->rows->update($id, ['deleted_at' => $now, 'updated_at' => $now]);

            $after = $this->rows->anyByIdShared($id);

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
