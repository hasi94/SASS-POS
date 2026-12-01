<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The six permission keys leave adds to the HR module (T-044 AC-9, D-17, plan
 * Ruling 12).
 *
 * **Three are branch-scoped, three company-wide.** A request, a request on
 * someone else's behalf and a decision each name one branch, so the three
 * *acts* are asked at that branch (`is_branch_scoped = true`): a holder granted
 * at branch X is refused at branch Y, a company-wide grant satisfies any
 * branch, and a branch-scoped key asked with no branch is refused. Reading,
 * defining leave types and granting or adjusting balances stay company-wide:
 * a type and a balance are company data.
 *
 * The declarations are values, not rows: the registry sync is the only writer
 * of `permissions`. Module `hr`, group `leave`.
 */
final class LeavePermissions
{
    public const VIEW = 'hr.leave.view';

    public const MANAGE_TYPES = 'hr.leave.manage_types';

    public const MANAGE_BALANCES = 'hr.leave.manage_balances';

    public const REQUEST = 'hr.leave.request';

    public const REQUEST_OTHERS = 'hr.leave.request_others';

    public const APPROVE = 'hr.leave.approve';

    /** The module every declaration here carries (the same module as T-038's ten and T-041's ten). */
    public const MODULE = 'hr';

    public const GROUP = 'leave';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::VIEW,
        self::MANAGE_TYPES,
        self::MANAGE_BALANCES,
        self::REQUEST,
        self::REQUEST_OTHERS,
        self::APPROVE,
    ];

    /**
     * The three asked at a branch (D-17).
     *
     * @var list<string>
     */
    public const BRANCH_SCOPED = [
        self::REQUEST,
        self::REQUEST_OTHERS,
        self::APPROVE,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::VIEW, self::MODULE, self::GROUP, 'List and read leave types, leave requests, another employee\'s leave balances and the leave ledger.', false),
            new PermissionDeclaration(self::MANAGE_TYPES, self::MODULE, self::GROUP, 'Create, update, deactivate, reactivate and delete leave types.', false),
            new PermissionDeclaration(self::MANAGE_BALANCES, self::MODULE, self::GROUP, 'Grant yearly leave entitlements and adjust leave balances.', false),
            new PermissionDeclaration(self::REQUEST, self::MODULE, self::GROUP, 'Request and cancel one\'s own leave, and read one\'s own leave balance, at a branch.', true),
            new PermissionDeclaration(self::REQUEST_OTHERS, self::MODULE, self::GROUP, 'Request and cancel leave on behalf of another employee, at a branch.', true),
            new PermissionDeclaration(self::APPROVE, self::MODULE, self::GROUP, 'Approve, reject and revoke leave at a branch.', true),
        ];
    }

    private function __construct() {}
}
