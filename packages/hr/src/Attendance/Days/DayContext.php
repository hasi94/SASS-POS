<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Contracts\Organization\BranchTimezones;
use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use LogicException;

/**
 * What one operation has already read about branches, so it reads each thing
 * once (T-041 plan Ruling 6: the settings and the zone of a branch are read
 * once per operation, before the first write that needs them).
 *
 * **Scoped to one operation, never kept**: the operation builds one, hands it
 * to every recalculation it runs, and drops it. Nothing is cached across calls
 * or across tenants (T-014 Ruling 15: two tenants share a worker), so there is
 * no static and no property of a long-lived service here.
 *
 * A branch's zone that is unknown to the directory (no row names the branch)
 * or invalid is a {@see LogicException}: attendance fails closed rather than
 * guess a zone, because a guess would move business dates. A soft-deleted
 * branch still answers its stored zone: history does not change meaning.
 */
final class DayContext
{
    /** @var array<string, AttendancePolicy> by branch id, `''` for no branch */
    private array $policies = [];

    /** @var array<string, string> by branch id */
    private array $zones = [];

    public function __construct(
        private readonly AttendancePolicyReader $policyReader,
        private readonly BranchTimezones $timezones,
    ) {}

    /**
     * The settings effective at a branch (no terminal), or at the company level for none.
     */
    public function policyAt(?string $branchId): AttendancePolicy
    {
        return $this->policies[$branchId ?? ''] ??= $this->policyReader->at($branchId);
    }

    /**
     * The IANA zone of a branch.
     *
     * @throws LogicException the branch has no readable zone
     */
    public function timezoneOf(string $branchId): string
    {
        if (isset($this->zones[$branchId])) {
            return $this->zones[$branchId];
        }

        $found = $this->timezones->timezonesOf([$branchId])[strtoupper($branchId)] ?? null;

        if (! is_string($found) || $found === '') {
            throw new LogicException('A branch has no readable timezone, so no business date can be computed.');
        }

        return $this->zones[$branchId] = $found;
    }
}
