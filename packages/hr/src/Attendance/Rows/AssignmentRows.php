<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Rules\AssignmentSpan;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `shift_assignments` table (T-041 plan Ruling 4,
 * the {@see ShiftRows} construction).
 *
 * The method name states the lock mode: `*ForUpdate` and `*SharedLock` are the
 * locking reads of the write path, `*Unlocked` the only plain reads. An
 * employee's assignments are read `FOR UPDATE` as a set before an overlap is
 * judged, under the employee's own row lock, so two assignments for one
 * employee serialise (`[ENGINE]`, NOT VERIFIED on the stand-in).
 */
class AssignmentRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * Every assignment of one employee, `FOR UPDATE`, in date order: the set an
     * overlap is judged against.
     *
     * @return list<object>
     */
    public function ofEmployeeForUpdate(string $employeeId): array
    {
        return array_values(
            $this->query()->where('employee_id', $employeeId)->orderBy('effective_from')->orderBy('id')->lockForUpdate()->get()->all(),
        );
    }

    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /** How many assignments, live or ended, name this shift: the delete census (AC-19). */
    public function countForShiftSharedLock(string $shiftId): int
    {
        return (int) $this->query()->where('shift_id', $shiftId)->sharedLock()->count();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->query()->where('id', $id)->update($changes);
    }

    public function remove(string $id): void
    {
        $this->query()->where('id', $id)->delete();
    }

    // -- Plain reads: the read slices, the recompute and the discovery read -

    /**
     * The row, no lock: the discovery read that finds an assignment's employee
     * so the employee's row can be locked first (the employee never changes).
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * Assignments naming this shift that are still in force on a date: open-ended
     * or ending on or after it (the live count a shift's detail read shows).
     */
    public function liveCountForShiftUnlocked(string $shiftId, string $onDate): int
    {
        return (int) $this->query()
            ->where('shift_id', $shiftId)
            ->where(static function (Builder $live) use ($onDate): void {
                $live->whereNull('effective_to')->orWhere('effective_to', '>=', $onDate);
            })
            ->count();
    }

    /**
     * The employees with an assignment whose range meets an inclusive date range, in id order: part of the set a rebuild with no employee named walks (AC-61).
     *
     * @return list<string>
     */
    public function employeesInRangeUnlocked(string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => (string) $row->employee_id,
            $this->query()
                ->select('employee_id')
                ->distinct()
                ->where('effective_from', '<=', $to)
                ->where(static function (Builder $window) use ($from): void {
                    $window->whereNull('effective_to')->orWhere('effective_to', '>=', $from);
                })
                ->orderBy('employee_id')
                ->get()
                ->all(),
        ));
    }

    /**
     * An employee's assignments in date order: what the shift in force is
     * resolved from.
     *
     * @return list<object>
     */
    public function ofEmployeeUnlocked(string $employeeId): array
    {
        return array_values(
            $this->query()->where('employee_id', $employeeId)->orderBy('effective_from')->orderBy('id')->get()->all(),
        );
    }

    /**
     * One keyset page of an employee's assignments, `ORDER BY effective_from,
     * id`, after the cursor (AC-26). A date window keeps the assignments whose
     * range intersects it.
     *
     * @param  array<string, mixed>  $filters  `from` and `to`, each a validated `Y-m-d`
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, array $filters, int $limit, ?string $afterFrom, ?string $afterId): array
    {
        $query = $this->query()->where('employee_id', $employeeId);

        if (isset($filters['from'])) {
            $from = $filters['from'];
            $query->where(static function (Builder $window) use ($from): void {
                $window->whereNull('effective_to')->orWhere('effective_to', '>=', $from);
            });
        }

        if (isset($filters['to'])) {
            $query->where('effective_from', '<=', $filters['to']);
        }

        if ($afterFrom !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterFrom, $afterId): void {
                $keyset->where('effective_from', '>', $afterFrom)
                    ->orWhere(static function (Builder $tie) use ($afterFrom, $afterId): void {
                        $tie->where('effective_from', $afterFrom)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('effective_from')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * @return array{id: string, employee_id: string, shift_id: string, effective_from: string, effective_to: ?string, weekdays: list<int>, branch_id: ?string}
     */
    public function present(object $row): array
    {
        /** @var object{id: string, employee_id: string, shift_id: string, effective_from: string, effective_to: ?string, branch_id: ?string} $row */
        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'shift_id' => (string) $row->shift_id,
            'effective_from' => substr((string) $row->effective_from, 0, 10),
            'effective_to' => $row->effective_to === null ? null : substr((string) $row->effective_to, 0, 10),
            'weekdays' => $this->weekdaysOf($row),
            'branch_id' => $row->branch_id === null ? null : (string) $row->branch_id,
        ];
    }

    public function spanOf(object $row): AssignmentSpan
    {
        $shape = $this->present($row);

        return new AssignmentSpan($shape['effective_from'], $shape['effective_to'], $shape['weekdays']);
    }

    /**
     * @return list<int>
     */
    public function weekdaysOf(object $row): array
    {
        $decoded = json_decode((string) ($row->weekdays ?? '[]'), true);

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('shift_assignments');
    }
}
