<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * What a lock changed (T-041 plan Ruling 9, AC-69).
 *
 * `locked` is the number of day rows newly locked; `unchanged` the number that
 * already carried the same reference (a re-lock under the same reference is a
 * no-op, not an error).
 */
final readonly class AttendanceLockResult
{
    public function __construct(
        public int $locked,
        public int $unchanged,
    ) {
        if ($locked < 0 || $unchanged < 0) {
            throw new InvalidArgumentException('A lock count must not be negative.');
        }
    }
}
