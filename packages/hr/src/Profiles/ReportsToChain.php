<?php

declare(strict_types=1);

namespace Flexipos\Hr\Profiles;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;

/**
 * The reports-to rules of a profile write (T-038 AC-45, D-23, D-48).
 *
 * In this order, and the first failure wins:
 *
 * 1. the manager must be a **live** employee (`reference_not_found`). A
 *    suspended manager and a manager with no profile are both accepted;
 * 2. not the employee itself (`self_reference`);
 * 3. walking the chain of existing profiles upward from the manager must not
 *    reach the employee (`cycle`) and must end within {@see self::MAX_STEPS}
 *    profile lookups (`depth_exceeded`). A chain that already loops without
 *    reaching the employee is a `cycle` too: it is refused, never walked on.
 *
 * **Every profile the walk visits is read `FOR UPDATE`**, so two requests
 * that would together close a loop serialise on the chain they both walk
 * (D-48, race 1). On the SQLite stand-in a lock compiles to nothing; the
 * lock's presence is a source construction and its effect is `[ENGINE]`,
 * NOT VERIFIED while the engine hold stands.
 *
 * **A walk that reads zero rows locks no row** (review W-4): when the manager
 * has no profile yet, or the profiles on the chain do not exist, the locking
 * read finds nothing and takes only gap locks, which do not stop a second
 * transaction taking the same gap. Two requests that would together close a
 * loop are then resolved by InnoDB's deadlock detection plus the one
 * transaction retry, not by the lock alone. That is NOT VERIFIED while
 * ENGINE_HOLD stands.
 *
 * The manager's employee row is held through `EmployeeIdentities::holdLive`,
 * so a manager's soft delete and this assignment cannot both succeed.
 */
final class ReportsToChain
{
    /** Profile lookups the walk may make: a chain of fifty is accepted, a fifty-first is refused. */
    public const MAX_STEPS = 50;

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeIdentities $employees,
    ) {}

    /**
     * @throws HrRefused reference_not_found, self_reference, cycle or depth_exceeded
     */
    public function assertAcceptable(string $employeeId, string $managerId): void
    {
        if (! $this->employees->holdLive($managerId)) {
            throw Refusals::referenceNotFound('manager', 'reports_to_employee_id');
        }

        if ($managerId === $employeeId) {
            throw HrRefused::because(HrRefusal::SelfReference, 'An employee cannot report to themselves.', 'reports_to_employee_id');
        }

        $seen = [];
        $cursor = $managerId;
        $steps = 0;

        while ($cursor !== null) {
            if ($cursor === $employeeId || isset($seen[$cursor])) {
                throw HrRefused::because(HrRefusal::Cycle, 'The reporting line would loop back on itself.', 'reports_to_employee_id');
            }

            $seen[$cursor] = true;

            if (++$steps > self::MAX_STEPS) {
                throw HrRefused::because(
                    HrRefusal::DepthExceeded,
                    'The reporting line is longer than '.self::MAX_STEPS.' steps.',
                    'reports_to_employee_id',
                );
            }

            $next = $this->tenant->get()->table('employee_profiles')
                ->where('employee_id', $cursor)
                ->lockForUpdate()
                ->value('reports_to_employee_id');

            $cursor = $next === null ? null : (string) $next;
        }
    }
}
