<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkAllNotificationsRead;

/**
 * Mark every unread notification of the actor read (T-040b B2).
 */
final class MarkAllNotificationsRead
{
    public function __construct(public readonly ?string $actorId = null) {}
}
