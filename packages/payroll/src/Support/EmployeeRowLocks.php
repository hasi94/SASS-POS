<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Flexipos\Contracts\Access\EmployeeStandings;

/**
 * The first statements of a salary write transaction: lock every employee row
 * the transaction names as a key, in ascending id order (T-050 plan Ruling 2,
 * AC-79; the FP-433 per-package shape of HR's own helper, which deptrac forbids
 * importing).
 *
 * The subject is the employee whose salary changes; the actor is the one who
 * changes it, and is recorded as the creator. Locking the actor too means two
 * transactions that name each other's employees take the rows in one order and
 * cannot form a cycle. PHP's `sort(..., SORT_STRING)` over upper-case ULIDs is
 * the engine's binary order; callers pass upper-case ids.
 *
 * **A lock judges nothing** (T-048 Ruling 9): the answers are not returned and
 * not used. The subject is judged by a plain read after the last lock. Every
 * effect of the lock itself is NOT VERIFIED while the engine hold stands; on the
 * SQLite stand-in only the statement order is proved. The helper opens no
 * transaction: the contract throws outside the caller's.
 */
final class EmployeeRowLocks
{
    public function __construct(private readonly EmployeeStandings $standings) {}

    /**
     * @param  list<string|null>  $others  every other employee the transaction writes as a key (a null is skipped)
     */
    public function lock(string $subjectId, array $others = []): void
    {
        $ids = array_values(array_unique(array_filter([$subjectId, ...$others], static fn (?string $id): bool => $id !== null)));
        sort($ids, SORT_STRING);

        foreach ($ids as $id) {
            $this->standings->lockStandingOf($id);
        }
    }
}
