<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * Where a delivery stands (AC-70, D-19). `suppressed` is the addition to the
 * documented enum: a consent refusal is neither a send nor a provider
 * failure. Which moves are allowed is `DeliveryStateMachine`'s business, not
 * this enum's.
 */
enum DeliveryStatus: string
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Bounced = 'bounced';
    case Suppressed = 'suppressed';
}
