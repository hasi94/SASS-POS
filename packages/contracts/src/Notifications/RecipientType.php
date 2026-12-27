<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * Who a message is for (D-6, AC-51). A raw typed address and a supplier are
 * not recipient types: a raw address would bypass the consent check.
 */
enum RecipientType: string
{
    case Employee = 'employee';
    case Customer = 'customer';
}
