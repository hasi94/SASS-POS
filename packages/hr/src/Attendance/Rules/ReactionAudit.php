<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * Which automatic audit action a reaction fires, if any (T-041 AC-65, AC-72,
 * D-48). The pure core names the intent; the reactor maps it to the declared
 * action string, so no action literal lives here.
 */
enum ReactionAudit: string
{
    case None = 'none';

    /** An approved or rejected record was reopened at new minutes. */
    case Reopened = 'reopened';

    /** An approved record was cancelled because its overtime disappeared. */
    case Cancelled = 'cancelled';
}
