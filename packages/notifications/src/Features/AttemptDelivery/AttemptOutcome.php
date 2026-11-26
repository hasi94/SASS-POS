<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\AttemptDelivery;

/**
 * What one attempt did to a delivery (T-040 plan Ruling 8). Never an
 * exception for a business outcome: the consumer acknowledges every one of
 * these, and only an infrastructure error throws.
 */
enum AttemptOutcome: string
{
    /** No such delivery (purged): logged, acknowledged. */
    case NotFound = 'not_found';

    /** Not queued any more, or not yet due: nothing changed (AC-58). */
    case NotDue = 'not_due';

    /** An in-app delivery was written and marked delivered (AC-83). */
    case Delivered = 'delivered';

    /** The driver accepted: `sent` (AC-74). */
    case Sent = 'sent';

    /** `failed`, for a reason the delivery now holds (AC-73, AC-76). */
    case Failed = 'failed';

    /** A consent refusal at the attempt: `suppressed` (AC-66). */
    case Suppressed = 'suppressed';

    /** The daily limit was reached: still queued, due at the next UTC midnight (AC-77). */
    case Deferred = 'deferred';

    /** A transient failure with attempts left: still queued, due after the back-off (AC-75). */
    case RetryScheduled = 'retry_scheduled';
}
