<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * The one way another module asks for a notification (AC-49, AC-105).
 *
 * The caller has already authorised its own action, so this runs as a system
 * actor with no permission key, and it is never exposed over HTTP. It joins
 * the caller's open transaction (as a savepoint) or opens its own.
 */
interface NotificationSender
{
    /**
     * @throws NotificationRefused when the request is invalid or a business
     *                             rule refuses it before a delivery exists;
     *                             a consent refusal or a missing address is
     *                             not thrown, it comes back as a receipt
     */
    public function request(NotificationRequest $request): DeliveryReceipt;
}
