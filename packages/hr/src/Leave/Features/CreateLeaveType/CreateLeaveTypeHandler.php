<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\CreateLeaveType;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\TypeRules;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Create a leave type (T-044 plan step 10, AC-14, AC-15; the T-041 shift shape).
 *
 * Order: authorize, parse (every rejection that needs no lock), then one
 * transaction. Inside it the code is checked under a shared lock over the
 * unique index (a soft-deleted type keeps its code reserved). The unique index
 * is the backstop behind that pre-check: a violation is mapped to the same
 * `code_in_use` the pre-check would have given. A type has no employee, so no
 * employee row is locked. **No type exists after migration and none has a
 * default but the entitlement and the longest request** (D-4): what a type
 * means is the owner's data.
 */
final class CreateLeaveTypeHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_TYPES;

    public const ACTION = 'leave_type_created';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::CodeInUse];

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
    public function handle(CreateLeaveType $command): CreateLeaveTypeResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $draft = TypeRules::forCreate($command->fields);

        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($actorId, $draft, $id, $now): void {
            if ($this->rows->byCodeShared($draft->code) !== null) {
                throw $this->codeInUse();
            }

            try {
                $this->rows->insert([
                    'id' => $id,
                    'code' => $draft->code,
                    'name' => $draft->name,
                    'is_paid' => $draft->isPaid,
                    'requires_balance' => $draft->requiresBalance,
                    'counts_as' => $draft->countsAs->value,
                    'allows_half_day' => $draft->allowsHalfDay,
                    'allows_negative_balance' => $draft->allowsNegativeBalance,
                    'annual_entitlement' => $draft->annualEntitlement->toStored(),
                    'max_consecutive_days' => $draft->maxConsecutiveDays,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->codeInUse();
            }

            $after = $this->rows->liveForUpdate($id);

            $this->audit->record(
                LeaveAuditActions::MODULE,
                $actorId,
                self::ACTION,
                LeaveAuditActions::SUBJECT_TYPE,
                $id,
                null,
                $after === null ? null : $this->rows->auditShape($after),
            );
        }, LeaveLimits::TRANSACTION_ATTEMPTS);

        return new CreateLeaveTypeResult($id);
    }

    private function codeInUse(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::CodeInUse,
            'The code is already used by a leave type, live or deleted.',
            'code',
        );
    }
}
