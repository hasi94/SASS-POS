<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateEmployeeProfile;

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

/**
 * Update the HR profile of an employee (T-038 plan step 16, AC-48, AC-44,
 * AC-45, AC-60).
 *
 * The body is parsed twice, on purpose. Before any state is read, on its own,
 * so a malformed or forbidden body is refused without a statement. Inside the
 * transaction, against the stored profile, so the date rules run on the
 * **merged** result (a change to `joining_date` alone that breaks an existing
 * later date is refused, M4).
 *
 * Only a field whose value actually changes is re-checked against its
 * reference, so a department or designation deactivated after it was
 * assigned is not refused on an unrelated update; it is refused when the
 * field is set to it. **A request that changes nothing succeeds, writes no
 * audit row and leaves `updated_at` alone.** `employees` is never touched.
 */
final class UpdateEmployeeProfileHandler
{
    public const PERMISSION = HrPermissions::EMPLOYEES_MANAGE;

    public const ACTION = 'employee_profile_updated';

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
    public function handle(UpdateEmployeeProfile $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $employeeId = Input::id($command->employeeId, 'employee_id');
        $today = $this->clock->now()->utc()->format('Y-m-d');

        // Stateless pass: shape, forbidden keys and the orders the request
        // alone already breaks. The merged pass below is the authority.
        ProfileInput::update($command->fields, [], $today);

        $this->tenant->get()->transaction(function () use ($command, $employeeId, $today): void {
            if (! $this->employees->holdLive($employeeId)) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            $row = $this->profiles->forUpdate($employeeId);

            if ($row === null) {
                throw HrRefused::because(HrRefusal::ProfileNotFound, 'The employee has no profile.', 'employee_id');
            }

            $current = ProfileRows::state($row);
            $parsed = ProfileInput::update($command->fields, $current, $today);

            $changes = [];

            foreach ($parsed['patch'] as $field => $value) {
                if ($value !== $current[$field]) {
                    $changes[$field] = $value;
                }
            }

            if ($changes === []) {
                return;
            }

            if (isset($changes['branch_id'])) {
                $this->references->assertBranch((string) $changes['branch_id']);
            }

            if (isset($changes['department_id'])) {
                $this->references->assertDepartment((string) $changes['department_id']);
            }

            if (isset($changes['designation_id'])) {
                $this->references->assertDesignation((string) $changes['designation_id']);
            }

            if (isset($changes['reports_to_employee_id'])) {
                $this->chain->assertAcceptable($employeeId, (string) $changes['reports_to_employee_id']);
            }

            $stored = [];

            foreach ($changes as $field => $value) {
                $stored[$field] = ProfileRows::stored($value);
            }

            $this->profiles->update($employeeId, $stored + [
                'updated_by' => $command->actorId,
                'updated_at' => $this->clock->timestamp(),
            ]);

            $this->audit->recordRedacted(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_PROFILE,
                $employeeId,
                $current,
                $parsed['merged'],
                ProfileFields::SENSITIVE,
            );
        }, 2);
    }
}
