<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListExpiringDocuments;

/**
 * Documents expiring within N days (T-038 AC-77).
 *
 * `withinDays` and `includeExpired` are `mixed` so a non-integer or
 * non-boolean can be refused: a numeric string, a float and an explicit
 * `null` are `validation`, never coerced.
 */
final class ListExpiringDocuments
{
    public const DEFAULT_DAYS = 30;

    public function __construct(
        public readonly mixed $withinDays = self::DEFAULT_DAYS,
        public readonly mixed $includeExpired = false,
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
