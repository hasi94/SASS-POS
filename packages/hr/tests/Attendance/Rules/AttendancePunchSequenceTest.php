<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\SequenceDecision;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefusal;

/*
|--------------------------------------------------------------------------
| PunchSequence: the punch state machine (T-041 plan step 7, Ruling 8; AC-31,
| AC-32, AC-35, AC-36 logic, AC-44, AC-45)
|--------------------------------------------------------------------------
|
| Pure. A candidate that sorts last is judged with the specific AC-31 reasons;
| one that sorts before an existing punch (a device-timed insertion, D-40) is
| valid only if both neighbours stay allowed and the session branch is
| unchanged. Staleness is measured at the candidate's own instant (D-47).
|
| Every refusal below is paired with the single correcting punch that makes the
| same request succeed, so the cause is the state and nothing else.
*/

const ATT_SEQ_A = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const ATT_SEQ_B = '01BX5ZZKBKACTAV9WEVGEMMVRY';
const ATT_SEQ_MAX = 16;

/** A punch at an instant of 2026-03-02 (UTC) given as `HH:MM[:SS]`, at branch A unless told. */
function attSeqPunch(string $type, string $time, string $branch = ATT_SEQ_A, string $id = ''): Punch
{
    $time = strlen($time) === 5 ? $time.':00' : $time;

    return new Punch(PunchType::from($type), (int) WallClock::parseUtc('2026-03-02T'.$time.'Z'), $branch, PunchSource::Web, $id === '' ? null : $id);
}

/** @param  list<Punch>  $effective */
function attSeqJudge(array $effective, Punch $candidate, int $max = ATT_SEQ_MAX): SequenceDecision
{
    return PunchSequence::judge($effective, $candidate, $max);
}

/** The decision as a short string: `ok`, `ok+close`, or the refusal value. */
function attSeqSays(SequenceDecision $decision): string
{
    if ($decision->accepted) {
        return $decision->staleSessionToClose === null ? 'ok' : 'ok+close';
    }

    return (string) $decision->refusal?->value;
}

it('accepts the allowed next punch from each state (AC-31, AC-45)', function () {
    $cases = [
        'out -> clock_in' => [[], 'clock_in'],
        'in -> break_start' => [[attSeqPunch('clock_in', '09:00')], 'break_start'],
        'in -> clock_out' => [[attSeqPunch('clock_in', '09:00')], 'clock_out'],
        'on break -> break_end' => [[attSeqPunch('clock_in', '09:00'), attSeqPunch('break_start', '12:00')], 'break_end'],
        // D-10: a clock-out during a break is accepted and ends the break implicitly.
        'on break -> clock_out' => [[attSeqPunch('clock_in', '09:00'), attSeqPunch('break_start', '12:00')], 'clock_out'],
        'out again -> clock_in (a split day)' => [[attSeqPunch('clock_in', '09:00'), attSeqPunch('clock_out', '12:00')], 'clock_in'],
    ];

    foreach ($cases as $name => [$existing, $type]) {
        expect([$name => attSeqSays(attSeqJudge($existing, attSeqPunch($type, '13:00')))])->toBe([$name => 'ok']);
    }
});

