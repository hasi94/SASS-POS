<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Access;

use LogicException;

/**
 * Whether an employee may act, and the exclusive lock on the row that makes an
 * attendance write safe (T-041 plan Rulings 2 and 4, D-59).
 *
 * A separate interface from {@see EmployeeIdentities}, because adding a method
 * there would break every test double that implements it (the T-038 rule).
 * Implemented by `packages/access`, so every statement naming `employees`
 * during an attendance operation is attributable to an access class, and the
 * acting set is read from the one policy that owns it.
 *
 * **Why an exclusive lock on the employee row.** "No open session exists" is a
 * read over a set that may be empty, and a locking read over an empty range
 * takes only gap locks, which do not exclude a second transaction taking the
 * same gap. The employee row always exists, so locking it serialises every
 * writer of that employee's attendance. The shared lock of
 * {@see EmployeeIdentities::holdLive()} does not: two shared holders both
 * proceed.
 */
interface EmployeeStandings
{
    /** A plain read of the employee's standing. */
    public function standingOf(string $id): EmployeeStanding;

    /**
     * A plain read: whether an `employees` row holds this id, **soft-deleted
     * or not** (T-044 fix round W-3). A leaver's history stays readable, so a
     * read of it asks whether the person ever existed, not whether they act.
     */
    public function existsIncludingDeleted(string $id): bool;

    /**
     * Take an exclusive lock on the employee's row by primary key and report
     * the standing it holds.
     *
     * The read carries **no soft-delete filter**, so a soft-deleted row is
     * locked too and answered {@see EmployeeStanding::Unknown}.
     *
     * @throws LogicException outside a transaction
     */
    public function lockStandingOf(string $id): EmployeeStanding;
}
