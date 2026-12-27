<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\SetSalaryOverride;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\OverrideMode;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Salaries\SalaryOverrideAudit;
use Flexipos\Payroll\Salaries\SalaryOverrideDraft;
use Flexipos\Payroll\Salaries\SalaryOverrideInput;
use Flexipos\Payroll\Salaries\SalaryOverrideResult;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Salaries\SalaryOverrideView;
use Flexipos\Payroll\Salaries\SalaryOverrideWriter;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\EmployeeRowLocks;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Set a salary override (T-048 AC-37 to AC-42, AC-72, AC-73, AC-79, AC-81;
 * T-050 plan Rulings 6 and 7, R-1 / D-52). The history of one (employee,
 * component) key is append-only and independent of the assignment history: this
 * operation reads neither an assignment nor a structure.
 *
 * **Order**: `payroll.salaries.manage` and the actor; the pure checks of
 * {@see SalaryOverrideInput::parse()}; the replay look-up outside the
 * transaction; then one transaction in which the employee rows are locked
 * (subject and actor, ascending), then the component (shared), and **the replay
 * look-up is made again as the first plain read**. After it: the employee, the
 * component, the wrong value field for its method, its being inactive (a clear
 * passes), the backdating rule, the pay lock, `no_change`, one insert and one
 * audit row. The retry on a unique-key violation is the assignment's.
 */
final class SetSalaryOverrideHandler
{
    public const ACTION = 'salary_override_set';

