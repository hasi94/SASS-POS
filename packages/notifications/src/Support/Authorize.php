<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * The first statement of every admin handler (T-040 AC-104, plan Ruling 5;
 * the `Flexipos\Finance\Support\Authorize` copy, FP-433).
 *
 * There is no route layer yet, so authorization is the handler's own, and it
 * runs **before any transaction opens and before any read of the target**: a
 * caller without the key learns nothing about whether a config, template or
 * consent exists. A null actor is refused outright.
 *
 * The refusal names the key and nothing finer. The resolver knows whether
 * the employee is unavailable, was explicitly denied or simply never held
 * the key; none of that reaches the caller (the T-010 D-26 precedent). The
 * system paths (the sender, the attempt, the dispatcher) never come through
 * here: the calling module has already authorised its own action (AC-105).
 */
final class Authorize
{
    public function __construct(private readonly PermissionResolver $resolver) {}

    /**
     * @throws NotificationRefused not_permitted
     */
    public function require(?string $actorId, string $key): void
    {
        if ($this->holds($actorId, $key)) {
            return;
        }

        throw NotificationRefused::because(
            NotificationRefusal::NotPermitted,
            "The permission [{$key}] is required.",
            null,
            ['permission' => $key],
        );
    }

    /**
     * Whether the actor holds the key, without refusing: the second,
     * content-shaping decision of a read (AC-92) asks this instead.
     */
    public function holds(?string $actorId, string $key): bool
    {
        return $actorId !== null && $this->resolver->decide($actorId, $key, null)->allowed;
    }
}
