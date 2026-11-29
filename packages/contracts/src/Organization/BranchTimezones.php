<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Organization;

/**
 * The IANA timezone of each of a set of branches, for a package that may not
 * query `branches` (T-041 plan Ruling 2, D-8, D-60).
 *
 * `branches.timezone` already exists and organization validates it as an IANA
 * name on write; this contract publishes it. Attendance needs it for the
 * business date of a punch and for the wall-clock times of a shift.
 *
 * Implemented by `packages/organization`; the answer is read from the tenant
 * database the process is currently entered into, and from nowhere else.
 */
interface BranchTimezones
{
    /**
     * The timezone of each branch among `$branchIds`, keyed by the upper-case
     * id. A branch that does not exist is omitted; an inactive branch and a
     * soft-deleted one are answered (its zone is still its zone, and the
     * business dates of the punches stored there must not change meaning).
     *
     * The caller folds ids to upper case first, as with {@see BranchDirectory}.
     * The value is returned as stored, so a caller that finds it unparseable
     * must fail closed rather than fall back to UTC or the server zone.
     *
     * @param  list<string>  $branchIds
     * @return array<string, string>
     */
    public function timezonesOf(array $branchIds): array;
}
