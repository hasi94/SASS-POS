<?php

declare(strict_types=1);

namespace Flexipos\Hr;

use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Illuminate\Support\ServiceProvider;

/**
 * The HR package's entry point into the host application (T-038).
 *
 * Registered explicitly in `modules/host/bootstrap/providers.php`, the way
 * the finance provider is (plan Ruling 1). It declares its ten permission
 * keys and its audit actions to the registries that sweep the loaded
 * providers; the org-chart binding and the employee-delete census arrive
 * with the steps that build what they declare.
 *
 * It declares no route, no command and no job (D-38).
 */
final class HrServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresPermissions
{
    public function register(): void
    {
        //
    }

    /**
     * This package's declared audit actions (T-017 Ruling 3).
     *
     * @return array<string, list<string>>
     */
    public function auditActions(): array
    {
        return [HrAuditActions::MODULE => HrAuditActions::ALL];
    }

    /**
     * This package's ten keys (AC-11, D-8).
     *
     * @return list<PermissionDeclaration>
     */
    public function permissionDeclarations(): array
    {
        return HrPermissions::declarations();
    }
}
