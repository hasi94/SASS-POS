<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Consent;

/**
 * `notification_consents.status` (T-040 AC-61).
 */
enum ConsentStatus: string
{
    case OptedIn = 'opted_in';
    case OptedOut = 'opted_out';
}
