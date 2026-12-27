<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RecordClockEvent;

/**
 * What a clock event answers (T-041 AC-28, AC-37): the punch's id, its type, the
 * state the employee is in after it, its business date, its instant as
 * `YYYY-MM-DDTHH:MM:SS.mmmZ`, where the instant came from, and whether this
 * answer is a replay of an earlier send.
 *
 * A replay's answer is rebuilt from the stored row alone, so it is the same
 * whenever it is asked (AC-37).
 */
final readonly class RecordClockEventResult
{
    public function __construct(
        public string $recordId,
        public string $type,
        public string $stateAfter,
        public string $businessDate,
        public string $punchedAt,
        public string $timeSource,
        public bool $replayed,
    ) {}
}
