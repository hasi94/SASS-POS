<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDepartment;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentInput;
use Flexipos\Hr\Departments\DepartmentReferences;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Departments\DepartmentRules;
use Flexipos\Hr\Departments\NameKey;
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
 * Create a department (T-038 plan Ruling 7, step 10).
 *
 * Order: authorize, parse (every rejection that needs no lock), then one
 * transaction. Inside it the parent and its ancestors are read under shared
 * locks and AC-19's rules run on the locked values; then the head, the
 * branch, the code and the name (the live siblings under the parent are
 * `FOR UPDATE`, so a concurrent create under it waits). The unique index on
 * `code` is the backstop behind the code pre-check: a violation is mapped to
 * the same `code_in_use` the pre-check would have given. The name rule has
 * no database key (D-22): its race is `[ENGINE]`, NOT VERIFIED.
 */
final class CreateDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_created';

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
    public function handle(CreateDepartment $command): CreateDepartmentResult
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $draft = DepartmentInput::forCreate($command->fields);

        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($command, $draft, $id): void {
            DepartmentRules::checkParent(
                null,
                $draft['parent_id'],
                $draft['parent_id'] === null ? [] : $this->references->chainOf($draft['parent_id']),
            );

            if ($draft['manager_employee_id'] !== null) {
                $this->references->assertHead($draft['manager_employee_id']);
            }

            if ($draft['branch_id'] !== null) {
                $this->references->assertBranch($draft['branch_id']);
            }

            if ($this->rows->byCodeSharedLock($draft['code']) !== null) {
                throw $this->codeInUse();
            }

            NameKey::assertFree($draft['name'], $this->rows->siblingNamesForUpdate($draft['parent_id']));

            $now = $this->clock->timestamp();

            try {
                $this->rows->insert([
                    'id' => $id,
                    'code' => $draft['code'],
                    'name' => $draft['name'],
                    'parent_id' => $draft['parent_id'],
                    'manager_employee_id' => $draft['manager_employee_id'],
                    'branch_id' => $draft['branch_id'],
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
                HrAuditActions::SUBJECT_DEPARTMENT,
                $id,
                null,
                $after === null ? null : (array) $after,
            );
        }, 2);

        return new CreateDepartmentResult($id);
    }

    private function codeInUse(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::CodeInUse,
            'The code is already used by a department, live or deleted.',
            'code',
        );
    }
}
