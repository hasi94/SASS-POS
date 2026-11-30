<?php

declare(strict_types=1);

namespace Flexipos\Hr\Support;

use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;

/**
 * The first statement of every HR handler (T-038 AC-14, plan Ruling 10).
 *
 * There is no route layer, so authorization is the handler's own, and it
 * runs **before any transaction opens and before any read of the target**:
 * a caller without the key learns nothing about whether a row exists. A null
 * actor is refused outright, and the resolver refuses a soft-deleted one.
 *
 * The refusal names the key and nothing finer: the resolver knows whether
 * the employee was unavailable, explicitly denied or never held the key,
 * and none of that reaches the caller. No `access_log` row is written here
 * (AC-91).
 *
 * {@see self::holds()} is the non-throwing variant the second-tier checks
 * use (`view_sensitive`, `view_confidential`): a tier is not an operation
 * key and its absence is not a refusal.
 */
final class Authorize
{
    public function __construct(private readonly PermissionResolver $resolver) {}

    /**
     * @throws HrRefused not_permitted
     */
    public function require(?string $actorId, string $key): void
    {
        if ($this->holds($actorId, $key)) {
            return;
        }

        throw HrRefused::because(
            HrRefusal::NotPermitted,
            "The permission [{$key}] is required.",
            null,
            ['permission' => $key],
        );
    }

    public function holds(?string $actorId, string $key): bool
    {
        return $actorId !== null && $this->resolver->decide($actorId, $key, null)->allowed;
    }

    /**
     * {@see self::require()} for a branch-scoped key, asked at a branch
     * (T-041 plan Ruling 3, D-5, D-44).
     *
     * The branch is named by the caller from the command, **without reading any
     * HR table**, so permission stays the first statement. A branch-scoped key
     * asked with no branch is refused by the resolver, which reads here as
     * `not_permitted`; a company-wide grant satisfies any branch.
     *
     * @throws HrRefused not_permitted
     */
    public function requireAt(?string $actorId, string $key, ?string $branchId): void
    {
        if ($this->holdsAt($actorId, $key, $branchId)) {
            return;
        }

        throw HrRefused::because(
            HrRefusal::NotPermitted,
            "The permission [{$key}] is required.",
            null,
            ['permission' => $key],
        );
    }

    public function holdsAt(?string $actorId, string $key, ?string $branchId): bool
    {
        return $actorId !== null && $this->resolver->decide($actorId, $key, $branchId)->allowed;
    }

    /**
     * {@see self::requireAt()} for an operation that either of several keys
     * opens, asked at one branch (T-044 plan Ruling 3, AC-11, D-43).
     *
     * The first stage of a cancellation, before any row is read: the actor must
     * hold at least one of the keys at the stated branch. The refusal names the
     * **first** key and nothing finer, so the caller learns nothing about which
     * of the others it lacks.
     *
     * @param  list<string>  $keys  at least one
     *
     * @throws HrRefused not_permitted
     */
    public function requireAnyAt(?string $actorId, array $keys, ?string $branchId): void
    {
        foreach ($keys as $key) {
            if ($this->holdsAt($actorId, $key, $branchId)) {
                return;
            }
        }

        $first = $keys[0] ?? '';

        throw HrRefused::because(
            HrRefusal::NotPermitted,
            "The permission [{$first}] is required.",
            null,
            ['permission' => $first],
        );
    }
}
