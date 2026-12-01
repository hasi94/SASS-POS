<?php

declare(strict_types=1);

namespace Flexipos\Hr;

use Flexipos\Contracts\Access\DeclaresEmployeeDependents;
use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\EmployeeDependents;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Contracts\Hr\OrgChart;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Hr\Attendance\Payroll\DatabasePayrollAttendance;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Documents\FilesystemStagedFileReader;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Leave\Payroll\DatabasePayrollLeave;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Settings\LeaveSettings;
use Flexipos\Hr\Org\DatabaseOrgChart;
use Flexipos\Hr\Org\HrEmployeeDependents;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Illuminate\Support\ServiceProvider;

/**
 * The HR package's entry point into the host application (T-038).
 *
 * Registered explicitly in `modules/host/bootstrap/providers.php`, the way
 * the finance provider is (plan Ruling 1). It declares its ten permission
 * keys and its audit actions to the registries that sweep the loaded
 * providers, binds the org-chart read contract to its own implementation, and
 * declares what it tells access's employee delete (a department head, direct
 * reports).
 *
 * It declares no route, no command and no job (D-38).
 */
final class HrServiceProvider extends ServiceProvider implements DeclaresAuditActions, DeclaresEmployeeDependents, DeclaresPermissions, DeclaresSettings
{
    public function register(): void
    {
        // Plan Ruling 4, AC-82: the one read contract other packages ask who
        // manages whom. Exactly one implementation, so a container binding.
        $this->app->singleton(OrgChart::class, DatabaseOrgChart::class);

        // T-041 Ruling 9: what payroll reads and locks of attendance, and nothing else.
        $this->app->singleton(PayrollAttendance::class, DatabasePayrollAttendance::class);

        // T-044 Ruling 11: what payroll reads of leave, and nothing else. No lock, no unlock.
        $this->app->singleton(PayrollLeave::class, DatabasePayrollLeave::class);

        // Plan Ruling 11: every touch of a staged file's bytes goes through
        // this one seam, so a test binds a counting reader.
        // Review W-2: it is given the staging directory and the document
        // root so a staged path can be refused when it names a stored
        // document or lies outside staging.
        $this->app->singleton(StagedFileReader::class, static function ($app): StagedFileReader {
            $staging = $app['config']->get('hr.documents.staging_dir');
            $root = $app['config']->get('files.document_root');

            return new FilesystemStagedFileReader(
                is_string($staging) && $staging !== '' ? $staging : null,
                is_string($root) && $root !== '' ? $root : null,
            );
        });
    }

    /**
     * What this package tells access's employee delete (T-038 Ruling 5, D-35).
     *
     * @return list<class-string<EmployeeDependents>>
     */
    public function employeeDependents(): array
    {
        return [HrEmployeeDependents::class];
    }

    /**
     * This package's declared audit actions (T-017 Ruling 3).
     *
     * @return array<string, list<string>>
     */
    public function auditActions(): array
    {
        return [HrAuditActions::MODULE => [...HrAuditActions::ALL, ...AttendanceAuditActions::ALL, ...LeaveAuditActions::ALL]];
    }

    /**
     * This package's keys: T-038's ten (AC-11, D-8), all company-wide,
     * followed by attendance's ten (T-041 AC-9, D-5), five of them
     * branch-scoped, followed by leave's six (T-044 AC-9, D-17), three of them
     * branch-scoped.
     *
     * @return list<PermissionDeclaration>
     */
    public function permissionDeclarations(): array
    {
        return [...HrPermissions::declarations(), ...AttendancePermissions::declarations(), ...LeavePermissions::declarations()];
    }

    /**
     * Attendance's eight settings, declared once (T-041 AC-12, D-42), followed
     * by leave's one (T-044 AC-12, D-46). The organization registry sync writes
     * them to `settings_registry`; this package never does.
     *
     * @return list<SettingDeclaration>
     */
    public function settingDeclarations(): array
    {
        return [...AttendanceSettings::declarations(), ...LeaveSettings::declarations()];
    }
}
