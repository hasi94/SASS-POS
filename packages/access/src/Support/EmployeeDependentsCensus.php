<?php

declare(strict_types=1);

namespace Flexipos\Access\Support;

use Flexipos\Contracts\Access\DeclaresEmployeeDependents;
use Flexipos\Contracts\Access\EmployeeDependents;
use Illuminate\Contracts\Foundation\Application;

/**
 * Who still depends on an employee, summed over every package that says it
 * can tell (T-038 plan Ruling 5, D-35, AC-85).
 *
 * Sweeps `$app->getProviders(DeclaresEmployeeDependents::class)`, the same
 * shape as the audit-action and permission declarations, so access never
 * names HR or any later package. **The default "none" is the empty sweep**:
 * with no package declaring one, no employee has a dependent and the delete
 * proceeds exactly as it did before this existed.
 *
 * It is not memoised: a provider registered after the first call is seen by
 * the next. The caller is inside the transaction that holds the employee row
 * `FOR UPDATE`, and every implementation counts under locking reads.
 *
 * Kinds only come back, deduplicated and in declaration order. An id never
 * does: the answer travels on an in-process refusal and must not widen what
 * a caller learns (D-43).
 */
final class EmployeeDependentsCensus
{
    public function __construct(private readonly Application $app) {}

    /**
     * @return list<string>
     */
    public function kindsOf(string $employeeId): array
    {
        $kinds = [];

        foreach ($this->app->getProviders(DeclaresEmployeeDependents::class) as $provider) {
            foreach ($provider->employeeDependents() as $class) {
                /** @var EmployeeDependents $dependents */
                $dependents = $this->app->make($class);

                foreach ($dependents->dependentKindsOf($employeeId) as $kind) {
                    if (! in_array($kind, $kinds, true)) {
                        $kinds[] = $kind;
                    }
                }
            }
        }

        return $kinds;
    }
}
