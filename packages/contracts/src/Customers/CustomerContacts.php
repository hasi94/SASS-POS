<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Customers;

/**
 * How another module reads a customer's contact data (T-040 AC-115, D-42).
 *
 * Implemented by the customers package, so the notifications package never
 * reads a customers table.
 */
interface CustomerContacts
{
    /**
     * The customer's contact data, or null when no such customer exists.
     *
     * A merged or soft-deleted customer is still answered, with `live`
     * false, because the caller needs to tell "merged away" from "never
     * existed" (AC-51).
     */
    public function contactOf(string $customerId): ?CustomerContact;
}
