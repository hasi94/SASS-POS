<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateDesignation;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\NameKey;
use Flexipos\Hr\Designations\DesignationInput;
use Flexipos\Hr\Designations\DesignationReferences;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Update a designation's name, level or department (T-038 plan step 13,
 * AC-33 to AC-35).
 *
 * Only a field whose value changes is re-validated (so a held inactive
 * department does not block an unrelated rename), and **a request that
 * changes nothing succeeds, writes no audit row and leaves `updated_at`
 * alone**. A change of name or of department re-runs the name rule against
 * the live designations of the resulting department group. `code`,
 * `is_active`, `id` and `deleted_at` are refused whole as
 * `not_updatable_here` by the parse.
 */
final class UpdateDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_MANAGE;

    public const ACTION = 'designation_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly DesignationReferences $references,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(UpdateDesignation $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->designationId, 'designation_id');
        $requested = DesignationInput::forUpdate($command->fields);

        $this->tenant->get()->transaction(function () use ($command, $id, $requested): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('designation', 'designation_id');
            }

            $changes = [];

            foreach ($requested as $field => $value) {
                $held = $field === 'level' ? (int) $row->level : $row->{$field};

                if ($held !== $value) {
                    $changes[$field] = $value;
                }
            }

            if ($changes === []) {
                return;
            }

            if (isset($changes['department_id'])) {
                $this->references->assertDepartment($changes['department_id']);
            }

            if (isset($changes['name']) || array_key_exists('department_id', $changes)) {
                $group = array_key_exists('department_id', $changes)
                    ? $changes['department_id']
                    : ($row->department_id === null ? null : (string) $row->department_id);

                NameKey::assertFree((string) ($changes['name'] ?? $row->name), $this->rows->groupNamesForUpdate($group, $id));
            }

            $this->rows->update($id, $changes + ['updated_at' => $this->clock->timestamp()]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DESIGNATION,
                $id,
                (array) $row,
                $after === null ? null : (array) $after,
            );
        }, 2);
    }
}
