<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CreateSalaryStructure;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\SalaryStructureDraft;
use Flexipos\Payroll\Structures\SalaryStructureInput;
use Flexipos\Payroll\Structures\SalaryStructureReader;
use Flexipos\Payroll\Structures\SalaryStructureResult;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureAudit;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Create a salary structure with no lines (T-048 AC-18, AC-72, AC-73, AC-81,
 * plan Ruling 6). The order and the replay discipline are `CreatePayComponent`'s:
 * key and actor, the pure checks, the replay look-up outside the transaction, then
 * one transaction whose first read is the replay look-up again, then the code
 * look-up (component codes are a separate namespace), the insert and the audit
 * row; a unique violation is answered as the replay or `code_in_use`.
 *
 * A structure and a clone share one id space: a create that finds a stored row
 * with a non-null `cloned_from_id` under its id is an `idempotency_conflict`,
 * never a replay (AC-72.a). The description is never compared, and never written
 * to the audit row.
 */
final class CreateSalaryStructureHandler
{
    public const ACTION = 'salary_structure_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly SalaryStructureRows $rows,
        private readonly SalaryStructureWriter $writer,
        private readonly SalaryStructureReader $reader,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(CreateSalaryStructure $command): SalaryStructureResult
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);

        $draft = SalaryStructureInput::forCreate($command->fields);

        $stored = $this->rows->byIdUnlocked($draft->structureId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        try {
            return $this->tenant->get()->transaction(fn (): SalaryStructureResult => $this->create($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $violation) {
            $winner = $this->rows->byIdUnlocked($draft->structureId);

            if ($winner !== null) {
                return $this->answer($winner, $draft);
            }

            $holder = $this->rows->byCodeUnlocked($draft->code);

            if ($holder !== null) {
                throw $this->codeInUse((string) $holder->id);
            }

            throw $violation;
        }
    }

    private function create(SalaryStructureDraft $draft, string $actorId): SalaryStructureResult
    {
        $stored = $this->rows->byIdUnlocked($draft->structureId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        $holder = $this->rows->byCodeUnlocked($draft->code);

        if ($holder !== null) {
            throw $this->codeInUse((string) $holder->id);
        }

        $now = $this->clock->timestamp();

        $this->writer->insert([
            'id' => $draft->structureId,
            'code' => $draft->code,
            'name' => $draft->name,
            'description' => $draft->description,
            'cloned_from_id' => null,
            'is_active' => true,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_STRUCTURE,
            $draft->structureId,
            null,
            StructureAudit::created($draft->code, $draft->name),
        );

        return new SalaryStructureResult($this->view($draft->structureId), false);
    }

    private function answer(object $stored, SalaryStructureDraft $draft): SalaryStructureResult
    {
        if ($stored->cloned_from_id === null && (string) $stored->code === $draft->code) {
            return new SalaryStructureResult($this->view($draft->structureId), true);
        }

        throw PayrollRefused::because(
            PayrollRefusal::IdempotencyConflict,
            'This structure_id was already used for a different structure.',
            'structure_id',
        );
    }

    private function view(string $id): SalaryStructureView
    {
        return $this->reader->view($id) ?? throw new LogicException('The structure vanished inside its own transaction.');
    }

    private function codeInUse(string $holderId): PayrollRefused
    {
        return PayrollRefused::because(
            PayrollRefusal::CodeInUse,
            'The code is already used by a salary structure, live or deleted.',
            'code',
            ['holder_id' => $holderId],
        );
    }
}
