<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Registry;

use Flexipos\Payroll\Features\AssignSalary\AssignSalaryHandler;
use Flexipos\Payroll\Features\CloneSalaryStructure\CloneSalaryStructureHandler;
use Flexipos\Payroll\Features\CreatePayComponent\CreatePayComponentHandler;
use Flexipos\Payroll\Features\CreateSalaryStructure\CreateSalaryStructureHandler;
use Flexipos\Payroll\Features\DeactivatePayComponent\DeactivatePayComponentHandler;
use Flexipos\Payroll\Features\DeactivateSalaryStructure\DeactivateSalaryStructureHandler;
use Flexipos\Payroll\Features\DeletePayComponent\DeletePayComponentHandler;
use Flexipos\Payroll\Features\DeleteSalaryStructure\DeleteSalaryStructureHandler;
use Flexipos\Payroll\Features\ReactivatePayComponent\ReactivatePayComponentHandler;
use Flexipos\Payroll\Features\ReactivateSalaryStructure\ReactivateSalaryStructureHandler;
use Flexipos\Payroll\Features\ReplaceStructureLines\ReplaceStructureLinesHandler;
use Flexipos\Payroll\Features\SetSalaryOverride\SetSalaryOverrideHandler;
use Flexipos\Payroll\Features\UpdatePayComponent\UpdatePayComponentHandler;
use Flexipos\Payroll\Features\UpdateSalaryStructure\UpdateSalaryStructureHandler;

/**
 * The audit actions payroll declares (T-048 AC-66, D-21), under module
 * `payroll`.
 *
 * `ALL` is built from each handler's `ACTION` constant and grows with each
 * slice (the `LeaveAuditActions` precedent): fourteen, the twelve of T-048 and
 * T-050's `salary_assigned` and `salary_override_set`. The audit writer
 * refuses an undeclared action.
 */
final class PayrollAuditActions
{
    public const MODULE = 'payroll';

    public const SUBJECT_COMPONENT = 'pay_component';

    public const SUBJECT_STRUCTURE = 'salary_structure';

    public const SUBJECT_ASSIGNMENT = 'salary_assignment';

    public const SUBJECT_OVERRIDE = 'salary_override';

    /** @var list<string> */
    public const ALL = [
        CreatePayComponentHandler::ACTION,
        UpdatePayComponentHandler::ACTION,
        DeactivatePayComponentHandler::ACTION,
        ReactivatePayComponentHandler::ACTION,
        DeletePayComponentHandler::ACTION,
        CreateSalaryStructureHandler::ACTION,
        UpdateSalaryStructureHandler::ACTION,
        DeactivateSalaryStructureHandler::ACTION,
        ReactivateSalaryStructureHandler::ACTION,
        DeleteSalaryStructureHandler::ACTION,
        ReplaceStructureLinesHandler::ACTION,
        CloneSalaryStructureHandler::ACTION,
        AssignSalaryHandler::ACTION,
        SetSalaryOverrideHandler::ACTION,
    ];

    private function __construct() {}
}
