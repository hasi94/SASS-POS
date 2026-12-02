<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The four permission keys payroll declares (T-048 AC-62, D-18).
 *
 * All company-wide: pay is not branch-scoped, and a branch-scoped key would be
 * refused at a null scope. None is seeded into a role and none implies another
 * (a manage key does not give its view key, and the structure keys give nothing
 * on the salary keys). All four are declared in T-048, although the two salary
 * keys gate nothing until T-050 (AC-62.a).
 */
final class PayrollPermissions
{
    public const STRUCTURES_VIEW = 'payroll.structures.view';

    public const STRUCTURES_MANAGE = 'payroll.structures.manage';

    public const SALARIES_VIEW = 'payroll.salaries.view';

    public const SALARIES_MANAGE = 'payroll.salaries.manage';

    public const MODULE = 'payroll';

    public const GROUP = 'payroll';

    /** @var list<string> */
    public const KEYS = [
        self::STRUCTURES_VIEW,
        self::STRUCTURES_MANAGE,
        self::SALARIES_VIEW,
        self::SALARIES_MANAGE,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::STRUCTURES_VIEW, self::MODULE, self::GROUP, 'List and read pay components and salary structures.', false),
            new PermissionDeclaration(self::STRUCTURES_MANAGE, self::MODULE, self::GROUP, 'Create, update, deactivate, reactivate and delete pay components and salary structures, and set a structure\'s lines.', false),
            new PermissionDeclaration(self::SALARIES_VIEW, self::MODULE, self::GROUP, 'Read any employee\'s salary assignments, overrides and calculated pay.', false),
            new PermissionDeclaration(self::SALARIES_MANAGE, self::MODULE, self::GROUP, 'Assign salaries and set per-employee pay overrides for other employees.', false),
        ];
    }

    private function __construct() {}
}
