<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\DeleteSalaryStructure;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\SalaryStructureReader;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureAudit;
use Flexipos\Payroll\Structures\StructureCensus;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;

/**
 * Delete (soft-delete) a salary structure (T-048 AC-20, plan Ruling 6).
 *
 * **Order**: key and actor; the id (malformed is `validation`, judged first); one
 * transaction: the row's exclusive lock first (it judges nothing), then the plain
 * read (`structure_not_found` for an unknown or soft-deleted id), then the census of assignments (`in_use` with the count as context); one audit row.
 */
final class DeleteSalaryStructureHandler
{
    public const ACTION = 'salary_structure_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly SalaryStructureRows $rows,
        private readonly SalaryStructureWriter $writer,
        private readonly StructureCensus $census,
        private readonly SalaryStructureReader $reader,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(DeleteSalaryStructure $command): SalaryStructureView
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);
        $id = Input::id($command->structureId, 'structure_id');

        return $this->tenant->get()->transaction(fn (): SalaryStructureView => $this->apply($id, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
    }

    private function apply(string $id, string $actorId): SalaryStructureView
    {
        $this->rows->byIdForUpdate($id);

        $row = $this->rows->byIdUnlocked($id);

        if ($row === null || $row->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'The salary structure does not exist.', 'structure_id');
        }

        $assignments = $this->census->assignmentsUnlocked($id);

        if ($assignments > 0) {
            throw PayrollRefused::because(
                PayrollRefusal::InUse,
                'The salary structure is assigned and cannot be deleted.',
                'structure_id',
                ['assignments' => $assignments],
            );
        }

        $this->writer->softDelete($id, $this->clock->timestamp());

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_STRUCTURE,
            $id,
            null,
            StructureAudit::deleted((string) $row->code),
        );

        return $this->reader->view($id) ?? throw new \LogicException('The structure vanished inside its own transaction.');
    }
}
