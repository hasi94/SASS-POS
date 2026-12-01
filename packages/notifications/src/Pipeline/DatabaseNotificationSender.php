<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Pipeline;

use Flexipos\Contracts\Notifications\DeliveryReceipt;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Notifications\Features\RequestNotification\RequestNotification;
use Flexipos\Notifications\Features\RequestNotification\RequestNotificationHandler;

/**
 * The published send contract, answered by the database pipeline (T-040
 * AC-49, AC-105).
 *
 * A thin door: the work, and the order of its checks (AC-114), is the
 * `RequestNotification` slice's. It is bound as `NotificationSender` by the
 * notifications provider, takes no actor and checks no permission, because the
 * calling module has already authorised its own action; and it is never
 * reachable over HTTP.
 */
final class DatabaseNotificationSender implements NotificationSender
{
    public function __construct(private readonly RequestNotificationHandler $handler) {}

    /**
     * @throws NotificationRefused
     */
    public function request(NotificationRequest $request): DeliveryReceipt
    {
        return $this->handler->handle(new RequestNotification($request));
    }
}