    /** The transaction is run at most this many times when a unique key collides (T-050 R-7, D-60). */
    private const COLLISION_ATTEMPTS = 2;

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeRowLocks $locks,
        private readonly EmployeeStandings $standings,
        private readonly PayComponentRows $components,
        private readonly SalaryOverrideRows $rows,
        private readonly SalaryOverrideWriter $writer,
        private readonly PayLock $payLock,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(SetSalaryOverride $command): SalaryOverrideResult
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_MANAGE);

        $draft = SalaryOverrideInput::parse($command->fields, $actorId);

        $stored = $this->rows->byIdUnlocked($draft->overrideId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->tenant->get()->transaction(fn (): SalaryOverrideResult => $this->setOverride($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
            } catch (UniqueConstraintViolationException $violation) {
                $winner = $this->rows->byIdUnlocked($draft->overrideId);

                if ($winner !== null) {
                    return $this->answer($winner, $draft);
                }

                if ($attempt === self::COLLISION_ATTEMPTS) {
                    throw $violation;
                }
            }
        }
    }

    private function setOverride(SalaryOverrideDraft $draft, string $actorId): SalaryOverrideResult
    {
        $this->locks->lock($draft->employeeId, [$actorId]);
        $this->components->lockSharedAscending([$draft->componentId]);

        $stored = $this->rows->byIdUnlocked($draft->overrideId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        if ($this->standings->standingOf($draft->employeeId) === EmployeeStanding::Unknown) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $componentCode = $this->overridableComponentCode($draft);

        $latest = $this->rows->latestOfKeyUnlocked($draft->employeeId, $draft->componentId);
        $revision = $this->revisionFor($latest, $draft->effectiveFrom);

        if ($this->payLock->isLocked($draft->employeeId, $draft->effectiveFrom)) {
            throw PayrollRefused::because(PayrollRefusal::DayLocked, 'The pay period of that date is locked.', 'effective_from');
        }

        if ($this->changesNothing($latest, $draft)) {
            throw PayrollRefused::because(PayrollRefusal::NoChange, 'The override in force on that date already says this.', 'effective_from');
        }

        $now = $this->clock->timestamp();

        $this->writer->insert([
            'id' => $draft->overrideId,
            'employee_id' => $draft->employeeId,
            'component_id' => $draft->componentId,
            'effective_from' => $draft->effectiveFrom,
            'revision' => $revision,
            'mode' => $draft->mode->value,
            'value' => $draft->value,
            'reason' => $draft->reason,
            'created_by' => $actorId,
            'created_at' => $now,
        ]);

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_OVERRIDE,
            $draft->overrideId,
            null,
            SalaryOverrideAudit::set($draft->overrideId, $draft->employeeId, $draft->componentId, $draft->effectiveFrom, $revision, $draft->mode->value),
        );

        // A new row is the greatest revision of its key and date by construction, so nothing supersedes it.
        // Money and a percentage are both written with four decimals, so one formatter serves either mode.
        return new SalaryOverrideResult(new SalaryOverrideView(
            $draft->overrideId,
            $draft->employeeId,
            $draft->componentId,
            $componentCode,
            $draft->effectiveFrom,
            $revision,
            $draft->mode->value,
            $draft->value === null ? null : Money::format($draft->value),
            false,
            $draft->reason,
            $actorId,
            $now,
        ), false);
    }

    /**
     * The code of the component this request may override: a live one, given the value field its method takes
     * and, unless the request is a clear, active. In that order (R-1 / D-52).
     */
    private function overridableComponentCode(SalaryOverrideDraft $draft): string
    {
        $component = $this->components->byIdUnlocked($draft->componentId);

        if ($component === null || $component->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::ComponentNotFound, 'No such pay component.', 'component_id');
        }

        $fixed = (string) $component->calculation === CalculationMethod::Fixed->value;

        if ($draft->mode !== OverrideMode::Clear && ($draft->mode === OverrideMode::Amount) !== $fixed) {
            throw PayrollRefused::because(
                PayrollRefusal::ValueMismatch,
                'The value field does not fit how the component is calculated.',
                $draft->mode->value,
            );
        }

        if ($draft->mode !== OverrideMode::Clear && ! (bool) $component->is_active) {
            throw PayrollRefused::because(PayrollRefusal::ComponentInactive, 'The pay component is not active.', 'component_id');
        }

        return (string) $component->code;
    }

    /**
     * The revision a row of this date gets: 1 after the latest date, the next one at it; an earlier date is refused.
     */
    private function revisionFor(?object $latest, string $effectiveFrom): int
    {
        if ($latest === null) {
            return 1;
        }

        $latestFrom = (string) $latest->effective_from;

        if ($effectiveFrom < $latestFrom) {
            throw PayrollRefused::because(
                PayrollRefusal::BackdatedBeforeLatest,
                'The effective_from is before the latest date already recorded.',
                'effective_from',
                ['latest_effective_from' => $latestFrom],
            );
        }

        return $effectiveFrom === $latestFrom ? (int) $latest->revision + 1 : 1;
    }

    /**
     * Whether the request would leave the key saying what it already says: a clear with no override in force, or
     * the same mode with an equal value. An equal value with no override in force changes something: it pins the
     * value (AC-42).
     */
    private function changesNothing(?object $latest, SalaryOverrideDraft $draft): bool
    {
        if ($draft->mode === OverrideMode::Clear) {
            return $latest === null || SalaryOverrideView::modeOf($latest) === OverrideMode::Clear;
        }

        return $latest !== null && $this->sameValue($latest, $draft);
    }

    /**
     * Whether a row has the request's mode and, for an amount or a percent, an equal value as exact decimals.
     */
    private function sameValue(object $row, SalaryOverrideDraft $draft): bool
    {
        if (SalaryOverrideView::modeOf($row) !== $draft->mode) {
            return false;
        }

        return $draft->value === null
            || Money::stored($draft->mode === OverrideMode::Amount ? $row->amount : $row->percent)->compareTo($draft->value) === 0;
    }

    /**
     * The stored row under this id, as a replay when everything the request says equals it, else a conflict.
     */
    private function answer(object $stored, SalaryOverrideDraft $draft): SalaryOverrideResult
    {
        if ((string) $stored->employee_id === $draft->employeeId
            && (string) $stored->component_id === $draft->componentId
            && (string) $stored->effective_from === $draft->effectiveFrom
            && $this->sameValue($stored, $draft)
            && ($stored->reason === null ? null : (string) $stored->reason) === $draft->reason) {
            return new SalaryOverrideResult(SalaryOverrideView::fromRow($stored), true);
        }

        throw PayrollRefused::because(
            PayrollRefusal::IdempotencyConflict,
            'This override_id was already used for a different override.',
            'override_id',
        );
    }
}
