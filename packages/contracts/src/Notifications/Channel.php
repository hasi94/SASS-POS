<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * The channel a message travels on (T-040 plan Ruling 2, spec AC-5, AC-29).
 *
 * `webhook` stays in the enum so the webhook task adds no enum migration, and
 * is refused on write until then (D-3): it is **outbound but not sendable**.
 * `in_app` is the opposite: sendable, but a database write with no driver and
 * no configuration row, so it is **not outbound** (D-10, D-48).
 */
enum Channel: string
{
    case Email = 'email';
    case Sms = 'sms';
    case InApp = 'in_app';
    case Whatsapp = 'whatsapp';
    case Push = 'push';
    case Webhook = 'webhook';

    /**
     * False for `webhook`: nothing in this release can send it (D-3).
     */
    public function isSendable(): bool
    {
        return $this !== self::Webhook;
    }

    /**
     * False for `in_app`: it leaves the system through no provider.
     */
    public function isOutbound(): bool
    {
        return $this !== self::InApp;
    }
}
