<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * What kind of message this is, which decides how consent applies (D-7,
 * D-16, AC-53). `system` is for employees only; `transactional` and
 * `marketing` are for customers only.
 */
enum Category: string
{
    case Transactional = 'transactional';
    case Marketing = 'marketing';
    case System = 'system';
}
