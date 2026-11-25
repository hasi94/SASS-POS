<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDesignation;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\NameKey;
use Flexipos\Hr\Designations\DesignationInput;
use Flexipos\Hr\Designations\DesignationReferences;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Create a designation (T-038 plan step 13, AC-31 to AC-34).
 *
 * Authorize, parse, then one transaction: the department (live and active)
 * under a shared lock, the code (own namespace, any liveness), then the name
 * against the live designations of the same department group, `FOR UPDATE`.
 * The unique index on `code` is the backstop behind the pre-check. The name
 * race has no key (D-22) and is `[ENGINE]`, NOT VERIFIED.
 */
final class CreateDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_MANAGE;

    public const ACTION = 'designation_created';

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
    public function handle(CreateDesignation $command): CreateDesignationResult
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $draft = DesignationInput::forCreate($command->fields);

        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($command, $draft, $id): void {
            if ($draft['department_id'] !== null) {
                $this->references->assertDepartment($draft['department_id']);
            }

            if ($this->rows->byCodeSharedLock($draft['code']) !== null) {
                throw $this->codeInUse();
            }

            NameKey::assertFree($draft['name'], $this->rows->groupNamesForUpdate($draft['department_id']));

            $now = $this->clock->timestamp();

            try {
                $this->rows->insert([
                    'id' => $id,
                    'code' => $draft['code'],
                    'name' => $draft['name'],
                    'department_id' => $draft['department_id'],
                    'level' => $draft['level'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->codeInUse();
            }

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DESIGNATION,
                $id,
                null,
                $after === null ? null : (array) $after,
            );
        }, 2);

        return new CreateDesignationResult($id);
    }

    private function codeInUse(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::CodeInUse,
            'The code is already used by a designation, live or deleted.',
            'code',
        );
    }
}
