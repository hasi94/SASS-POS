<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * What a channel driver reports for one send (AC-6). Anything else a driver
 * returns, or throws, is treated as a transient failure `driver_error`
 * (AC-10).
 */
enum SendOutcome: string
{
    case Accepted = 'accepted';
    case TransientFailure = 'transient_failure';
    case PermanentFailure = 'permanent_failure';
}
