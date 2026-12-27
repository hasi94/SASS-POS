<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RequestNotification;

use Flexipos\Contracts\Notifications\NotificationRequest;

/**
 * Ask for one message to one recipient on one channel (T-040 AC-49). The
 * caller is a system actor: there is no actor id and no permission key
 * (AC-105).
 */
final class RequestNotification
{
    public function __construct(public readonly NotificationRequest $request) {}
}
