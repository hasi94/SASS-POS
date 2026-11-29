<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\CorrectionChange;
use Flexipos\Hr\Attendance\Rules\CorrectionChanges;
use Flexipos\Hr\Attendance\Rules\CorrectionDay;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefused;

/*
|--------------------------------------------------------------------------
| CorrectionChanges: parsing a correction's items and checking the sequence
| they leave (T-041 plan step 9; AC-47, AC-48, AC-52, D-50; Q-10)
|--------------------------------------------------------------------------
|
| Pure. A correction is a request holding one to ten items, each an add of a
| punch or a void of one. The resulting-sequence check applies the voids and
| then the adds to the employee's effective punches of the business date and
| asks that the alternation hold, that no add repeat a punch (a voided one
| included: the unique key spans them), that the 50-row limit hold, and that a
| clock-in add fall on the correction's business date.
*/

const ATT_CC_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const ATT_CC_OTHER = '01BX5ZZKBKACTAV9WEVGEMMVRY';
const ATT_CC_ZONE = 'Asia/Colombo';

/** An instant on 2026-03-02 in Colombo (UTC+05:30), given as local `HH:MM`. */
function attCcAt(string $local): int
{
    return WallClock::toUtc('2026-03-02', $local, ATT_CC_ZONE);
}

/** A well-formed ULID ending in a two-character suffix, so a short name stands for a real id. */
function attCcId(string $suffix): string
{
    return strlen($suffix) === 26 ? $suffix : '01JABCDEFGHJKMNPQRSTVWXY'.$suffix;
}

function attCcPunch(string $type, string $local, string $id, string $branch = ATT_CC_BRANCH, PunchSource $source = PunchSource::Web): Punch
{
    return new Punch(PunchType::from($type), attCcAt($local), $branch, $source, attCcId($id));
}

/** @return array<string, string> an add item, as the request carries it */
function attCcAdd(string $type, string $local): array
{
    return ['op' => 'add', 'type' => $type, 'at' => WallClock::formatIso(attCcAt($local))];
}

/** @return array<string, string> a void item */
function attCcVoid(string $id): array
{
    return ['op' => 'void', 'record_id' => attCcId($id)];
}

/**
 * @param  list<Punch>  $effective
 * @param  list<Punch>  $voided  rows that exist but carry a void
 */
function attCcDay(array $effective, array $voided = [], string $branch = ATT_CC_BRANCH): CorrectionDay
{
    return new CorrectionDay('2026-03-02', $branch, ATT_CC_ZONE, $effective, [...$effective, ...$voided]);
}