it('refuses each wrong next punch with its own reason, and the single correcting punch makes it succeed (AC-31, AC-44)', function () {
    $in = attSeqPunch('clock_in', '09:00');
    $onBreak = [$in, attSeqPunch('break_start', '12:00')];

    // [name, existing, candidate type, expected reason, the punch (or punches) that fix the cause]
    $cases = [
        'clock_in while in' => [[$in], 'clock_in', 'already_clocked_in', attSeqPunch('clock_out', '12:30')],
        'clock_in while on break' => [$onBreak, 'clock_in', 'already_clocked_in', attSeqPunch('clock_out', '12:30')],
        'clock_out with no session' => [[], 'clock_out', 'not_clocked_in', attSeqPunch('clock_in', '12:30')],
        'break_start with no session' => [[], 'break_start', 'not_clocked_in', attSeqPunch('clock_in', '12:30')],
        'break_end with no session' => [[], 'break_end', 'not_clocked_in', [attSeqPunch('clock_in', '12:00'), attSeqPunch('break_start', '12:30')]],
        'clock_out after the session closed' => [[$in, attSeqPunch('clock_out', '12:00')], 'clock_out', 'not_clocked_in', attSeqPunch('clock_in', '12:30')],
        'break_start while on break' => [$onBreak, 'break_start', 'already_on_break', attSeqPunch('break_end', '12:30')],
        'break_end while in' => [[$in], 'break_end', 'not_on_break', attSeqPunch('break_start', '12:30')],
    ];

    foreach ($cases as $name => [$existing, $type, $reason, $fix]) {
        $candidate = attSeqPunch($type, '13:00');

        expect([$name => attSeqSays(attSeqJudge($existing, $candidate))])->toBe([$name => $reason]);

        // Control: after the correcting punch the very same request is accepted.
        expect([$name => attSeqSays(attSeqJudge([...$existing, ...(is_array($fix) ? $fix : [$fix])], $candidate))])->toBe([$name => 'ok']);
    }
});

it('names the open session\'s start in an already-clocked-in refusal (AC-31)', function () {
    $decision = attSeqJudge([attSeqPunch('clock_in', '09:00')], attSeqPunch('clock_in', '10:00'));

    expect($decision->accepted)->toBeFalse()
        ->and($decision->refusal)->toBe(HrRefusal::AlreadyClockedIn)
        ->and(WallClock::formatIso((int) $decision->openSince))->toBe('2026-03-02T09:00:00.000Z');
});

it('W9: a clock-out ends a break implicitly, and a break end afterwards is not clocked in (AC-45)', function () {
    $existing = [attSeqPunch('clock_in', '09:00'), attSeqPunch('break_start', '16:30')];
    $out = attSeqPunch('clock_out', '17:00');

    expect(attSeqSays(attSeqJudge($existing, $out)))->toBe('ok')
        ->and(attSeqSays(attSeqJudge([...$existing, $out], attSeqPunch('break_end', '17:10'))))->toBe('not_clocked_in');
});

it('orders punches at one instant clock in, break start, break end, clock out (AC-35)', function () {
    // Each next punch at the same instant has a higher rank than the last, so it sorts last and is judged as a tail.
    $sequence = [];

    foreach (['clock_in', 'break_start', 'break_end', 'clock_out'] as $type) {
        $candidate = attSeqPunch($type, '09:00');

        expect([$type => attSeqSays(attSeqJudge($sequence, $candidate))])->toBe([$type => 'ok']);

        $sequence[] = $candidate;
    }

    // A punch of a lower rank at the instant of a later one sorts before it: a zero-length session takes a break inside it.
    $zero = [attSeqPunch('clock_in', '09:00'), attSeqPunch('clock_out', '09:00')];

    expect(attSeqSays(attSeqJudge($zero, attSeqPunch('break_start', '09:00'))))->toBe('ok')
        // But a break end alone cannot go in there: nothing started a break.
        ->and(attSeqSays(attSeqJudge($zero, attSeqPunch('break_end', '09:00'))))->toBe('sequence_invalid')
        // And a clock-in at the same instant lands on the session's own clock-in: two in a row, out of sequence.
        ->and(attSeqSays(attSeqJudge($zero, attSeqPunch('clock_in', '09:00', ATT_SEQ_A, 'X'))))->toBe('sequence_invalid');
});

