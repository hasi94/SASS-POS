<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Recipients;

use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Notifications\NotificationRefusal;

/**
 * The answer to "may this recipient be messaged now": the refusal, or null,
 * and for a customer the contact the answer was read from (T-040 AC-51,
 * AC-73), so the caller does not ask the customers package twice.
 */
final readonly class RecipientCheck
{
    public function __construct(
        public ?NotificationRefusal $refusal,
        public ?CustomerContact $contact,
    ) {}
}
