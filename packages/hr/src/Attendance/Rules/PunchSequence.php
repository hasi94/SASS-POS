<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefusal;

/**
 * The punch state machine, pure (T-041 plan Ruling 8; AC-31, AC-32, AC-35,
 * AC-36, AC-44, AC-45; D-10, D-13, D-40, D-46, D-47).
 *
 * States are out, in and on a break. Allowed next: out, a clock-in; in, a break
 * start or a clock-out; on a break, a break end or a clock-out (which ends the
 * break implicitly). The rules are given the employee's **effective** punches
 * and a candidate, and answer with a {@see SequenceDecision}. There is no
 * database and no clock: the candidate's own instant is the time that matters.
 *
 * **A candidate that sorts last** (nothing effective sorts after it) is judged
 * with the specific reasons: `already_clocked_in` naming the open session's
 * start, `not_clocked_in`, `already_on_break`, `not_on_break`; then
 * `session_stale`; then `branch_mismatch` for a session at another branch.
 *
 * **A candidate that sorts before an existing punch** (a device-timed
 * insertion) is valid only if the transition into it and the transition out of
 * it are both allowed and its session's branch is unchanged; otherwise
 * `sequence_invalid`. Because the existing sequence is valid, checking the
 * two neighbours is equivalent to re-checking the whole sequence (a test
 * proves that against the whole-sequence check on random sequences). A lone
 * clock-in before an existing session is therefore always `sequence_invalid`
 * (Q-6): alone it would be followed by another clock-in.
 *
 * **Staleness** (D-13, D-47): a session is stale for a candidate when the
 * candidate's instant minus the session's clock-in is **strictly greater**
 * than `max_session_hours`. A server-timed candidate's instant is the server
 * clock, so this is the spec's rule; a device-timed candidate in order with a
 * session older than the limit is accepted, because its own events are within
 * it. A stale session refuses a clock-out, a break start and a break end, and
 * is closed by the system when a clock-in arrives.
 */
final class PunchSequence
{
    /**
     * Judge one candidate against the employee's effective punches.
     *
     * @param  list<Punch>  $effective  any order; they are read in sort order
     */
    public static function judge(array $effective, Punch $candidate, int $maxSessionHours): SequenceDecision
    {
        $before = [];
        $after = [];

        foreach (Punch::sorted($effective) as $punch) {
            if (Punch::compare($punch, $candidate) <= 0) {
                $before[] = $punch;
            } else {
                $after[] = $punch;
            }
        }

        [$state, $session] = self::walk($before);

        return $after === []
            ? self::judgeLast($state, $session, $candidate, $maxSessionHours)
            : self::judgeInsertion($state, $session, $candidate, $after[0], $maxSessionHours);
    }

    /**
     * Is the session that began at `$sessionStart` stale at `$instant`?
     *
     * Strictly greater than the limit: a session exactly at it is not stale.
     * Reports and day flags call this with the clock; events call it with the
     * candidate's own instant.
     */
    public static function isStale(Punch $sessionStart, int $instant, int $maxSessionHours): bool
    {
        return $instant - $sessionStart->at > $maxSessionHours * AttendanceLimits::MILLIS_PER_HOUR;
    }

    /**
     * Where the employee stands after these punches.
     *
     * @param  list<Punch>  $effective
     */
    public static function stateOf(array $effective): ClockState
    {
        return self::walk(Punch::sorted($effective))[0];
    }

    /**
     * The clock-in of the open session, or null when none is open.
     *
     * @param  list<Punch>  $effective
     */
    public static function openSessionOf(array $effective): ?Punch
    {
        return self::walk(Punch::sorted($effective))[1];
    }

    /**
     * Does the whole sequence satisfy the alternation? The last session may be
     * open. Branch and staleness are not part of it.
     *
     * @param  list<Punch>  $punches  any order; read in sort order
     */
    public static function isValid(array $punches): bool
    {
        $state = ClockState::Out;

        foreach (Punch::sorted($punches) as $punch) {
            if (! $state->allows($punch->type)) {
                return false;
            }

            $state = $punch->type->stateAfter();
        }

        return true;
    }

    /**
     * Walk punches already in order, returning the state after them and the
     * clock-in of the open session. Best effort on a sequence that is not
     * valid: each punch simply sets the state it leaves.
     *
     * @param  list<Punch>  $sorted
     * @return array{0: ClockState, 1: Punch|null}
     */
    private static function walk(array $sorted): array
    {
        $state = ClockState::Out;
        $session = null;

        foreach ($sorted as $punch) {
            $state = $punch->type->stateAfter();

            if ($punch->type === PunchType::ClockIn) {
                $session = $punch;
            } elseif ($punch->type === PunchType::ClockOut) {
                $session = null;
            }
        }

        return [$state, $session];
    }

    private static function judgeLast(ClockState $state, ?Punch $session, Punch $candidate, int $max): SequenceDecision
    {
        if ($candidate->type === PunchType::ClockIn) {
            if ($state === ClockState::Out || $session === null) {
                return SequenceDecision::accepted();
            }

            // A stale open session does not block tomorrow's clock-in: the system closes it first (D-13).
            return self::isStale($session, $candidate->at, $max)
                ? SequenceDecision::accepted($session)
                : SequenceDecision::refused(HrRefusal::AlreadyClockedIn, $session->at);
        }

        if ($state === ClockState::Out || $session === null) {
            return SequenceDecision::refused(HrRefusal::NotClockedIn);
        }

        if ($candidate->type === PunchType::BreakStart && $state === ClockState::OnBreak) {
            return SequenceDecision::refused(HrRefusal::AlreadyOnBreak, $session->at);
        }

        if ($candidate->type === PunchType::BreakEnd && $state === ClockState::In) {
            return SequenceDecision::refused(HrRefusal::NotOnBreak, $session->at);
        }

        if (self::isStale($session, $candidate->at, $max)) {
            return SequenceDecision::refused(HrRefusal::SessionStale, $session->at);
        }

        if ($session->branchId !== $candidate->branchId) {
            return SequenceDecision::refused(HrRefusal::BranchMismatch, $session->at);
        }

        return SequenceDecision::accepted();
    }

    private static function judgeInsertion(ClockState $state, ?Punch $session, Punch $candidate, Punch $next, int $max): SequenceDecision
    {
        if (! $state->allows($candidate->type) || ! $candidate->type->stateAfter()->allows($next->type)) {
            return SequenceDecision::refused(HrRefusal::SequenceInvalid);
        }

        if ($candidate->type === PunchType::ClockIn) {
            return SequenceDecision::accepted();
        }

        if ($session === null) {
            return SequenceDecision::refused(HrRefusal::SequenceInvalid);
        }

        if (self::isStale($session, $candidate->at, $max)) {
            return SequenceDecision::refused(HrRefusal::SessionStale, $session->at);
        }

        // Inserting at another branch would change the branch of a session that already has punches (D-10).
        if ($session->branchId !== $candidate->branchId) {
            return SequenceDecision::refused(HrRefusal::SequenceInvalid);
        }

        return SequenceDecision::accepted();
    }
}
