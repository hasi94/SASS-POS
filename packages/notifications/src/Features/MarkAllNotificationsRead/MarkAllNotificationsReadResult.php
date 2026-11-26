<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkAllNotificationsRead;

/**
 * How many of the actor's notifications this call changed.
 */
final readonly class MarkAllNotificationsReadResult
{
    public function __construct(public int $marked) {}
}
