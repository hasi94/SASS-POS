<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * The priority of an in-app notification (AC-84). Accepted for `in_app` only.
 */
enum Priority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
}
