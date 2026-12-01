<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListMyNotifications;

/**
 * List the actor's own inbox, newest first (T-040b B1).
 *
 * There is no recipient field: the inbox is always the actor's.
 */
final class ListMyNotifications
{
    /**
     * @param  mixed  $unread  null for both, a PHP bool to filter; anything else is refused by the handler
     * @param  mixed  $limit  null for the default; otherwise a whole number the page size rules accept
     * @param  mixed  $cursor  null for the first page, otherwise a token a previous page returned
     */
    public function __construct(
        public readonly mixed $unread = null,
        public readonly mixed $limit = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
