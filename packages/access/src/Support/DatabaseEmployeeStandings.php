<?php

declare(strict_types=1);

namespace Flexipos\Access\Support;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use LogicException;

/**
 * {@see EmployeeStandings} over the tenant database (T-041 plan Rulings 2 and
 * 4, D-6, D-59).
 *
 * **Every statement naming `employees` during an attendance operation is
 * issued here or by the other access readers**, so its innermost `Flexipos\`
 * frame is an access class (the T-038 attribution). The acting set is read
 * from the bound {@see EmployeeStatus} policy, the one home of the status list,
 * so a test that binds a different policy moves the answer and no second copy
 * of the list exists.
 *
 * **The lock is exclusive and by primary key, with no `deleted_at` filter**: a
 * soft-deleted row is locked too and answered `unknown`, because the lock's job
 * is to serialise writers of one employee's attendance, and a deleted
 * employee's days may still be written (a leaver's final pay, D-57).
 *
 * Only the status and the soft-delete marker are read: no PIN, user link or
 * permission version ever leaves this class.
 */
final class DatabaseEmployeeStandings implements EmployeeStandings
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeStatus $statuses,
    ) {}

    public function standingOf(string $id): EmployeeStanding
    {
        $row = $this->tenant->get()->table('employees')
            ->where('id', $id)
            ->first(['status', 'deleted_at']);

        return $this->standing($row);
    }

    public function existsIncludingDeleted(string $id): bool
    {
        return $this->tenant->get()->table('employees')->where('id', $id)->exists();
    }

    public function lockStandingOf(string $id): EmployeeStanding
    {
        $connection = $this->tenant->get();

        if ($connection->transactionLevel() < 1) {
            throw new LogicException('lockStandingOf takes a lock and needs the caller\'s transaction.');
        }

        $row = $connection->table('employees')
            ->where('id', $id)
            ->lockForUpdate()
            ->first(['status', 'deleted_at']);

        return $this->standing($row);
    }

    private function standing(?object $row): EmployeeStanding
    {
        if ($row === null || $row->deleted_at !== null) {
            return EmployeeStanding::Unknown;
        }

        return $this->statuses->isActing((string) $row->status)
            ? EmployeeStanding::Acting
            : EmployeeStanding::NotActing;
    }
}
