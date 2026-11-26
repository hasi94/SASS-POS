<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkNotificationRead;

/**
 * Mark one of the actor's own notifications read (T-040b B2).
 */
final class MarkNotificationRead
{
    /**
     * @param  mixed  $notificationId  the ULID; validated by the handler
     */
    public function __construct(
        public readonly mixed $notificationId,
        public readonly ?string $actorId = null,
    ) {}
}
