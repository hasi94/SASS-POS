<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;

/**
 * The first statement of an attendance write transaction that names more than
 * one employee: lock every employee row the transaction writes as a key, in
 * ascending id order (T-041 plan Ruling 4, D-59, FP-468).
 *
 * The subject employee's row is the lock that serialises every writer of that
 * employee's attendance; the **other** ids (the requester whose punches are
 * entered, the approver who is recorded) are locked too so that two
 * transactions naming each other's employees take the rows in one order and
 * cannot form a cycle. PHP's `sort(..., SORT_STRING)` over upper-case ULIDs is
 * the engine's `ascii_bin` order.
 *
 * It returns the **subject's** standing as the locked read answered it, so the
 * caller re-judges the subject from the locked answer. The lock is exclusive
 * (`FOR UPDATE`) and on a row that always exists; nothing here relies on a gap
 * lock. On the SQLite stand-in the lock compiles to nothing: its presence is a
 * source rule and its effect is `[ENGINE]`, NOT VERIFIED while the engine hold
 * stands.
 */
final class EmployeeLocks
{
    public function __construct(private readonly EmployeeStandings $standings) {}

    /**
     * @param  list<string|null>  $others  every other employee the transaction writes as a key (a null is skipped)
     */
    public function lock(string $subjectId, array $others = []): EmployeeStanding
    {
        $ids = array_values(array_unique(array_filter([$subjectId, ...$others], static fn (?string $id): bool => $id !== null)));
        sort($ids, SORT_STRING);

        $subject = EmployeeStanding::Unknown;

        foreach ($ids as $id) {
            $standing = $this->standings->lockStandingOf($id);

            if ($id === $subjectId) {
                $subject = $standing;
            }
        }

        return $subject;
    }

    /**
     * Lock a set of employees with no subject among them, exclusively and in
     * ascending id order: a payroll lock or unlock that stamps many employees'
     * days (Ruling 4). Repeats are locked once.
     *
     * @param  list<string>  $employeeIds
     */
    public function lockEach(array $employeeIds): void
    {
        $ids = array_values(array_unique($employeeIds));
        sort($ids, SORT_STRING);

        foreach ($ids as $id) {
            $this->standings->lockStandingOf($id);
        }
    }
}
