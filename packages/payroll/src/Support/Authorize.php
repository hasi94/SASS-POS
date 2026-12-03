<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Illuminate\Support\Str;

/**
 * The first statement of every payroll handler (T-048 AC-64, AC-70, plan
 * Ruling 3).
 *
 * There is no route layer, so authorization is the handler's own, and it runs
 * before any transaction opens and before any read of the target: a caller
 * without the key learns nothing about whether a row exists.
 *
 * **A null actor, or one that is not a 26-character ULID, is refused with no
 * database statement issued** (AC-64.a): the resolver is never reached. The
 * resolver refuses a soft-deleted or unknown employee.
 *
 * **The refusal carries no field and no context** (AC-70, D-47): HR's and
 * Finance's `not_permitted` name the missing key, which would tell a caller of
 * salary data which tier exists. Payroll's does not.
 */
final class Authorize
{
    public function __construct(private readonly PermissionResolver $resolver) {}

    /**
     * @return string the actor id, upper-cased
     *
     * @throws PayrollRefused not_permitted
     */
    public function require(?string $actorId, string $key): string
    {
        if ($actorId !== null && strlen($actorId) === 26 && Str::isUlid($actorId)) {
            $actor = strtoupper($actorId);

            if ($this->resolver->decide($actor, $key, null)->allowed) {
                return $actor;
            }
        }

        throw PayrollRefused::because(PayrollRefusal::NotPermitted, 'You are not permitted to do this.');
    }
}
