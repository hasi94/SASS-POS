<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateEmployeeProfile;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Profiles\ProfileInput;
use Flexipos\Hr\Profiles\ProfileReferences;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Profiles\ReportsToChain;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Create the HR profile of an existing employee (T-038 plan step 16,
 * AC-39 to AC-47, AC-60).
 *
 * Order: authorize, parse (every rejection that needs no state), then one
 * transaction. Inside it the employee is **held live** through access's
 * published contract (a shared lock, so the employee's soft delete and this
 * create cannot both succeed), an existing profile is refused
 * `profile_exists`, and the branch, department, designation and manager are
 * checked. The primary key on `employee_id` is the backstop behind the
 * pre-check: a violation maps to the same `profile_exists`.
 *
 * **`employees` is never written, and never read here**: no `perm_version`
 * bump, no `updated_at`, no identity column (AC-39, AC-91). The audit row
 * goes through the redacting writer with the sixteen sensitive fields: the
 * values reach the writer real, and it masks them after naming what changed.
 */
final class CreateEmployeeProfileHandler
{
    public const PERMISSION = HrPermissions::EMPLOYEES_MANAGE;

    public const ACTION = 'employee_profile_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly ProfileRows $profiles,
        private readonly ProfileReferences $references,
        private readonly ReportsToChain $chain,
        private readonly RunnerClock $clock,
        private readonly RedactingAuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(CreateEmployeeProfile $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $employeeId = Input::id($command->employeeId, 'employee_id');
        $draft = ProfileInput::create($command->fields, $this->clock->now()->utc()->format('Y-m-d'));

        $this->tenant->get()->transaction(function () use ($command, $employeeId, $draft): void {
            if (! $this->employees->holdLive($employeeId)) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            if ($this->profiles->forUpdate($employeeId) !== null) {
                throw $this->profileExists();
            }

            $this->references->assertBranch((string) $draft['branch_id']);

            if ($draft['department_id'] !== null) {
                $this->references->assertDepartment((string) $draft['department_id']);
            }

            if ($draft['designation_id'] !== null) {
                $this->references->assertDesignation((string) $draft['designation_id']);
            }

            if ($draft['reports_to_employee_id'] !== null) {
                $this->chain->assertAcceptable($employeeId, (string) $draft['reports_to_employee_id']);
            }

            $now = $this->clock->timestamp();

            $row = ['employee_id' => $employeeId];

            foreach ($draft as $field => $value) {
                $row[$field] = ProfileRows::stored($value);
            }

            try {
                $this->profiles->insert($row + [
                    'created_by' => $command->actorId,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->profileExists();
            }

            $this->audit->recordRedacted(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_PROFILE,
                $employeeId,
                null,
                $draft,
                ProfileFields::SENSITIVE,
            );
        }, 2);
    }

    private function profileExists(): HrRefused
    {
        return HrRefused::because(HrRefusal::ProfileExists, 'The employee already has a profile.', 'employee_id');
    }
}
