<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use InvalidArgumentException;

/**
 * One credential a driver declares it can hold (AC-6, AC-18): a name and
 * whether the driver cannot work without it.
 */
final readonly class CredentialField
{
    public function __construct(
        public string $name,
        public bool $required,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $name) !== 1) {
            throw new InvalidArgumentException('[name] must be 1 to 50 lower-case letters, digits or underscores, starting with a letter.');
        }
    }
}