it('refuses a break or clock-out at another branch than the open session, and accepts it back at the session\'s (AC-32)', function () {
    $open = [attSeqPunch('clock_in', '09:00', ATT_SEQ_A)];
    $onBreak = [...$open, attSeqPunch('break_start', '12:00', ATT_SEQ_A)];

    foreach ([
        'break_start' => $open, 'clock_out' => $open, 'break_end' => $onBreak,
    ] as $type => $existing) {
        expect([$type => attSeqSays(attSeqJudge($existing, attSeqPunch($type, '13:00', ATT_SEQ_B)))])->toBe([$type => 'branch_mismatch'])
            // Control: the same event at the session's branch is accepted.
            ->and([$type => attSeqSays(attSeqJudge($existing, attSeqPunch($type, '13:00', ATT_SEQ_A)))])->toBe([$type => 'ok']);
    }

    // A clock-in at B while a session is open at A is `already_clocked_in`: the state refusal comes first.
    expect(attSeqSays(attSeqJudge($open, attSeqPunch('clock_in', '13:00', ATT_SEQ_B))))->toBe('already_clocked_in');

    // A session at B is possible only after the one at A is closed.
    expect(attSeqSays(attSeqJudge([...$open, attSeqPunch('clock_out', '12:00', ATT_SEQ_A)], attSeqPunch('clock_in', '13:00', ATT_SEQ_B))))->toBe('ok');
});

it('W16: a server-timed event is stale only strictly after the limit, for each punch the session can take', function () {
    $start = attSeqPunch('clock_in', '08:00');
    $onBreak = [$start, attSeqPunch('break_start', '09:00')];

    // 16 hours after 08:00 is 2026-03-03T00:00; the instant is built from the same day plus a day for the next date.
    $at = static fn (string $iso): Punch => new Punch(PunchType::ClockOut, (int) WallClock::parseUtc($iso), ATT_SEQ_A);
    $as = static fn (string $type, string $iso): Punch => new Punch(PunchType::from($type), (int) WallClock::parseUtc($iso), ATT_SEQ_A);

    foreach ([
        'clock_out' => [[$start], $as('clock_out', '2026-03-03T00:00:00Z'), $as('clock_out', '2026-03-03T00:01:00Z')],
        'break_start' => [[$start], $as('break_start', '2026-03-03T00:00:00Z'), $as('break_start', '2026-03-03T00:00:00.001Z')],
        'break_end' => [$onBreak, $as('break_end', '2026-03-03T00:00:00Z'), $as('break_end', '2026-03-03T00:01:00Z')],
    ] as $type => [$existing, $exactlyAtLimit, $beyond]) {
        expect([$type => attSeqSays(attSeqJudge($existing, $exactlyAtLimit))])->toBe([$type => 'ok'])
            ->and([$type => attSeqSays(attSeqJudge($existing, $beyond))])->toBe([$type => 'session_stale']);
    }

    // Under the limit by one minute is accepted, over it by one minute is stale (the spec's two controls).
    expect(attSeqSays(attSeqJudge([$start], $at('2026-03-02T23:59:00Z'))))->toBe('ok')
        ->and(attSeqSays(attSeqJudge([$start], $at('2026-03-03T00:01:00Z'))))->toBe('session_stale');
});

it('moves the stale limit with max_session_hours', function () {
    $start = attSeqPunch('clock_in', '08:00');
    $out = new Punch(PunchType::ClockOut, (int) WallClock::parseUtc('2026-03-02T20:00:00Z'), ATT_SEQ_A);

    // 12 hours later: stale at a 10 hour limit, fresh at 12 (exactly), fresh at 48 (the largest setting).
    expect(attSeqSays(attSeqJudge([$start], $out, 10)))->toBe('session_stale')
        ->and(attSeqSays(attSeqJudge([$start], $out, 12)))->toBe('ok')
        ->and(attSeqSays(attSeqJudge([$start], $out, 48)))->toBe('ok');
});