/** Parse, then check against a day; `ok:<n punches>` or `reason:field`. */
function attCcRun(mixed $items, CorrectionDay $day): string
{
    try {
        $result = CorrectionChanges::apply(CorrectionChanges::parse($items), $day);

        return 'ok:'.count($result);
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

it('AC-47: accepts one to ten items and refuses none or eleven', function () {
    $void = attCcVoid('01JABCDEFGHJKMNPQRSTVWXY'.'Z0');

    expect(count(CorrectionChanges::parse([attCcAdd('clock_in', '09:00')])))->toBe(1)
        ->and(count(CorrectionChanges::parse(array_fill(0, 10, $void))))->toBe(10);

    foreach ([[], array_fill(0, 11, $void), 'x', null, 7, ['a' => $void], [1 => $void]] as $bad) {
        try {
            CorrectionChanges::parse($bad);
            $outcome = 'accepted';
        } catch (HrRefused $refused) {
            $outcome = $refused->reason->value.':'.$refused->field;
        }

        expect([json_encode($bad) => $outcome])->toBe([json_encode($bad) => 'validation:changes']);
    }
});

it('AC-47: reads an add as a type and a UTC instant, and a void as a record id, and names a bad item by its place', function () {
    $items = CorrectionChanges::parse([
        attCcAdd('clock_out', '17:00'),
        ['op' => 'void', 'record_id' => strtolower('01JABCDEFGHJKMNPQRSTVWXYZ0')],
        ['op' => 'add', 'type' => 'break_start', 'at' => '2026-03-02T06:00:00.5Z'],
    ]);

    expect($items[0]->isAdd())->toBeTrue()
        ->and($items[0]->type)->toBe(PunchType::ClockOut)
        ->and($items[0]->at)->toBe(attCcAt('17:00'))
        ->and($items[1]->isAdd())->toBeFalse()
        ->and($items[1]->recordId)->toBe('01JABCDEFGHJKMNPQRSTVWXYZ0')
        ->and($items[2]->at)->toBe((int) WallClock::parseUtc('2026-03-02T06:00:00.500Z'));

    $bad = [
        'unknown op' => ['op' => 'edit', 'record_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0'],
        'no op' => ['type' => 'clock_in', 'at' => '2026-03-02T06:00:00Z'],
        'add with an extra key' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T06:00:00Z', 'note' => 'x'],
        'add with a record id' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T06:00:00Z', 'record_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0'],
        'add with no instant' => ['op' => 'add', 'type' => 'clock_in'],
        'add with no type' => ['op' => 'add', 'at' => '2026-03-02T06:00:00Z'],
        'add with a bad type' => ['op' => 'add', 'type' => 'lunch', 'at' => '2026-03-02T06:00:00Z'],
        'add with a non-string type' => ['op' => 'add', 'type' => 1, 'at' => '2026-03-02T06:00:00Z'],
        'add with an offset instant' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T11:30:00+05:30'],
        'add with a local instant' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02 06:00:00'],
        'add with a fraction too long' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T06:00:00.1234Z'],
        'add with an impossible date' => ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-02-30T06:00:00Z'],
        'add with a numeric instant' => ['op' => 'add', 'type' => 'clock_in', 'at' => 1772352000],
        'void with an extra key' => ['op' => 'void', 'record_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'type' => 'clock_in'],
        'void with a bad id' => ['op' => 'void', 'record_id' => 'not-an-id'],
        'void with no id' => ['op' => 'void'],
        'void with a numeric id' => ['op' => 'void', 'record_id' => 12],
        'not an object' => 'clock_in',
    ];

    foreach ($bad as $name => $item) {
        // The bad item is the second one, so the refusal must say `changes[1]` and not just `changes`.
        try {
            CorrectionChanges::parse([attCcAdd('clock_in', '09:00'), $item]);
            $outcome = 'accepted';
        } catch (HrRefused $refused) {
            $outcome = $refused->reason->value.':'.$refused->field;
        }

        expect([$name => $outcome])->toBe([$name => 'validation:changes[1]']);
    }
});

it('AC-48: a missing clock-out added to an open session is a valid sequence', function () {
    $day = attCcDay([attCcPunch('clock_in', '09:00', 'A1')]);

    expect(attCcRun([attCcAdd('clock_out', '17:00')], $day))->toBe('ok:2');

    $result = CorrectionChanges::apply(CorrectionChanges::parse([attCcAdd('clock_out', '17:00')]), $day);

    // The result is the whole effective sequence in order, and the add is a correction's: at the correction's branch.
    expect(array_map(static fn (Punch $punch): string => $punch->type->value, $result))->toBe(['clock_in', 'clock_out'])
        ->and($result[1]->branchId)->toBe(ATT_CC_BRANCH)
        ->and($result[1]->source)->toBe(PunchSource::Manual)
        ->and(PunchSequence::isValid($result))->toBeTrue();
});

it('AC-48: a second clock-in while a session is open is refused as sequence_invalid, and fine once the first is closed', function () {
    $open = attCcDay([attCcPunch('clock_in', '09:00', 'A1')]);

    expect(attCcRun([attCcAdd('clock_in', '12:00')], $open))->toBe('sequence_invalid:')
        // Control: close the first session in the same correction, and the second clock-in follows validly.
        ->and(attCcRun([attCcAdd('clock_out', '11:00'), attCcAdd('clock_in', '12:00')], $open))->toBe('ok:3');
});

it('AC-48: refuses an add that leaves an orphan or a break out of place', function () {
    $session = attCcDay([attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')]);

    expect(attCcRun([attCcAdd('break_end', '12:00')], $session))->toBe('sequence_invalid:')
        ->and(attCcRun([attCcAdd('clock_out', '18:00')], $session))->toBe('sequence_invalid:')
        // Control: a whole break pair inside the session is valid.
        ->and(attCcRun([attCcAdd('break_start', '12:00'), attCcAdd('break_end', '12:30')], $session))->toBe('ok:4');
});

it('AC-48, W18: voiding the system clock-out and adding the true one is valid, voids applying before adds', function () {
    $in = attCcPunch('clock_in', '09:00', 'A1');
    $close = attCcPunch('clock_out', '09:00', 'A2', ATT_CC_BRANCH, PunchSource::System);
    $day = attCcDay([$in, $close]);

    expect(attCcRun([attCcVoid('A2'), attCcAdd('clock_out', '17:00')], $day))->toBe('ok:2')
        // The order the items are listed in does not matter: voids always apply first.
        ->and(attCcRun([attCcAdd('clock_out', '17:00'), attCcVoid('A2')], $day))->toBe('ok:2')
        // Without the void the second clock-out follows a closed session.
        ->and(attCcRun([attCcAdd('clock_out', '17:00')], $day))->toBe('sequence_invalid:');

    $result = CorrectionChanges::apply(CorrectionChanges::parse([attCcVoid('A2'), attCcAdd('clock_out', '17:00')]), $day);

    expect(array_map(static fn (Punch $punch): ?string => $punch->id, $result))->toBe([attCcId('A1'), null]);
});

it('AC-47: a void must name an effective punch of this date at this branch, and only once', function () {
    $day = attCcDay(
        [
            attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('break_start', '12:00', 'A2'), attCcPunch('break_end', '12:30', 'A3'),
            attCcPunch('clock_out', '17:00', 'A4'), attCcPunch('clock_in', '18:00', 'B1', ATT_CC_OTHER),
        ],
        [attCcPunch('break_start', '10:00', 'V1')],
    );

    // An id that is not in the day, one already voided, and one at another branch are all `validation` naming the item.
    expect(attCcRun([['op' => 'void', 'record_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0']], $day))->toBe('validation:changes[0]')
        ->and(attCcRun([attCcVoid('V1')], $day))->toBe('validation:changes[0]')
        ->and(attCcRun([attCcAdd('break_start', '10:00'), attCcVoid('B1')], $day))->toBe('validation:changes[1]')
        // The same record twice in one correction would write a second void row.
        ->and(attCcRun([attCcVoid('A2'), attCcVoid('A2')], $day))->toBe('validation:changes[1]')
        // Control: a real pair at the correction's branch is accepted (three effective punches remain).
        ->and(attCcRun([attCcVoid('A2'), attCcVoid('A3')], $day))->toBe('ok:3');
});

it('AC-47: a void of a punch that leaves the sequence valid is accepted', function () {
    $day = attCcDay([
        attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('break_start', '12:00', 'A2'), attCcPunch('break_end', '12:30', 'A3'),
        attCcPunch('clock_out', '17:00', 'A4'),
    ]);

    // Voiding the whole break pair, or the whole session, is valid; voiding half a pair is not.
    expect(attCcRun([attCcVoid('A2'), attCcVoid('A3')], $day))->toBe('ok:2')
        ->and(attCcRun([attCcVoid('A1'), attCcVoid('A2'), attCcVoid('A3'), attCcVoid('A4')], $day))->toBe('ok:0')
        ->and(attCcRun([attCcVoid('A2')], $day))->toBe('sequence_invalid:')
        ->and(attCcRun([attCcVoid('A1')], $day))->toBe('sequence_invalid:');
});

it('AC-48: an add equal to an existing punch is a duplicate, voided or not, and so are two equal adds', function () {
    $day = attCcDay([attCcPunch('clock_in', '09:00', 'A1')], [attCcPunch('clock_out', '17:00', 'V1')]);

    expect(attCcRun([attCcAdd('clock_in', '09:00')], $day))->toBe('duplicate_punch:')
        // A voided punch still holds its row, and the unique key spans it.
        ->and(attCcRun([attCcAdd('clock_out', '17:00')], $day))->toBe('duplicate_punch:')
        ->and(attCcRun([attCcAdd('clock_out', '16:00'), attCcAdd('clock_out', '16:00')], $day))->toBe('duplicate_punch:')
        // Control: the same type at another instant, and another type at the same instant, are not duplicates.
        ->and(attCcRun([attCcAdd('clock_out', '17:01')], $day))->toBe('ok:2')
        ->and(attCcRun([attCcAdd('break_start', '09:00')], $day))->toBe('ok:2');
});

it('AC-48: holds the 50-punch limit, counting voided rows, and accepts exactly fifty', function () {
    // 48 punch rows already (a long run of break pairs inside one session would be valid, so build rows only).
    $rows = [];

    for ($i = 0; $i < 24; $i++) {
        $rows[] = new Punch(PunchType::BreakStart, attCcAt('09:00') + $i * 120000, ATT_CC_BRANCH, PunchSource::Web, 'R'.$i.'S');
        $rows[] = new Punch(PunchType::BreakEnd, attCcAt('09:00') + $i * 120000 + 60000, ATT_CC_BRANCH, PunchSource::Web, 'R'.$i.'E');
    }

    // Everything but a lone open clock-in is voided, so the effective sequence stays valid while the row count is high.
    $clockIn = attCcPunch('clock_in', '08:00', 'A1');
    $day = new CorrectionDay('2026-03-02', ATT_CC_BRANCH, ATT_CC_ZONE, [$clockIn], [$clockIn, ...$rows]);

    // 49 rows: one add reaches 50 (accepted), two reach 51 (refused).
    expect(count($day->rows))->toBe(49)
        ->and(attCcRun([attCcAdd('clock_out', '18:00')], $day))->toBe('ok:2')
        ->and(attCcRun([attCcAdd('clock_out', '18:00'), attCcAdd('clock_in', '19:00')], $day))->toBe('punch_limit:');

    // A void does not make room: voided rows count.
    expect(attCcRun([attCcVoid('A1'), attCcAdd('clock_in', '08:30'), attCcAdd('clock_out', '18:00')], $day))->toBe('punch_limit:');
});

it('Q-10, D-50: a clock-in add must fall on the correction\'s date in the branch zone, other adds may cross midnight', function () {
    $day = attCcDay([]);

    // 2026-03-01T18:30:00Z is 00:00 on 2026-03-02 in Colombo: the first instant of the date.
    $firstInstant = ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-01T18:30:00Z'];
    $beforeIt = ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-01T18:29:59Z'];
    $lastInstant = ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T18:29:59Z'];
    $nextDate = ['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T18:30:00Z'];

    expect(attCcRun([$firstInstant], $day))->toBe('ok:1')
        ->and(attCcRun([$lastInstant], $day))->toBe('ok:1')
        ->and(attCcRun([$beforeIt], $day))->toBe('validation:changes[0]')
        ->and(attCcRun([$nextDate], $day))->toBe('validation:changes[0]')
        // The item named is the offending one, not the first.
        ->and(attCcRun([$firstInstant, $nextDate], $day))->toBe('validation:changes[1]');

    // A night session's clock-out lands on the next calendar date and is fine.
    $night = attCcDay([attCcPunch('clock_in', '22:00', 'N1')]);

    expect(attCcRun([['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-03T01:00:00Z']], $night))->toBe('ok:2');
});

it('AC-48: judges every session by one branch, so a break at another branch inside a session is refused', function () {
    $day = attCcDay([attCcPunch('clock_in', '09:00', 'A1', ATT_CC_OTHER), attCcPunch('clock_out', '17:00', 'A2', ATT_CC_OTHER)]);

    // The correction is at ATT_CC_BRANCH; the existing session is at ATT_CC_OTHER.
    expect(attCcRun([attCcAdd('break_start', '12:00'), attCcAdd('break_end', '12:30')], $day))->toBe('sequence_invalid:')
        // Control: a separate session at the correction's branch, after the first, is valid.
        ->and(attCcRun([attCcAdd('clock_in', '18:00'), attCcAdd('clock_out', '20:00')], $day))->toBe('ok:4');
});

it('names the first problem it finds, in a fixed order: items, then duplicates, then the limit, then the sequence', function () {
    $day = attCcDay([attCcPunch('clock_in', '09:00', 'A1')]);

    // A bad void and a duplicate add: the void is judged first.
    expect(attCcRun([attCcAdd('clock_in', '09:00'), attCcVoid('01JABCDEFGHJKMNPQRSTVWXYZ0')], $day))->toBe('validation:changes[1]')
        // A duplicate and a bad sequence: the duplicate is named.
        ->and(attCcRun([attCcAdd('clock_in', '09:00')], $day))->toBe('duplicate_punch:');
});

it('builds a change from the two shapes', function () {
    $add = CorrectionChange::add(PunchType::ClockIn, 1000);
    $void = CorrectionChange::void('A1');

    expect($add->isAdd())->toBeTrue()
        ->and([$add->type, $add->at, $add->recordId])->toBe([PunchType::ClockIn, 1000, null])
        ->and($void->isAdd())->toBeFalse()
        ->and([$void->type, $void->at, $void->recordId])->toBe([null, null, 'A1']);
});

/**
 * A day with the punches of other business dates that sit next to it in time.
 *
 * @param  list<Punch>  $effective
 * @param  list<Punch>  $neighbours
 */
function attCcDayBeside(array $effective, array $neighbours): CorrectionDay
{
    return attCcDay($effective)->withNeighbours($neighbours);
}

it('AC-48, across dates: refuses a result whose first punch does not sort strictly after the earlier date\'s last, tie order counting', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];
    $add = [attCcAdd('clock_in', '08:00'), attCcAdd('clock_out', '08:30')];

    // The earlier date's last punch is a clock-out, placed inside, at the start of, and clear of the added pair.
    $night = static fn (string $local, string $type = 'clock_out'): CorrectionDay => attCcDayBeside($session, [attCcPunch($type, $local, 'N2')]);

    expect(attCcRun($add, $night('08:15')))->toBe('sequence_invalid:')
        // At the added clock-in's own instant the earlier clock-out would sort after it: tie order counts.
        ->and(attCcRun($add, $night('08:00')))->toBe('sequence_invalid:')
        // Control: strictly before the added clock-in.
        ->and(attCcRun($add, attCcDayBeside($session, [new Punch(PunchType::ClockOut, attCcAt('08:00') - 1, ATT_CC_BRANCH, PunchSource::Web, attCcId('N2'))])))->toBe('ok:4')
        ->and(attCcRun($add, $night('07:00')))->toBe('ok:4');
});

it('AC-48, across dates: refuses a first punch that begins while the earlier date\'s session is still open', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];

    expect(attCcRun([attCcAdd('break_start', '10:00'), attCcAdd('break_end', '10:30')], attCcDayBeside($session, [attCcPunch('clock_in', '07:00', 'N1')])))->toBe('sequence_invalid:')
        ->and(attCcRun([attCcAdd('break_start', '10:00'), attCcAdd('break_end', '10:30')], attCcDayBeside($session, [attCcPunch('break_end', '07:00', 'N1')])))->toBe('sequence_invalid:')
        ->and(attCcRun([attCcAdd('break_start', '10:00'), attCcAdd('break_end', '10:30')], attCcDayBeside($session, [attCcPunch('break_start', '07:00', 'N1')])))->toBe('sequence_invalid:')
        // Control: the earlier session ended.
        ->and(attCcRun([attCcAdd('break_start', '10:00'), attCcAdd('break_end', '10:30')], attCcDayBeside($session, [attCcPunch('clock_out', '07:00', 'N1')])))->toBe('ok:4');
});

it('AC-48, across dates: refuses a result whose last punch does not sort strictly before the next date\'s first, tie order counting', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];
    $later = static fn (string $type, int $at): CorrectionDay => attCcDayBeside($session, [new Punch(PunchType::from($type), $at, ATT_CC_BRANCH, PunchSource::Web, attCcId('L1'))]);
    $voidOut = [attCcVoid('A2'), attCcAdd('clock_out', '20:00')];

    expect(attCcRun($voidOut, $later('clock_in', attCcAt('19:00'))))->toBe('sequence_invalid:')
        // At the same instant a clock-out sorts after the later clock-in.
        ->and(attCcRun($voidOut, $later('clock_in', attCcAt('20:00'))))->toBe('sequence_invalid:')
        // One millisecond clear of it, and the result sits before it.
        ->and(attCcRun($voidOut, $later('clock_in', attCcAt('20:00') + 1)))->toBe('ok:2')
        ->and(attCcRun($voidOut, $later('clock_in', attCcAt('21:00'))))->toBe('ok:2')
        // A punch of another date that equals the result's last (same type, same instant) is not strictly after it.
        ->and(attCcRun($voidOut, $later('clock_out', attCcAt('20:00'))))->toBe('sequence_invalid:')
        ->and(attCcRun($voidOut, $later('clock_out', attCcAt('20:00') + 1)))->toBe('ok:2');
});

