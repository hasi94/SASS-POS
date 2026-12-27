<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\UpdateLeaveType;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\TypeRules;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Update a leave type (T-044 plan step 10, AC-16, D-38; the T-041 shift shape).
 *
 * The unknown and the not-updatable fields are refused whole **before any
 * statement runs**; every other rule is judged on the **merged result** (the
 * stored type with the request laid over it), so a change that is fine alone
 * but breaks a field it did not touch is refused, and so it needs the row, read
 * `FOR UPDATE` inside the transaction. `is_paid`, `requires_balance`,
 * `counts_as` and `allows_half_day` change **only while no request, no ledger
 * entry and no balance names the type** (`in_use`, with the references counted
 * under a shared lock after the type's own row). A request that changes nothing
 * succeeds, writes no audit row and leaves `updated_at` alone. A change applies
 * to requests made afterwards only and rewrites nothing stored.
 */
final class UpdateLeaveTypeHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_TYPES;

    public const ACTION = 'leave_type_updated';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotUpdatableHere, HrRefusal::NotFound, HrRefusal::InUse];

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
    public function handle(UpdateLeaveType $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $id = Input::id($command->leaveTypeId, 'leave_type_id');

        Fields::only($command->fields, TypeRules::UPDATE_FIELDS, TypeRules::NOT_UPDATABLE);

        $this->tenant->get()->transaction(function () use ($command, $actorId, $id, $now): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('leave type', 'leave_type_id');
            }

            $current = $this->rows->inputOf($row);
            $merged = TypeRules::forUpdate($command->fields, $current);
            $changed = $merged->changedFrom($current);

            if ($changed === []) {
                return;
            }

            if ($merged->lockedFieldsChangedFrom($current) !== []) {
                $kinds = array_filter([
                    'leave_requests' => $this->requests->countByTypeShared($id),
                    'leave_ledger_entries' => $this->ledger->countByTypeShared($id),
                    'leave_balances' => $this->balances->countByTypeShared($id),
                ]);

                if ($kinds !== []) {
                    throw Refusals::inUse('leave type', $kinds);
                }
            }

            $this->rows->update($id, [
                'name' => $merged->name,
                'is_paid' => $merged->isPaid,
                'requires_balance' => $merged->requiresBalance,
                'counts_as' => $merged->countsAs->value,
                'allows_half_day' => $merged->allowsHalfDay,
                'allows_negative_balance' => $merged->allowsNegativeBalance,
                'annual_entitlement' => $merged->annualEntitlement->toStored(),
                'max_consecutive_days' => $merged->maxConsecutiveDays,
                'updated_at' => $now,
            ]);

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
