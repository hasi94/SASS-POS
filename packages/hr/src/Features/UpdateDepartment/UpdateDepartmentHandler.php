<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateDepartment;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentInput;
use Flexipos\Hr\Departments\DepartmentReferences;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Departments\NameKey;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartmentHandler;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Update a department's name, head or branch (T-038 plan step 10, AC-22).
 *
 * Only a field whose value actually changes is re-validated, so a held
 * inactive branch does not block an unrelated rename. **A request that
 * changes nothing succeeds, writes no audit row and leaves `updated_at`
 * alone.** `code`, `parent_id`, `is_active`, `id` and `deleted_at` are
 * refused whole as `not_updatable_here` by the parse (D-21): `parent_id`
 * moves only through {@see MoveDepartmentHandler}.
 */
final class UpdateDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly DepartmentReferences $references,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(UpdateDepartment $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->departmentId, 'department_id');
        $requested = DepartmentInput::forUpdate($command->fields);

        $this->tenant->get()->transaction(function () use ($command, $id, $requested): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('department', 'department_id');
            }

            $changes = [];

            foreach ($requested as $field => $value) {
                if ($row->{$field} !== $value) {
                    $changes[$field] = $value;
                }
            }

            if ($changes === []) {
                return;
            }

            if (isset($changes['manager_employee_id'])) {
                $this->references->assertHead($changes['manager_employee_id']);
            }

            if (isset($changes['branch_id'])) {
                $this->references->assertBranch($changes['branch_id']);
            }

            if (isset($changes['name'])) {
                NameKey::assertFree(
                    $changes['name'],
                    $this->rows->siblingNamesForUpdate($row->parent_id === null ? null : (string) $row->parent_id, $id),
                );
            }

            $this->rows->update($id, $changes + ['updated_at' => $this->clock->timestamp()]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DEPARTMENT,
                $id,
                (array) $row,
                $after === null ? null : (array) $after,
            );
        }, 2);
    }
}