it('W17: a clock-in on a stale session is accepted and schedules the system close at the session\'s clock-in instant', function () {
    $start = attSeqPunch('clock_in', '08:00', ATT_SEQ_A, 'S1');
    $in = new Punch(PunchType::ClockIn, (int) WallClock::parseUtc('2026-03-03T00:01:00Z'), ATT_SEQ_A);

    $decision = attSeqJudge([$start], $in);

    expect($decision->accepted)->toBeTrue()
        ->and($decision->staleSessionToClose)->toBe($start)
        ->and(WallClock::formatIso($decision->staleSessionToClose->at))->toBe('2026-03-02T08:00:00.000Z')
        ->and($decision->staleSessionToClose->id)->toBe('S1');

    // Control: one minute earlier the session is not stale, so the clock-in is refused and nothing is scheduled.
    $early = new Punch(PunchType::ClockIn, (int) WallClock::parseUtc('2026-03-02T23:59:00Z'), ATT_SEQ_A);

    expect(attSeqSays(attSeqJudge([$start], $early)))->toBe('already_clocked_in')
        ->and(attSeqJudge([$start], $early)->staleSessionToClose)->toBeNull();

    // A session on a break is open too, and is closed the same way.
    $onBreak = [$start, attSeqPunch('break_start', '09:00')];

    expect(attSeqSays(attSeqJudge($onBreak, $in)))->toBe('ok+close');
});

it('checks the state before staleness and staleness before the branch (AC-27 order)', function () {
    $start = attSeqPunch('clock_in', '08:00');
    $late = static fn (string $type, string $branch): Punch => new Punch(PunchType::from($type), (int) WallClock::parseUtc('2026-03-03T01:00:00Z'), $branch);

    // Stale and at another branch: the stale refusal comes first.
    expect(attSeqSays(attSeqJudge([$start], $late('clock_out', ATT_SEQ_B))))->toBe('session_stale')
        // Stale and the wrong state (a break end while in): the state refusal comes first.
        ->and(attSeqSays(attSeqJudge([$start], $late('break_end', ATT_SEQ_A))))->toBe('not_on_break');
});

it('Q-7: a device-timed session older than the limit is accepted when its own events are in order and within it (D-47)', function () {
    // Staleness is measured at the candidate's own instant, so a synced session from days ago is fine.
    $start = new Punch(PunchType::ClockIn, (int) WallClock::parseUtc('2026-02-24T08:00:00Z'), ATT_SEQ_A);
    $out = new Punch(PunchType::ClockOut, (int) WallClock::parseUtc('2026-02-24T16:00:00Z'), ATT_SEQ_A);
    $outTooLate = new Punch(PunchType::ClockOut, (int) WallClock::parseUtc('2026-02-25T00:00:01Z'), ATT_SEQ_A);

    expect(attSeqSays(attSeqJudge([$start], $out)))->toBe('ok')
        // Exactly at the limit and one second beyond it.
        ->and(attSeqSays(attSeqJudge([$start], new Punch(PunchType::ClockOut, (int) WallClock::parseUtc('2026-02-25T00:00:00Z'), ATT_SEQ_A))))->toBe('ok')
        ->and(attSeqSays(attSeqJudge([$start], $outTooLate)))->toBe('session_stale');
});

it('AC-35: a device clock-out before its clock-in is refused, and accepted once the clock-in exists', function () {
    // A later session already stands; the clock-out for an earlier one arrives with no clock-in before it.
    $later = [attSeqPunch('clock_in', '14:00'), attSeqPunch('clock_out', '17:00')];
    $out = attSeqPunch('clock_out', '12:00');

    expect(attSeqSays(attSeqJudge($later, $out)))->toBe('sequence_invalid');

    // Once its clock-in exists, the same clock-out is accepted.
    $withIn = [attSeqPunch('clock_in', '09:00'), ...$later];

    expect(attSeqSays(attSeqJudge($withIn, $out)))->toBe('ok');

    // With nothing before it at all, a tail clock-out gets the specific reason: no session.
    expect(attSeqSays(attSeqJudge([], $out)))->toBe('not_clocked_in');
});

it('AC-35: a lone clock-in dated before an existing completed session is refused, and one after the latest clock-out accepted (Q-6)', function () {
    $session = [attSeqPunch('clock_in', '09:00'), attSeqPunch('clock_out', '17:00')];

    expect(attSeqSays(attSeqJudge($session, attSeqPunch('clock_in', '07:00'))))->toBe('sequence_invalid')
        ->and(attSeqSays(attSeqJudge($session, attSeqPunch('clock_in', '08:59:59'))))->toBe('sequence_invalid')
        ->and(attSeqSays(attSeqJudge($session, attSeqPunch('clock_in', '17:00:01'))))->toBe('ok')
        // At the clock-out's own instant a clock-in sorts before it, so it lands inside the session: two in a row.
        ->and(attSeqSays(attSeqJudge($session, attSeqPunch('clock_in', '17:00'))))->toBe('sequence_invalid');
});

