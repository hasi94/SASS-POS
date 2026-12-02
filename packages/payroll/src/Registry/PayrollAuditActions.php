<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Registry;

/**
 * The audit actions payroll declares (T-048 AC-66, D-21), under module
 * `payroll`.
 *
 * `ALL` is built from each handler's `ACTION` constant and grows with each
 * slice (the `LeaveAuditActions` precedent): twelve in T-048, fourteen once
 * T-050 adds `salary_assigned` and `salary_override_set`. The audit writer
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
    public const ALL = [];

    private function __construct() {}
}
