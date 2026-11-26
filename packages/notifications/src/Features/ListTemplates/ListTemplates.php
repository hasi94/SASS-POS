<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListTemplates;

/**
 * List templates (T-040 AC-37).
 */
final class ListTemplates
{
    /**
     * @param  array<array-key, mixed>  $filters  `key` (a prefix), `channel`, `locale` and `is_active`
     * @param  mixed  $limit  null for the default; otherwise a whole number the page size rules accept
     * @param  mixed  $cursor  null for the first page, otherwise a token a previous page returned
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $limit = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
