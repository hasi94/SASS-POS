<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\AssignSalary;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Salaries\SalaryAssignmentAudit;
use Flexipos\Payroll\Salaries\SalaryAssignmentDraft;
use Flexipos\Payroll\Salaries\SalaryAssignmentInput;
use Flexipos\Payroll\Salaries\SalaryAssignmentResult;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryAssignmentView;
use Flexipos\Payroll\Salaries\SalaryAssignmentWriter;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\EmployeeRowLocks;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Assign a salary (T-048 AC-25 to AC-35, AC-72, AC-73, AC-79, AC-81; T-050 plan
 * Rulings 5 and 6). The history is append-only: a change is a new row, a
 * correction of the latest date is a new revision of it.
 *
 * **Order**: `payroll.salaries.manage` and the actor; the pure checks of
 * {@see SalaryAssignmentInput::parse()}; the replay look-up outside the
 * transaction; then one transaction in which the employee rows are locked
 * (subject and actor, ascending), then the structure (shared), and **the replay
 * look-up is made again as the first plain read**. After it: the employee, the
 * structure, the backdating rule, the pay lock, `no_change`, one insert and one
 * audit row.
 *
 * A unique-key violation, and nothing else, is answered by one retry of the
 * whole transaction: a same-id winner is answered as the replay or the conflict,
 * and a collision on the revision is read again from a fresh snapshot. A second
 * collision leaves as it is.
 */
final class AssignSalaryHandler
{
    public const ACTION = 'salary_assigned';

    /** The transaction is run at most this many times when a unique key collides (T-050 R-7, D-60). */
    private const COLLISION_ATTEMPTS = 2;

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeRowLocks $locks,
        private readonly EmployeeStandings $standings,
        private readonly SalaryStructureRows $structures,
        private readonly SalaryAssignmentRows $rows,
        private readonly SalaryAssignmentWriter $writer,
        private readonly PayLock $payLock,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(AssignSalary $command): SalaryAssignmentResult
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_MANAGE);

        $draft = SalaryAssignmentInput::parse($command->fields, $actorId);

        $stored = $this->rows->byIdUnlocked($draft->assignmentId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->tenant->get()->transaction(fn (): SalaryAssignmentResult => $this->assign($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
            } catch (UniqueConstraintViolationException $violation) {
                $winner = $this->rows->byIdUnlocked($draft->assignmentId);

                if ($winner !== null) {
                    return $this->answer($winner, $draft);
                }

                if ($attempt === self::COLLISION_ATTEMPTS) {
                    throw $violation;
                }
            }
        }
    }

    private function assign(SalaryAssignmentDraft $draft, string $actorId): SalaryAssignmentResult
    {
        $this->locks->lock($draft->employeeId, [$actorId]);

        if ($draft->structureId !== null) {
            $this->structures->byIdShared($draft->structureId);
        }

        $stored = $this->rows->byIdUnlocked($draft->assignmentId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        if ($this->standings->standingOf($draft->employeeId) === EmployeeStanding::Unknown) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $structureCode = $draft->structureId === null ? null : $this->assignableStructureCode($draft->structureId);

        $latest = $this->rows->latestUnlocked($draft->employeeId);
        $revision = $this->revisionFor($latest, $draft->effectiveFrom);

        if ($this->payLock->isLocked($draft->employeeId, $draft->effectiveFrom)) {
            throw PayrollRefused::because(PayrollRefusal::DayLocked, 'The pay period of that date is locked.', 'effective_from');
        }

        if ($latest !== null && $this->sameTerms($latest, $draft)) {
            throw PayrollRefused::because(PayrollRefusal::NoChange, 'The salary in force on that date already has these terms.', 'effective_from');
        }

        $row = [
            'id' => $draft->assignmentId,
            'employee_id' => $draft->employeeId,
            'effective_from' => $draft->effectiveFrom,
            'revision' => $revision,
            'salary_structure_id' => $draft->structureId,
            'basic_salary' => Money::format($draft->basicSalary),
            'pay_frequency' => $draft->payFrequency->value,
            'reason' => $draft->reason,
            'created_by' => $actorId,
            'created_at' => $this->clock->timestamp(),
        ];

        $this->writer->insert($row);

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_ASSIGNMENT,
            $draft->assignmentId,
            null,
            SalaryAssignmentAudit::assigned($draft->assignmentId, $draft->employeeId, $draft->effectiveFrom, $revision, $draft->structureId, $draft->payFrequency->value),
        );

        // A new row is the greatest revision of its date by construction, so nothing supersedes it.
        return new SalaryAssignmentResult(
            SalaryAssignmentView::fromRow((object) [...$row, 'salary_structure_code' => $structureCode, 'superseded' => false]),
            false,
        );
    }

    /**
     * The code of the structure a new assignment may name: a live, active one.
     */
    private function assignableStructureCode(string $structureId): string
    {
        $structure = $this->structures->byIdUnlocked($structureId);

        if ($structure === null || $structure->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'No such salary structure.', 'salary_structure_id');
        }

        if (! (bool) $structure->is_active) {
            throw PayrollRefused::because(PayrollRefusal::StructureInactive, 'The salary structure is not active.', 'salary_structure_id');
        }

        return (string) $structure->code;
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
     * Whether a row already says what the request says: structure, basic salary (as exact decimals) and frequency.
     * The reason is not a term of pay and is not compared. The latest row is the row in force at any date the
     * backdating check lets through.
     */
    private function sameTerms(object $row, SalaryAssignmentDraft $draft): bool
    {
        return ($row->salary_structure_id === null ? null : (string) $row->salary_structure_id) === $draft->structureId
            && Money::stored($row->basic_salary)->compareTo($draft->basicSalary) === 0
            && (string) $row->pay_frequency === $draft->payFrequency->value;
    }

    /**
     * The stored row under this id, as a replay when everything the request says equals it, else a conflict.
     */
    private function answer(object $stored, SalaryAssignmentDraft $draft): SalaryAssignmentResult
    {
        if ((string) $stored->employee_id === $draft->employeeId
            && (string) $stored->effective_from === $draft->effectiveFrom
            && $this->sameTerms($stored, $draft)
            && ($stored->reason === null ? null : (string) $stored->reason) === $draft->reason) {
            return new SalaryAssignmentResult(SalaryAssignmentView::fromRow($stored), true);
        }

        throw PayrollRefused::because(
            PayrollRefusal::IdempotencyConflict,
            'This assignment_id was already used for a different assignment.',
            'assignment_id',
        );
    }
}
