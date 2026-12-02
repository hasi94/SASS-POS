<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetSalaryStructure;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\SalaryStructureReader;
use Flexipos\Payroll\Structures\SalaryStructureView;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Input;

/**
 * Read one salary structure (T-048 AC-24, AC-60, AC-77): `payroll.structures.view`
 * first, then the id (malformed is `validation`), then two plain statements: the
 * structure with its count of assignments, and its lines joined to their
 * components, earnings first then deductions, each by code. A soft-deleted
 * structure is returned with its mark. No lock, no transaction, no audit row.
 */
final class GetSalaryStructureHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly SalaryStructureReader $reader,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(GetSalaryStructure $command): SalaryStructureView
    {
        $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);

        $id = Input::id($command->structureId, 'structure_id');

        return $this->reader->view($id)
            ?? throw PayrollRefused::because(PayrollRefusal::StructureNotFound, 'The salary structure does not exist.', 'structure_id');
    }
}
