<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use InvalidArgumentException;

/**
 * What a driver reports for one send (AC-6).
 *
 * Shape only: an accepted result carries no error code, and a failure
 * carries one, so a driver cannot return a half-described outcome.
 */
final readonly class SendResult
{
    public function __construct(
        public SendOutcome $outcome,
        public ?string $providerRef,
        public ?string $errorCode,
        public ?string $errorMessage,
    ) {
        if ($outcome === SendOutcome::Accepted && $errorCode !== null) {
            throw new InvalidArgumentException('[errorCode] must be null for an accepted result.');
        }

        if ($outcome !== SendOutcome::Accepted && ($errorCode === null || $errorCode === '')) {
            throw new InvalidArgumentException('[errorCode] is required for a failed result.');
        }
    }

    public static function accepted(?string $providerRef): self
    {
        return new self(SendOutcome::Accepted, $providerRef, null, null);
    }

    public static function transient(string $errorCode, ?string $errorMessage): self
    {
        return new self(SendOutcome::TransientFailure, null, $errorCode, $errorMessage);
    }

    public static function permanent(string $errorCode, ?string $errorMessage): self
    {
        return new self(SendOutcome::PermanentFailure, null, $errorCode, $errorMessage);
    }
}
