<?php

declare(strict_types=1);

namespace Flexipos\Hr\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The ten permission keys this package owns (T-038 AC-11, D-8, plan Ruling
 * 10).
 *
 * **All ten are `is_branch_scoped = false`**: HR data is company-wide and
 * every handler asks the resolver at a null scope, so a branch-scoped key
 * would refuse every request. `view_sensitive` and `view_confidential` are
 * tiers checked inside a read, never operation keys, and a manage key never
 * implies either.
 *
 * The declarations are values, not rows: the registry sync is the only
 * writer of `permissions`.
 */
final class HrPermissions
{
    public const EMPLOYEES_VIEW = 'hr.employees.view';

    public const EMPLOYEES_VIEW_SENSITIVE = 'hr.employees.view_sensitive';

    public const EMPLOYEES_MANAGE = 'hr.employees.manage';

    public const DEPARTMENTS_VIEW = 'hr.departments.view';

    public const DEPARTMENTS_MANAGE = 'hr.departments.manage';

    public const DESIGNATIONS_VIEW = 'hr.designations.view';

    public const DESIGNATIONS_MANAGE = 'hr.designations.manage';

    public const DOCUMENTS_VIEW = 'hr.documents.view';

    public const DOCUMENTS_VIEW_CONFIDENTIAL = 'hr.documents.view_confidential';

    public const DOCUMENTS_MANAGE = 'hr.documents.manage';

    /** The module name every declaration here carries. */
    public const MODULE = 'hr';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::EMPLOYEES_VIEW,
        self::EMPLOYEES_VIEW_SENSITIVE,
        self::EMPLOYEES_MANAGE,
        self::DEPARTMENTS_VIEW,
        self::DEPARTMENTS_MANAGE,
        self::DESIGNATIONS_VIEW,
        self::DESIGNATIONS_MANAGE,
        self::DOCUMENTS_VIEW,
        self::DOCUMENTS_VIEW_CONFIDENTIAL,
        self::DOCUMENTS_MANAGE,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::EMPLOYEES_VIEW, self::MODULE, 'employees', 'List and read employee profiles in the directory shape.', false),
            new PermissionDeclaration(self::EMPLOYEES_VIEW_SENSITIVE, self::MODULE, 'employees', 'Read the sensitive personal fields of an employee profile (needs the view key as well).', false),
            new PermissionDeclaration(self::EMPLOYEES_MANAGE, self::MODULE, 'employees', 'Create and update employee profiles.', false),
            new PermissionDeclaration(self::DEPARTMENTS_VIEW, self::MODULE, 'departments', 'List and read departments and the department tree.', false),
            new PermissionDeclaration(self::DEPARTMENTS_MANAGE, self::MODULE, 'departments', 'Create, update, move, deactivate, reactivate and delete departments.', false),
            new PermissionDeclaration(self::DESIGNATIONS_VIEW, self::MODULE, 'designations', 'List and read designations.', false),
            new PermissionDeclaration(self::DESIGNATIONS_MANAGE, self::MODULE, 'designations', 'Create, update, deactivate, reactivate and delete designations.', false),
            new PermissionDeclaration(self::DOCUMENTS_VIEW, self::MODULE, 'documents', 'List, read and download employee documents that are not confidential.', false),
            new PermissionDeclaration(self::DOCUMENTS_VIEW_CONFIDENTIAL, self::MODULE, 'documents', 'See confidential employee documents (needs the documents view key as well).', false),
            new PermissionDeclaration(self::DOCUMENTS_MANAGE, self::MODULE, 'documents', 'Add, update and delete employee documents.', false),
        ];
    }

    private function __construct() {}
}
