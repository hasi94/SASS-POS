<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteDesignation;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Org\ProfileCensus;
use Flexipos\Hr\Org\ReferrerCensus;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Soft-delete a designation (T-038 plan step 13, AC-37, AC-86, D-46).
 *
 * Refused `in_use` while a **live profile** (a profile whose employee is
 * live) holds it or a package's referrer port reports a record; nothing
 * changes. Otherwise `deleted_at` is set, the code stays reserved and the
 * row reads as `not_found` thereafter. Counts are locking reads inside the
 * transaction; nothing is cascaded.
 */
final class DeleteDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_MANAGE;

    public const ACTION = 'designation_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly ProfileCensus $profiles,
        private readonly ReferrerCensus $referrers,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteDesignation $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->designationId, 'designation_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('designation', 'designation_id');
            }

            $kinds = $this->referrers->designation($id);
            $profiles = $this->profiles->withDesignation($id, true);

            if ($profiles > 0) {
                $kinds = ['employee_profiles' => $profiles] + $kinds;
            }

            if ($kinds !== []) {
                throw Refusals::inUse('designation', $kinds);
            }

            $now = $this->clock->timestamp();

            $this->rows->update($id, ['deleted_at' => $now, 'updated_at' => $now]);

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
