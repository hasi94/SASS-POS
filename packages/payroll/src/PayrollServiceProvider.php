<?php

declare(strict_types=1);

namespace Flexipos\Payroll;

use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Illuminate\Support\ServiceProvider;

/**
 * The Payroll package's entry point into the host application (T-048 plan
 * Ruling 1; the T-038 HR provider shape).
 *
 * Registered explicitly in `modules/host/bootstrap/providers.php`. It declares
 * its permission keys, audit actions and setting to the registries that sweep
 * the loaded providers. It declares no route, command, job, event or binding
 * (AC-5, AC-90): payroll is reached by calling its handlers.
 */
final class PayrollServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresPermissions, DeclaresSettings
{
    /**
     * @return array<string, list<string>>
     */
    public function auditActions(): array
    {
        return [];
    }

    /**
     * @return list<PermissionDeclaration>
     */
    public function permissionDeclarations(): array
    {
        return [];
    }

    /**
     * @return list<SettingDeclaration>
     */
    public function settingDeclarations(): array
    {
        return [];
    }
}
