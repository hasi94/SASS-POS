<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Exceptions\HrRefusal;

/**
 * What {@see PunchSequence} decided about one candidate punch (T-041 plan
 * Ruling 8).
 *
 * Either accepted, possibly with a stale session the handler must close first
 * (AC-36), or refused with one reason from the closed vocabulary and, for the
 * refusals that name a session, that session's start so the message can say
 * "open since". A value, not an exception: the pure core never throws for a
 * refusal, the handler decides how to report it.
 */
final readonly class SequenceDecision
{
    private function __construct(
        public bool $accepted,
        public ?HrRefusal $refusal,
        public ?Punch $staleSessionToClose,
        public ?int $openSince,
    ) {}

    /**
     * @param  Punch|null  $staleSessionToClose  the clock-in of the stale session this punch's clock-in closes, if any
     */
    public static function accepted(?Punch $staleSessionToClose = null): self
    {
        return new self(true, null, $staleSessionToClose, null);
    }

    /**
     * @param  int|null  $openSince  the start of the session the refusal is about, in epoch milliseconds
     */
    public static function refused(HrRefusal $reason, ?int $openSince = null): self
    {
        return new self(false, $reason, null, $openSince);
    }
}
