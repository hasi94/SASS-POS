<?php

declare(strict_types=1);

namespace Flexipos\Hr\Org;

use Flexipos\Contracts\Hr\DeclaresHrReferrers;
use Flexipos\Contracts\Hr\HrReferrer;
use Flexipos\Contracts\Hr\HrReferrers;
use Illuminate\Contracts\Foundation\Application;

/**
 * Who points at a department or a designation, summed over every package
 * that says it stores such an id (T-038 plan Ruling 4, AC-25, AC-37,
 * AC-86).
 *
 * Sweeps `$app->getProviders(DeclaresHrReferrers::class)`, the finance
 * `ReferrerCensus` shape, so HR never names expenses, payroll or workflow.
 * **The default "none" is the empty sweep**: with no package declaring a
 * referrer, nothing is reported. It is not memoised: a provider registered
 * after the first call is seen by the next, and every count belongs inside
 * the caller's transaction under the implementations' own locking reads.
 */
final class ReferrerCensus
{
    public function __construct(private readonly Application $app) {}

    /**
     * Kind to count for a department, zero rows left out.
     *
     * @return array<string, int>
     */
    public function department(string $id): array
    {
        return $this->sum(static fn (HrReferrers $referrers): array => $referrers->departmentReferrers($id));
    }

    /**
     * Kind to count for a designation, zero rows left out.
     *
     * @return array<string, int>
     */
    public function designation(string $id): array
    {
        return $this->sum(static fn (HrReferrers $referrers): array => $referrers->designationReferrers($id));
    }

    /**
     * @param  callable(HrReferrers): list<HrReferrer>  $ask
     * @return array<string, int>
     */
    private function sum(callable $ask): array
    {
        $kinds = [];

        foreach ($this->app->getProviders(DeclaresHrReferrers::class) as $provider) {
            foreach ($provider->hrReferrers() as $class) {
                /** @var HrReferrers $referrers */
                $referrers = $this->app->make($class);

                foreach ($ask($referrers) as $referrer) {
                    $kinds[$referrer->kind] = ($kinds[$referrer->kind] ?? 0) + $referrer->count;
                }
            }
        }

        return array_filter($kinds, static fn (int $count): bool => $count > 0);
    }
}
