<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ReplaceStructureLines;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\LineDiff;
use Flexipos\Payroll\Structures\SalaryStructureReader;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureAudit;
use Flexipos\Payroll\Structures\StructureCensus;
use Flexipos\Payroll\Structures\StructureLineRows;
use Flexipos\Payroll\Structures\StructureLinesInput;
use Flexipos\Payroll\Structures\StructureLineWriter;
use Flexipos\Payroll\Structures\SuppliedLine;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use LogicException;

/**
 * Replace a structure's lines with exactly the supplied set (T-048 AC-21, AC-22,
 * AC-22.a, AC-74, AC-80, plan Ruling 6, SP-4, SP-5).
 *
 * **Order**: key and actor; the pure checks ({@see StructureLinesInput::parse()}:
 * the body, `structure_id`, the shape of `lines`, each line in position order);
 * then one transaction. **Lock order** (Ruling 9): the structure row exclusively,
 * then the supplied components shared in ascending id order, both judging
 * nothing. **Every deciding read is a plain read after the last lock**: the
 * structure (`structure_not_found`), the census of assignments (`in_use`: a
 * structure that has ever been assigned is frozen), the stored lines, the
 * components; then per line in position order `component_not_found`,
 * `value_mismatch` for the wrong field, `component_inactive` (unless it is
 * already one of the structure's lines).
 *
 * The write is a diff: lines to remove are deleted first (so a changed line's
 * unique key is free), then lines to add are inserted; **no line row is ever
 * updated**. A set equal to the stored one writes nothing and no audit row. A
 * component that is only removed needs no lock: removal lowers its use.
 */
final class ReplaceStructureLinesHandler
{
    public const ACTION = 'salary_structure_lines_replaced';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly SalaryStructureRows $structures,
        private readonly PayComponentRows $components,
        private readonly StructureLineRows $lineRows,
        private readonly StructureCensus $census,
        private readonly StructureLineWriter $lineWriter,
        private readonly SalaryStructureWriter $structureWriter,
        private readonly SalaryStructureReader $reader,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(ReplaceStructureLines $command): SalaryStructureView
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);

        $parsed = StructureLinesInput::parse($command->fields);

        return $this->tenant->get()->transaction(
            fn (): SalaryStructureView => $this->replace($parsed['structure_id'], $parsed['lines'], $actorId),
            PayrollLimits::TRANSACTION_ATTEMPTS,
        );
    }

    /**
     * @param  list<SuppliedLine>  $supplied
     */
    private function replace(string $structureId, array $supplied, string $actorId): SalaryStructureView
    {
        $componentIds = array_map(static fn (SuppliedLine $line): string => $line->componentId, $supplied);

        $this->structures->byIdForUpdate($structureId);
        $this->components->lockSharedAscending($componentIds);

        $structure = $this->structures->byIdUnlocked($structureId);

        if ($structure === null || $structure->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'The salary structure does not exist.', 'structure_id');
        }

        $assignments = $this->census->assignmentsUnlocked($structureId);

        if ($assignments > 0) {
            throw PayrollRefused::because(
                PayrollRefusal::InUse,
                'The salary structure is assigned, so its lines can no longer change.',
                'structure_id',
                ['assignments' => $assignments],
            );
        }

        $stored = $this->lineRows->ofStructureUnlocked($structureId);
        $found = $this->components->manyUnlocked($componentIds);

        $storedComponents = [];

        foreach ($stored as $row) {
            $storedComponents[strtoupper((string) $row->component_id)] = true;
        }

        foreach ($supplied as $line) {
            $path = 'lines.'.$line->position;
            $component = $found[$line->componentId] ?? null;

            if ($component === null || $component->deleted_at !== null) {
                throw PayrollRefused::because(PayrollRefusal::ComponentNotFound, 'The pay component does not exist.', $path.'.component_id');
            }

            $expected = (string) $component->calculation === 'fixed' ? 'amount' : 'percent';

            if ($line->mode !== $expected) {
                throw PayrollRefused::because(
                    PayrollRefusal::ValueMismatch,
                    'The value does not fit the component\'s calculation.',
                    $path.'.'.$line->mode,
                );
            }

            if (! (bool) $component->is_active && ! isset($storedComponents[$line->componentId])) {
                throw PayrollRefused::because(PayrollRefusal::ComponentInactive, 'The pay component is inactive.', $path.'.component_id');
            }
        }

        $diff = LineDiff::of($stored, $supplied);

        if ($diff->isEmpty()) {
            return $this->view($structureId);
        }

        $this->lineWriter->deleteLines($structureId, $diff->removeIds);
        $this->lineWriter->insertLines($structureId, array_map(
            static fn (SuppliedLine $line): array => ['component_id' => $line->componentId, 'mode' => $line->mode, 'value' => $line->value],
            $diff->add,
        ));
        $this->structureWriter->touch($structureId, $this->clock->timestamp());

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_STRUCTURE,
            $structureId,
            null,
            StructureAudit::linesReplaced((string) $structure->code, count($supplied), $diff->componentsAdded, $diff->componentsRemoved, $diff->componentsChanged),
        );

        return $this->view($structureId);
    }

    private function view(string $id): SalaryStructureView
    {
        return $this->reader->view($id) ?? throw new LogicException('The structure vanished inside its own transaction.');
    }
}
