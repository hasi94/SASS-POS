<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * Whether a range of days can be locked, and if not why not (T-041 plan
 * Ruling 9, AC-69, D-51).
 *
 * The five counts are what blocks a lock. `ready` is true only when every
 * count is zero **and** the range ends on or before the UTC date minus two
 * days, so readiness and lock never disagree (a payroll caller is never told
 * "ready" and then refused).
 */
final readonly class AttendanceReadiness
{
    public function __construct(
        public int $needsReview,
        public int $notFinal,
        public int $pendingCorrections,
        public int $pendingOvertime,
        public int $missingDays,
        public bool $ready,
    ) {
        foreach ([$needsReview, $notFinal, $pendingCorrections, $pendingOvertime, $missingDays] as $count) {
            if ($count < 0) {
                throw new InvalidArgumentException('A readiness count must not be negative.');
            }
        }

        $anyBlocking = ($needsReview + $notFinal + $pendingCorrections + $pendingOvertime + $missingDays) > 0;

        if ($ready && $anyBlocking) {
            throw new InvalidArgumentException('[ready] is true but a count is above zero.');
        }
    }

    /** Nothing to wait for: every count zero, ready. */
    public static function allClear(): self
    {
        return new self(0, 0, 0, 0, 0, true);
    }
}
