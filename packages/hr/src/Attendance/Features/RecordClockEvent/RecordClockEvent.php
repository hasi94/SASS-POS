<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RecordClockEvent;

/**
 * Record one clock event: a clock in, a clock out, a break start or a break end
 * (T-041 AC-27 to AC-40).
 *
 * **The terminal id is a separate property, never a field of the body**: the
 * transport sets it from the authenticated terminal token (FP-505), so a till
 * cannot be made to speak for another by what it sends. A `terminal_id` in
 * `$fields` is an unknown field and refused.
 */
final class RecordClockEvent
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ClockEventInput::parse`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $terminalId = null,
        public readonly ?string $actorId = null,
    ) {}
}
