<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\UpdateSalaryStructure;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\SalaryStructureChanges;
use Flexipos\Payroll\Structures\SalaryStructureInput;
use Flexipos\Payroll\Structures\SalaryStructureReader;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureAudit;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use LogicException;

/**
 * Update a salary structure's name and description (T-048 AC-19, plan Ruling 6).
 *
 * **Order**: key and actor; `structure_id` (malformed is `validation`, judged
 * before the body); the body ({@see SalaryStructureInput::forUpdate()}: `code` is
 * `field_immutable`, `is_active` is `not_updatable_here`, `lines` is unknown);
 * then one transaction: the structure row's exclusive lock, the plain read
 * (`structure_not_found`), a no-change check (nothing written, no audit row), the
 * update. An assigned structure may still be renamed: a name is not pay. The
 * audit row names which fields changed, **never the description's value**.
 */
final class UpdateSalaryStructureHandler
{
    public const ACTION = 'salary_structure_updated';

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
    public function handle(UpdateSalaryStructure $command): SalaryStructureView
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);
        $id = Input::id($command->structureId, 'structure_id');
        $changes = SalaryStructureInput::forUpdate($command->fields);

        return $this->tenant->get()->transaction(fn (): SalaryStructureView => $this->update($id, $changes, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
    }

    private function update(string $id, SalaryStructureChanges $changes, string $actorId): SalaryStructureView
    {
        $this->rows->byIdForUpdate($id);

        $row = $this->rows->byIdUnlocked($id);

        if ($row === null || $row->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'The salary structure does not exist.', 'structure_id');
        }

        $write = [];
        $changed = [];
        $oldName = null;

        if ($changes->name !== null && $changes->name !== (string) $row->name) {
            $write['name'] = $changes->name;
            $changed[] = 'name';
            $oldName = (string) $row->name;
        }

        $storedDescription = $row->description === null ? null : (string) $row->description;

        if ($changes->descriptionSupplied && $changes->description !== $storedDescription) {
            $write['description'] = $changes->description;
            $changed[] = 'description';
        }

        if ($write === []) {
            return $this->view($id);
        }

        $this->writer->update($id, $write, $this->clock->timestamp());

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_STRUCTURE,
            $id,
            StructureAudit::updatedBefore($oldName),
            StructureAudit::updatedAfter((string) $row->code, $changes->name ?? (string) $row->name, $changed),
        );

        return $this->view($id);
    }

    private function view(string $id): SalaryStructureView
    {
        return $this->reader->view($id) ?? throw new LogicException('The structure vanished inside its own transaction.');
    }
}
