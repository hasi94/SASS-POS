<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Access;

/**
 * What the tenant database says about one employee's standing to act (T-041
 * plan Ruling 2, D-6).
 *
 * Three states and not two, because the refusals that follow from them differ:
 * an employee that does not exist is `not_found`, one that exists and may not
 * act (any status outside access's acting set) is `employee_not_active`, and a
 * caller that could only ask "may they act" would have to guess which.
 */
enum EmployeeStanding: string
{
    /** No `employees` row holds this id. A soft-deleted row counts as absent. */
    case Unknown = 'unknown';

    /** The employee is live and its status is outside access's acting set. */
    case NotActing = 'not_acting';

    /** The employee is live and its status is in access's acting set. */
    case Acting = 'acting';
}
