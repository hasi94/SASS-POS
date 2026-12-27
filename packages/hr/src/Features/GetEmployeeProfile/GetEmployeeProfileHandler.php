<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetEmployeeProfile;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Profiles\ProfileDirectory;
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;

/**
 * Read one employee's profile (T-038 plan step 17, AC-52, AC-53, AC-90,
 * D-49).
 *
 * **The server decides what it returns.** The directory shape (13 fields) is
 * the answer to `hr.employees.view`. The sixteen sensitive fields are added
 * only when `include_sensitive` is `true` **and** the actor also holds
 * `hr.employees.view_sensitive`; with the flag and without the second key the
 * answer is the directory shape, not a refusal and not partial data. The
 * flag is a strict boolean (default `false`): `"true"`, `1` and an explicit
 * `null` are `validation`.
 *
 * **Only a read that actually returns sensitive values is audited**
 * (`employee_profile_sensitive_viewed`, no field values), in the same
 * transaction as the read, so a rolled-back read leaves no row and a row
 * never exists for a read that did not happen. A directory read, a refused
 * read and a list write none.
 *
 * `hr.employees.view_sensitive` alone is refused `not_permitted`: it adds to
 * the view key and never replaces it. Reading your own profile needs the
 * same keys (D-14).
 */
final class GetEmployeeProfileHandler
{
    public const PERMISSION = HrPermissions::EMPLOYEES_VIEW;

    public const ACTION = 'employee_profile_sensitive_viewed';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeIdentities $employees,
        private readonly ProfileRows $profiles,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws HrRefused
     */
    public function handle(GetEmployeeProfile $query): array
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $asked = Input::flag($query->includeSensitive, 'include_sensitive');

        $identity = $this->employees->identitiesOf([$employeeId])[$employeeId] ?? null;

        if ($identity === null) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        if (! $asked || ! $this->authorize->holds($query->actorId, HrPermissions::EMPLOYEES_VIEW_SENSITIVE)) {
            $row = $this->profiles->oneUnlocked($employeeId, ProfileFields::DIRECTORY);

            if ($row === null) {
                throw $this->profileNotFound();
            }

            return ProfileDirectory::item($identity, $row);
        }

        return $this->tenant->get()->transaction(function () use ($query, $employeeId, $identity): array {
            $row = $this->profiles->oneUnlocked($employeeId, [...ProfileFields::DIRECTORY, ...ProfileFields::SENSITIVE]);

            if ($row === null) {
                throw $this->profileNotFound();
            }

            // The row names the employee and no value of the profile.
            $this->audit->record(
                HrAuditActions::MODULE,
                $query->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_PROFILE,
                $employeeId,
                null,
                ['employee_id' => $employeeId],
            );

            return ProfileDirectory::item($identity, $row) + ProfileRows::sensitive($row);
        }, 2);
    }

    private function profileNotFound(): HrRefused
    {
        return HrRefused::because(HrRefusal::ProfileNotFound, 'The employee has no profile.', 'employee_id');
    }
}
