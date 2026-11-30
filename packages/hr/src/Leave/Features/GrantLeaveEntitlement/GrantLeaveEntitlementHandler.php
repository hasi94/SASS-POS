<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GrantLeaveEntitlement;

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
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Grant an entitlement (T-044 plan step 11, AC-21, AC-22, D-22, D-39, D-49,
 * D-51; Ruling 4).
 *
 * **Order** (AC-22): permission, shape (an unknown field, the ids, the year,
 * `days` as a value), the third-person rule (nobody grants themselves leave),
 * then one transaction that opens by locking the employee's row and the
 * actor's, ascending: the employee exists (`not_found`, status not judged: a
 * probationer or a suspended person may be pre-granted), the type exists and is
 * active, keeps a balance, has an amount to grant, and no entitlement exists
 * for the triple (`already_granted`). The unique key over the entitlement
 * marker is the backstop behind that check and is mapped to the same refusal
 * only after a re-read finds an entitlement for the triple; any other unique
 * violation is rethrown. The check is a plain read taken after the employee lock
 * (T-044 fix round W-1): over an empty range a locking read would take a gap lock.
 *
 * The entry and the balance row are written by the one ledger writer in this
 * transaction. The audit row names the new ledger entry and carries ids, the
 * year and the days.
 */
final class GrantLeaveEntitlementHandler
{
    public const PERMISSION = LeavePermissions::MANAGE_BALANCES;

    public const ACTION = 'leave_entitlement_granted';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::SelfApproval, HrRefusal::NotFound,
        HrRefusal::ReferenceNotFound, HrRefusal::ReferenceInactive, HrRefusal::AlreadyGranted,
    ];

    private const FIELDS = ['employee_id', 'leave_type_id', 'period_year', 'days'];

    private const REQUIRED = ['employee_id', 'leave_type_id', 'period_year'];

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
    public function handle(GrantLeaveEntitlement $command): GrantLeaveEntitlementResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        if ($actorId === null) {
            throw new LogicException('An authorized grant has an actor.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $now = WallClock::formatStorage($nowMs);
        $currentYear = EntryRules::utcYear($nowMs);

        Fields::only($command->fields, self::FIELDS);

        foreach (self::REQUIRED as $field) {
            if (! array_key_exists($field, $command->fields)) {
                throw HrRefused::validation($field, "The {$field} is required.");
            }
        }

        $employeeId = Input::id($command->fields['employee_id'], 'employee_id');
        $typeId = Input::id($command->fields['leave_type_id'], 'leave_type_id');
        $year = EntryRules::year($command->fields['period_year'], $currentYear);
        $days = array_key_exists('days', $command->fields) ? $this->positive($command->fields['days']) : null;

        ThirdPerson::assert($actorId, $employeeId);

        $entryId = strtoupper((string) Str::ulid());

        $granted = $this->tenant->get()->transaction(function () use ($actorId, $employeeId, $typeId, $year, $days, $entryId, $now): LeaveDays {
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
                throw HrRefused::validation('leave_type_id', 'This leave type keeps no balance, so nothing can be granted.');
            }

            $amount = $days ?? LeaveDays::fromStored($type->annual_entitlement);

            if ($amount->isZero()) {
                throw HrRefused::validation('days', 'The days are required: this leave type has no yearly entitlement to grant.');
            }

            if ($this->entries->hasEntitlementUnlocked($employeeId, $typeId, $year)) {
                throw $this->alreadyGranted();
            }

            try {
                $this->ledger->post($employeeId, $typeId, $year, [new Posting(LedgerKind::Entitlement, $amount, null, null, $entryId)], $actorId, $now);
            } catch (UniqueConstraintViolationException $violation) {
                // The backstop, narrowed: it is "already granted" only when an entitlement for the triple is there to be
                // read (a current read, after the refused insert). Any other duplicate, the entry's own id or a request's
                // kind, is not a second grant and is not reported as one.
                if (! $this->entries->hasEntitlementShared($employeeId, $typeId, $year)) {
                    throw $violation;
                }

                throw $this->alreadyGranted();
            }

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

            return $amount;
        }, LeaveLimits::TRANSACTION_ATTEMPTS);

        return new GrantLeaveEntitlementResult($entryId, $granted->toStored());
    }

    /**
     * @throws HrRefused validation naming `days`
     */
    private function positive(mixed $value): LeaveDays
    {
        $days = LeaveDays::parse($value, 'days');

        if ($days->isZero()) {
            throw HrRefused::validation('days', 'The days must be above zero.');
        }

        return $days;
    }

    private function alreadyGranted(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::AlreadyGranted,
            'An entitlement is already granted for this employee, leave type and year; a top-up is an adjustment.',
            'period_year',
        );
    }
}
