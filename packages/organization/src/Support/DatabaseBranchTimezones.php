<?php

declare(strict_types=1);

namespace Flexipos\Organization\Support;

use Flexipos\Contracts\Organization\BranchTimezones;

/**
 * {@see BranchTimezones} over the tenant database (T-041 plan Ruling 2, D-8,
 * D-60).
 *
 * A tenant read and nothing else: no tenant predicate (the database is the
 * boundary), ids compared exactly, a soft-deleted row counted as absent and an
 * inactive branch answered. The zone is returned **as stored**: validating and
 * refusing an unparseable one is the caller's job, because a silent
 * replacement here would move business dates.
 */
final class DatabaseBranchTimezones implements BranchTimezones
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  list<string>  $branchIds
     * @return array<string, string>
     */
    public function timezonesOf(array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $zones = [];

        foreach ($this->tenant->get()->table('branches')
            ->whereIn('id', array_values(array_unique($branchIds)))
            ->whereNull('deleted_at')
            ->get(['id', 'timezone']) as $row) {
            $zones[(string) $row->id] = (string) $row->timezone;
        }

        return $zones;
    }
}