it('AC-35: a break pair arriving out of order is accepted piece by piece inside its session', function () {
    $session = [attSeqPunch('clock_in', '09:00'), attSeqPunch('clock_out', '17:00')];

    // The break start goes in first; the break end has nothing to end until then.
    expect(attSeqSays(attSeqJudge($session, attSeqPunch('break_end', '12:30'))))->toBe('sequence_invalid');

    $withStart = [attSeqPunch('clock_in', '09:00'), attSeqPunch('break_start', '12:00'), attSeqPunch('clock_out', '17:00')];

    expect(attSeqSays(attSeqJudge($session, attSeqPunch('break_start', '12:00'))))->toBe('ok')
        ->and(attSeqSays(attSeqJudge($withStart, attSeqPunch('break_end', '12:30'))))->toBe('ok')
        // A second break start before the first has ended is out of sequence.
        ->and(attSeqSays(attSeqJudge($withStart, attSeqPunch('break_start', '12:10'))))->toBe('sequence_invalid')
        // A break end after the clock-out is not an insertion but a tail: no session is open.
        ->and(attSeqSays(attSeqJudge($withStart, attSeqPunch('break_end', '17:30'))))->toBe('not_clocked_in');
});

it('AC-35: an insertion at another branch than its session changes the session\'s branch and is refused', function () {
    $session = [attSeqPunch('clock_in', '09:00', ATT_SEQ_A), attSeqPunch('clock_out', '17:00', ATT_SEQ_A)];

    expect(attSeqSays(attSeqJudge($session, attSeqPunch('break_start', '12:00', ATT_SEQ_B))))->toBe('sequence_invalid')
        // Control: at the session's branch the same insertion is accepted.
        ->and(attSeqSays(attSeqJudge($session, attSeqPunch('break_start', '12:00', ATT_SEQ_A))))->toBe('ok');
});

it('AC-35: an insertion into a stale session is stale, measured at the insertion\'s own instant', function () {
    $session = [attSeqPunch('clock_in', '08:00'), new Punch(PunchType::ClockOut, (int) WallClock::parseUtc('2026-03-04T00:00:00Z'), ATT_SEQ_A)];
    $break = static fn (string $iso): Punch => new Punch(PunchType::BreakStart, (int) WallClock::parseUtc($iso), ATT_SEQ_A);

    expect(attSeqSays(attSeqJudge($session, $break('2026-03-03T00:00:00Z'))))->toBe('ok')
        ->and(attSeqSays(attSeqJudge($session, $break('2026-03-03T00:01:00Z'))))->toBe('session_stale');
});

it('equals a whole-sequence re-check: judging the two neighbours is judging every punch (Ruling 8)', function () {
    mt_srand(41);

    $types = PunchType::cases();
    $checked = ['accepted' => 0, 'refused' => 0, 'insertions' => 0];

    for ($round = 0; $round < 400; $round++) {
        // A valid existing sequence: random walk through the state machine, instants strictly increasing.
        $existing = [];
        $state = ClockState::Out;
        $at = (int) WallClock::parseUtc('2026-03-02T00:00:00Z');

        for ($step = mt_rand(0, 9); $step > 0; $step--) {
            $allowed = array_values(array_filter($types, static fn (PunchType $type): bool => $state->allows($type)));
            $type = $allowed[mt_rand(0, count($allowed) - 1)];
            $at += mt_rand(1, 3) * 60000;
            $existing[] = new Punch($type, $at, ATT_SEQ_A);
            $state = $type->stateAfter();
        }

        $candidate = new Punch($types[mt_rand(0, 3)], (int) WallClock::parseUtc('2026-03-02T00:00:00Z') + mt_rand(0, 32) * 60000, ATT_SEQ_A);

        // The reference: put the candidate in, sort, and ask whether the whole alternation still holds.
        $whole = [...$existing, $candidate];
        usort($whole, static fn (Punch $a, Punch $b): int => Punch::compare($a, $b));
        $wholeValid = PunchSequence::isValid($whole);

        $decision = attSeqJudge($existing, $candidate, 48);

        expect([$round => $decision->accepted])->toBe([$round => $wholeValid]);

        $checked[$decision->accepted ? 'accepted' : 'refused']++;

        foreach ($existing as $punch) {
            if (Punch::compare($candidate, $punch) < 0) {
                $checked['insertions']++;

                break;
            }
        }
    }

    // The sweep judged both outcomes, and a real number of insertions (not only tails).
    fwrite(STDOUT, "\nwhole-sequence equivalence: ".json_encode($checked)."\n");

    expect($checked['accepted'])->toBeGreaterThan(20)
        ->and($checked['refused'])->toBeGreaterThan(20)
        ->and($checked['insertions'])->toBeGreaterThan(50);
});

