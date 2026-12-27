<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListConsents;

/**
 * List a customer's consents (T-040 AC-69).
 */
final class ListConsents
{
    /**
     * @param  mixed  $limit  null for the default; otherwise a whole number the page size rules accept
     * @param  mixed  $cursor  null for the first page, otherwise a token a previous page returned
     */
    public function __construct(
        public readonly string $customerId,
        public readonly mixed $limit = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
