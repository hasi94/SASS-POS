<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CloneSalaryStructure;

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
use Flexipos\Payroll\Structures\StructureLineRows;
use Flexipos\Payroll\Structures\StructureLineWriter;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Clone a salary structure, lines and all (T-048 AC-23, AC-31, AC-72.a, plan
 * Ruling 6): the supported way to change what an assigned structure pays.
 *
 * **Order**: key and actor; the pure checks; the replay look-up outside the
 * transaction (compares the code and the source: the stored `cloned_from_id`);
 * then one transaction: **the source's shared lock first** (it judges nothing),
 * then the replay look-up again as the first plain read, then the source
 * (`structure_not_found` naming `source_structure_id`; an inactive or assigned
 * source is accepted), then `code_in_use`, the insert, the lines copied exactly
 * (an inactive component's line included: deactivation never changes a figure),
 * and the audit row. No component lock is taken: every copied line names a
 * component a live structure (the source) already names, so a concurrent delete
 * or method change of it is refused whichever commits first.
 */
final class CloneSalaryStructureHandler
{
    public const ACTION = 'salary_structure_cloned';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly SalaryStructureRows $rows,
        private readonly StructureLineRows $lineRows,
        private readonly StructureLineWriter $lineWriter,
        private readonly SalaryStructureWriter $writer,
        private readonly SalaryStructureReader $reader,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(CloneSalaryStructure $command): SalaryStructureResult
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);

        $draft = SalaryStructureInput::forClone($command->fields);

        $stored = $this->rows->byIdUnlocked($draft->structureId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        try {
            return $this->tenant->get()->transaction(fn (): SalaryStructureResult => $this->cloneInto($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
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

    private function cloneInto(SalaryStructureDraft $draft, string $actorId): SalaryStructureResult
    {
        $sourceId = (string) $draft->sourceStructureId;

        $this->rows->byIdShared($sourceId);

        $stored = $this->rows->byIdUnlocked($draft->structureId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        $source = $this->rows->byIdUnlocked($sourceId);

        if ($source === null || $source->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'The source salary structure does not exist.', 'source_structure_id');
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
            'cloned_from_id' => $sourceId,
            'is_active' => true,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $lines = array_map(static function (object $row): array {
            $isAmount = $row->amount !== null;

            return [
                'component_id' => (string) $row->component_id,
                'mode' => $isAmount ? 'amount' : 'percent',
                'value' => Money::stored($isAmount ? $row->amount : $row->percent),
            ];
        }, $this->lineRows->ofStructureUnlocked($sourceId));

        $this->lineWriter->insertLines($draft->structureId, $lines);

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_STRUCTURE,
            $draft->structureId,
            null,
            StructureAudit::cloned($draft->code, $draft->name, $sourceId, count($lines)),
        );

        return new SalaryStructureResult($this->view($draft->structureId), false);
    }

    /**
     * The stored row under this id, as a replay when it is a clone of the same source with the same code (the
     * clone's own lines are never compared: they are edited right after, AC-31), else a conflict.
     */
    private function answer(object $stored, SalaryStructureDraft $draft): SalaryStructureResult
    {
        if ($stored->cloned_from_id !== null
            && strtoupper((string) $stored->cloned_from_id) === $draft->sourceStructureId
            && (string) $stored->code === $draft->code) {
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