it('reads the state and the open session from a sequence', function () {
    $in = attSeqPunch('clock_in', '09:00', ATT_SEQ_A, 'S1');
    $break = attSeqPunch('break_start', '12:00');

    expect(PunchSequence::stateOf([]))->toBe(ClockState::Out)
        ->and(PunchSequence::openSessionOf([]))->toBeNull()
        ->and(PunchSequence::stateOf([$in]))->toBe(ClockState::In)
        ->and(PunchSequence::openSessionOf([$in]))->toBe($in)
        ->and(PunchSequence::stateOf([$in, $break]))->toBe(ClockState::OnBreak)
        ->and(PunchSequence::openSessionOf([$in, $break]))->toBe($in)
        ->and(PunchSequence::stateOf([$in, attSeqPunch('clock_out', '17:00')]))->toBe(ClockState::Out)
        ->and(PunchSequence::openSessionOf([$in, attSeqPunch('clock_out', '17:00')]))->toBeNull()
        // A second session after a closed one: the open session is the second.
        ->and(PunchSequence::openSessionOf([$in, attSeqPunch('clock_out', '12:00'), attSeqPunch('clock_in', '13:00', ATT_SEQ_A, 'S2')])?->id)->toBe('S2')
        // Unsorted input is read in time order.
        ->and(PunchSequence::stateOf([$break, $in]))->toBe(ClockState::OnBreak);
});

it('says a session is stale for an instant strictly beyond the limit, for reports as well as events', function () {
    $start = attSeqPunch('clock_in', '08:00');
    $limit = (int) WallClock::parseUtc('2026-03-03T00:00:00Z');

    expect(PunchSequence::isStale($start, $limit, 16))->toBeFalse()
        ->and(PunchSequence::isStale($start, $limit + 1, 16))->toBeTrue()
        ->and(PunchSequence::isStale($start, $start->at, 16))->toBeFalse()
        ->and(PunchSequence::isStale($start, $limit, 15))->toBeTrue();
});

it('validates a whole sequence by the alternation alone', function () {
    $valid = [attSeqPunch('clock_in', '09:00'), attSeqPunch('break_start', '12:00'), attSeqPunch('break_end', '12:30'), attSeqPunch('clock_out', '17:00')];

    expect(PunchSequence::isValid([]))->toBeTrue()
        ->and(PunchSequence::isValid($valid))->toBeTrue()
        // An open session at the end is valid (the last one may be open).
        ->and(PunchSequence::isValid([attSeqPunch('clock_in', '09:00')]))->toBeTrue()
        ->and(PunchSequence::isValid([attSeqPunch('clock_out', '09:00')]))->toBeFalse()
        ->and(PunchSequence::isValid([attSeqPunch('clock_in', '09:00'), attSeqPunch('clock_in', '10:00')]))->toBeFalse()
        ->and(PunchSequence::isValid([attSeqPunch('clock_in', '09:00'), attSeqPunch('break_end', '10:00')]))->toBeFalse();
});
