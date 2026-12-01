<?php

declare(strict_types=1);

namespace Flexipos\Hr\Profiles;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `employee_profiles` table (T-038 plan Ruling
 * 7, the `DepartmentRows` construction).
 *
 * **A write handler never builds a query on this table and never calls a
 * terminal read on one**: it calls a method here whose name states its lock
 * mode. `*ForUpdate` and `*SharedLock` are the locking reads of the write
 * path; `*Unlocked` are the plain reads of the read slices.
 *
 * **Reads name their columns.** A directory read selects
 * {@see ProfileFields::DIRECTORY} and the sensitive tier adds
 * {@see ProfileFields::SENSITIVE}; nothing here selects `*`, and no read
 * selects {@see ProfileFields::INTERNAL} (D-45).
 *
 * The profile table is keyed by `employee_id` and holds no identity: the
 * code, the names and the status of a person come from access's published
 * contract, never from a join (D-17, AC-101).
 */
class ProfileRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The profile of an employee, `FOR UPDATE`; null when there is none. */
    public function forUpdate(string $employeeId): ?object
    {
        return $this->query()->where('employee_id', $employeeId)->lockForUpdate()->first();
    }

    /**
     * The employee ids of every profile whose manager is this employee, under
     * a shared lock, in id order (the employee-delete census, D-35).
     *
     * @return list<string>
     */
    public function reporterIdsSharedLock(string $managerId): array
    {
        return array_values(array_map(
            'strval',
            $this->query()->where('reports_to_employee_id', $managerId)->orderBy('employee_id')->sharedLock()->pluck('employee_id')->all(),
        ));
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException the primary key: a profile already exists
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(string $employeeId, array $changes): void
    {
        $this->query()->where('employee_id', $employeeId)->update($changes);
    }

    // -- Plain reads: the read slices only --------------------------------

    /**
     * One profile with the named columns.
     *
     * @param  list<string>  $columns
     */
    public function oneUnlocked(string $employeeId, array $columns): ?object
    {
        return $this->query()->select($columns)->where('employee_id', $employeeId)->first();
    }

    /**
     * Profiles of these employees with the named columns, keyed by employee
     * id. `$columns` must name `employee_id`.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $columns
     * @return array<string, object>
     */
    public function manyUnlocked(array $ids, array $columns): array
    {
        $found = [];

        foreach (array_chunk($ids, 500) as $part) {
            foreach ($this->query()->select($columns)->whereIn('employee_id', $part)->get() as $row) {
                $found[(string) $row->employee_id] = $row;
            }
        }

        return $found;
    }

    /**
     * The employee ids of the profiles that pass the HR filters, one column,
     * in id order. Status and name belong to access and are applied by
     * `EmployeeIdentities::pageAmong`.
     *
     * @param  array<string, ?string>  $filters  `branch_id`, `department_id`, `designation_id`, `reports_to_employee_id`, `employment_type`; null or absent means no filter
     * @return list<string>
     */
    public function candidateIdsUnlocked(array $filters): array
    {
        $query = $this->query();

        foreach (['branch_id', 'department_id', 'designation_id', 'reports_to_employee_id', 'employment_type'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        return array_values(array_map('strval', $query->orderBy('employee_id')->pluck('employee_id')->all()));
    }

    /**
     * The employee ids of every profile naming this manager, in id order.
     *
     * @return list<string>
     */
    public function reporterIdsUnlocked(string $managerId): array
    {
        return $this->candidateIdsUnlocked(['reports_to_employee_id' => $managerId]);
    }

    /** The manager a profile names, or null (none, or no profile). */
    public function managerUnlocked(string $employeeId): ?string
    {
        $manager = $this->query()->where('employee_id', $employeeId)->value('reports_to_employee_id');

        return $manager === null ? null : (string) $manager;
    }

    /** The department a profile names, or null (none, or no profile). */
    public function departmentUnlocked(string $employeeId): ?string
    {
        $department = $this->query()->where('employee_id', $employeeId)->value('department_id');

        return $department === null ? null : (string) $department;
    }

    /** The designation a profile names, or null (none, or no profile). */
    public function designationUnlocked(string $employeeId): ?string
    {
        $designation = $this->query()->where('employee_id', $employeeId)->value('designation_id');

        return $designation === null ? null : (string) $designation;
    }

    // -- Row to value ------------------------------------------------------

    /**
     * The writable fields of a stored profile in the form {@see ProfileInput}
     * normalises to: dates as `Y-m-d`, the two objects decoded. This is both
     * the `current` an update merges onto and the state an audit row shows
     * (before masking), so a no-change request compares equal to it.
     *
     * @return array<string, mixed>
     */
    public static function state(object $row): array
    {
        $state = [];

        foreach (ProfileInput::WRITABLE as $field) {
            $state[$field] = self::value($field, $row->{$field} ?? null);
        }

        return $state;
    }

    /**
     * The directory fields of a profile row (no identity: access's).
     *
     * @return array<string, mixed>
     */
    public static function directory(object $row): array
    {
        $directory = [];

        foreach (ProfileFields::DIRECTORY as $field) {
            $directory[$field] = self::value($field, $row->{$field} ?? null);
        }

        return $directory;
    }

    /**
     * The sixteen sensitive fields of a profile row.
     *
     * @return array<string, mixed>
     */
    public static function sensitive(object $row): array
    {
        $sensitive = [];

        foreach (ProfileFields::SENSITIVE as $field) {
            $sensitive[$field] = self::value($field, $row->{$field} ?? null);
        }

        return $sensitive;
    }

    /**
     * A normalised value as the table stores it: the two objects as JSON.
     */
    public static function stored(mixed $value): mixed
    {
        return is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $value;
    }

    private static function value(string $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($field === 'emergency_contact' || $field === 'address') {
            $decoded = is_string($value) ? json_decode($value, true) : $value;

            return is_array($decoded) ? $decoded : null;
        }

        if (str_ends_with($field, '_date') || $field === 'dob') {
            return substr((string) $value, 0, 10);
        }

        return (string) $value;
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('employee_profiles');
    }
}
