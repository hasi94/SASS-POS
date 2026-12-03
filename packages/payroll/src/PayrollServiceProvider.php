<?php

declare(strict_types=1);

namespace Flexipos\Payroll;

use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\NoPayLock;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Settings\PayrollSettings;
use Illuminate\Support\ServiceProvider;

/**
 * The Payroll package's entry point into the host application (T-048 plan
 * Ruling 1; the T-038 HR provider shape).
 *
 * Registered explicitly in `modules/host/bootstrap/providers.php`. It declares
 * its four permission keys, its audit actions and its one setting to the
 * registries that sweep the loaded providers. It declares no route, command,
 * job or event (AC-5, AC-90): payroll is reached by calling its handlers. Its
 * one binding is the pay-lock seam (T-050 Ruling 4), which defaults to "no day
 * is locked" until the payroll run binds its own.
 */
final class PayrollServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresPermissions, DeclaresSettings
{
    /**
     * The pay-lock seam's default answer (T-050 AC-32, AC-87).
     */
    public function register(): void
    {
        $this->app->singleton(PayLock::class, NoPayLock::class);
    }

    /**
     * This package's declared audit actions (AC-66): twelve in T-048.
     *
     * @return array<string, list<string>>
     */
    public function auditActions(): array
    {
        return [PayrollAuditActions::MODULE => PayrollAuditActions::ALL];
    }

    /**
     * This package's four keys (AC-62), all company-wide.
     *
     * @return list<PermissionDeclaration>
     */
    public function permissionDeclarations(): array
    {
        return PayrollPermissions::declarations();
    }

    /**
     * The one setting (AC-6), declared once. The organization registry sync
     * writes it to `settings_registry`; this package never does.
     *
     * @return list<SettingDeclaration>
     */
    public function settingDeclarations(): array
    {
        return PayrollSettings::declarations();
    }
}
