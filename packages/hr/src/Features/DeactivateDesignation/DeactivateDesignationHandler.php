<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeactivateDesignation;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Deactivate a designation (T-038 plan step 13, AC-36): as a department,
 * always allowed for an active one, existing profiles keep it, and a second
 * deactivation is `already_inactive` with no second audit row.
 */
final class DeactivateDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_MANAGE;

    public const ACTION = 'designation_deactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeactivateDesignation $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->designationId, 'designation_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('designation', 'designation_id');
            }

            if (! (bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyInactive, 'The designation is already inactive.', 'designation_id');
            }

            $this->rows->update($id, ['is_active' => false, 'updated_at' => $this->clock->timestamp()]);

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
