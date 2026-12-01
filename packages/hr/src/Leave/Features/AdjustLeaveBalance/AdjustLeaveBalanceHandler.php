<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\AdjustLeaveBalance;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Balances\LeaveLedger;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\EntryRules;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Leave\Rules\ThirdPerson;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\LeaveNote;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use LogicException;

/**
 * Adjust a balance (T-044 plan step 11, AC-23, AC-24, D-22, D-49, D-51; Ruling
 * 4).
 *
 * **Order** (AC-24): permission, shape (an unknown field, the ids, the year,
 * `days`, `note`), the third-person rule, then one transaction that opens by
 * locking the employee's row and the actor's, ascending: the employee exists,
 * the type exists, is active and keeps a balance, and a **negative** adjustment
 * does not take `available` below zero on a type that does not allow it. The
 * `available` figure is derived from the ledger, never read from the stored
 * row. A positive adjustment is never refused for the balance.
 *
 * The note is stored in the ledger, where holders of the view key read it, and
 * is never in the audit row.
 */
final class AdjustLeaveBalanceHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_BALANCES;

    public const ACTION = 'leave_balance_adjusted';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::SelfApproval, HrRefusal::NotFound,
        HrRefusal::ReferenceNotFound, HrRefusal::ReferenceInactive, HrRefusal::InsufficientBalance,
    ];

    private const FIELDS = ['employee_id', 'leave_type_id', 'period_year', 'days', 'note'];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly TypeRows $types,
        private readonly LedgerRows $entries,
        private readonly LeaveLedger $ledger,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(AdjustLeaveBalance $command): AdjustLeaveBalanceResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        if ($actorId === null) {
            throw new LogicException('An authorized adjustment has an actor.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $now = WallClock::formatStorage($nowMs);
        $currentYear = EntryRules::utcYear($nowMs);

        Fields::only($command->fields, self::FIELDS);

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $command->fields)) {
                throw HrRefused::validation($field, "The {$field} is required.");
            }
        }

        $employeeId = Input::id($command->fields['employee_id'], 'employee_id');
        $typeId = Input::id($command->fields['leave_type_id'], 'leave_type_id');
        $year = EntryRules::year($command->fields['period_year'], $currentYear);
        $days = LeaveDays::parse($command->fields['days'], 'days', true);

        if ($days->isZero()) {
            throw HrRefused::validation('days', 'The days must not be zero.');
        }

        $note = LeaveNote::parse($command->fields['note'], 'note', true);

        ThirdPerson::assert($actorId, $employeeId);

        $entryId = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($actorId, $employeeId, $typeId, $year, $days, $note, $entryId, $now): void {
            if ($this->locks->lock($employeeId, [$actorId]) === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            $type = $this->types->liveByIdShared($typeId);

            if ($type === null) {
                throw Refusals::referenceNotFound('leave type', 'leave_type_id');
            }

            if (! (bool) $type->is_active) {
                throw Refusals::referenceInactive('leave type', 'leave_type_id');
            }

            if (! (bool) $type->requires_balance) {
                throw HrRefused::validation('leave_type_id', 'This leave type keeps no balance, so nothing can be adjusted.');
            }

            if ($days->isNegative() && ! (bool) $type->allows_negative_balance) {
                $available = $this->ledger->figures($employeeId, $typeId, $year)->available;

                if ($available->plus($days)->isNegative()) {
                    throw HrRefused::because(
                        HrRefusal::InsufficientBalance,
                        'The adjustment would take the balance below zero.',
                        'days',
                        ['available' => $available->toStored(), 'days' => $days->toStored()],
                    );
                }
            }

            $this->ledger->post($employeeId, $typeId, $year, [new Posting(LedgerKind::Adjustment, $days, null, $note, $entryId)], $actorId, $now);

            $after = $this->entries->byIdShared($entryId);

            $this->audit->record(
                LeaveAuditActions::MODULE,
                $actorId,
                self::ACTION,
                LeaveAuditActions::SUBJECT_LEDGER_ENTRY,
                $entryId,
                null,
                $after === null ? null : $this->entries->auditShape($after),
            );
        }, LeaveLimits::TRANSACTION_ATTEMPTS);

        return new AdjustLeaveBalanceResult($entryId, $days->toStored());
    }
}