it('AC-48, across dates: refuses a result that ends with an open session while a later punch exists, and accepts it when none does', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];
    $next = attCcPunch('clock_in', '08:00', 'L1');
    $next = new Punch($next->type, $next->at + 24 * 3600 * 1000, $next->branchId, $next->source, $next->id);

    expect(attCcRun([attCcVoid('A2')], attCcDayBeside($session, [$next])))->toBe('sequence_invalid:')
        // Control: the same void with nothing after the date leaves the last session open, which is allowed.
        ->and(attCcRun([attCcVoid('A2')], attCcDayBeside($session, [])))->toBe('ok:1')
        // Control: a later punch beside a closed result.
        ->and(attCcRun([attCcAdd('break_start', '10:00'), attCcAdd('break_end', '10:30')], attCcDayBeside($session, [$next])))->toBe('ok:4');
});

it('AC-48, across dates: judges nothing against the neighbours when the date would be left empty', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];

    expect(attCcRun([attCcVoid('A1'), attCcVoid('A2')], attCcDayBeside($session, [attCcPunch('clock_in', '07:00', 'N1'), attCcPunch('clock_in', '20:00', 'L1')])))->toBe('ok:0');
});

it('AC-48, across dates: names the punch that would open the date after the changes, ignoring what apply would refuse', function () {
    $session = [attCcPunch('clock_in', '09:00', 'A1'), attCcPunch('clock_out', '17:00', 'A2')];
    $day = attCcDay($session);
    $first = static fn (array $items): ?Punch => CorrectionChanges::firstResulting(CorrectionChanges::parse($items), $day);

    expect($first([attCcAdd('break_start', '10:00')])?->at)->toBe(attCcAt('09:00'))
        // An add that sorts earlier opens the date.
        ->and($first([attCcAdd('clock_in', '07:00')])?->at)->toBe(attCcAt('07:00'))
        // The first punch voided: the next one opens it.
        ->and($first([attCcVoid('A1')])?->at)->toBe(attCcAt('17:00'))
        // Everything voided: none.
        ->and($first([attCcVoid('A1'), attCcVoid('A2')]))->toBeNull()
        // A void naming a record the date does not hold changes nothing here (apply refuses it).
        ->and($first([['op' => 'void', 'record_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0']])?->at)->toBe(attCcAt('09:00'));
});
