<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\RequestLeave;

/**
 * What a request answered (T-044 AC-28, AC-41): the request's id, the days it
 * counted as the four-decimal string the store holds, and its status.
 *
 * **The status is the status the request was created with, `pending`, on a
 * replay too**, whatever it is now (D-47): the current status is read through
 * the request reads. `replayed` is true when nothing was written because the
 * caller's id was already stored with the same payload.
 */
final readonly class RequestLeaveResult
{
    public function __construct(
        public string $id,
        public string $days,
        public string $status,
        public bool $replayed,
    ) {}
}
