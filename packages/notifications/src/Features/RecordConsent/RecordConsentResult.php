<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RecordConsent;

/**
 * The id of the consent row a {@see RecordConsentHandler} created or updated.
 */
final readonly class RecordConsentResult
{
    public function __construct(public string $consentId) {}
}
