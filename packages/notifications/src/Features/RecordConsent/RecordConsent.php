<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RecordConsent;

/**
 * Record a customer's consent (T-040 AC-61, AC-103).
 */
final class RecordConsent
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ConsentInput::parse`
     */
    public function __construct(
        public readonly string $customerId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
