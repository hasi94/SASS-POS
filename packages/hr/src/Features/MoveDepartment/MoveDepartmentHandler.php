<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\MoveDepartment;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Departments\DepartmentRules;
use Flexipos\Hr\Departments\NameKey;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Move a department under another parent, or to the top level (T-038 plan
 * step 10, AC-18, AC-19, AC-23).
 *
 * **Every `departments` row is locked, `FOR UPDATE`, in id order** (the
 * finance re-parent precedent): a move reads the whole subtree, and a
 * concurrent child create below a descendant would otherwise slip past the
 * depth check. Moves are rare and a tenant's tree is small. Everything is
 * then decided in PHP on the locked rows, which is engine-portable: no
 * recursive SQL. The lock is `[ENGINE]`, NOT VERIFIED on the stand-in; its
 * presence is a source construction (plan step 24).
 *
 * Moving to the current parent is a no-op, not a refusal, and writes no
 * audit row. The rules run in AC-19's order, then the name rule (AC-18)
 * against the live siblings of the new parent. Only the target is audited;
 * the subtree moves with it and has no stored path to rewrite.
 */
final class MoveDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_moved';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(MoveDepartment $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->departmentId, 'department_id');
        $newParentId = $command->newParentId === null ? null : Input::id($command->newParentId, 'parent_id');

        $this->tenant->get()->transaction(function () use ($command, $id, $newParentId): void {
            $live = [];
            $target = null;
            $siblingNames = [];

            foreach ($this->rows->allForUpdate() as $row) {
                if ($row->deleted_at !== null) {
                    continue;
                }

                $live[(string) $row->id] = [
                    'parent_id' => $row->parent_id === null ? null : (string) $row->parent_id,
                    'is_active' => (bool) $row->is_active,
                ];

                if ((string) $row->id === $id) {
                    $target = $row;
                } elseif (($row->parent_id === null ? null : (string) $row->parent_id) === $newParentId) {
                    $siblingNames[] = (string) $row->name;
                }
            }

            if ($target === null) {
                throw Refusals::notFound('department', 'department_id');
            }

            if (($target->parent_id === null ? null : (string) $target->parent_id) === $newParentId) {
                return;
            }

            DepartmentRules::checkParent($id, $newParentId, $live);

            NameKey::assertFree((string) $target->name, $siblingNames);

            $this->rows->update($id, ['parent_id' => $newParentId, 'updated_at' => $this->clock->timestamp()]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DEPARTMENT,
                $id,
                (array) $target,
                $after === null ? null : (array) $after,
            );
        }, 2);
    }
}
