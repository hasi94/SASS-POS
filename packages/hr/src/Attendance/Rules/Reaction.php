<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\OvertimeStatus;

/**
 * The result of {@see OvertimeReaction::decide()}: what to write and what to
 * audit (T-041 plan section 4).
 *
 * `status` and `minutes` are the new values, null when the kind changes
 * neither. `multiplier` is the **fresh** snapshot to store, or null when the
 * record keeps the multiplier it has. `clearDecision` says the approved and
 * rejected columns (who, when, the note) are to be emptied.
 */
final readonly class Reaction
{
    public function __construct(
        public ReactionKind $kind,
        public ?OvertimeStatus $status,
        public ?int $minutes,
        public ?string $multiplier,
        public bool $clearDecision,
        public ReactionAudit $audit,
    ) {}

    public static function nothing(): self
    {
        return new self(ReactionKind::Nothing, null, null, null, false, ReactionAudit::None);
    }
}
