<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Leave\Rules\BalanceFigures;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Leave\Rules\Transitions;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use LogicException;

/*
|--------------------------------------------------------------------------
| Transitions: what each step in a request's life writes to the ledger
| (T-044 plan step 6; AC-53, AC-39, D-7, D-20)
|--------------------------------------------------------------------------
|
| Pure. The AC-53 table row by row, every row with all five figures after it;
| submit then reject, and submit, approve, revoke, each return to the starting
| figures; approval leaves `available` unchanged; a type without a balance
| writes nothing; a step already taken, or a ledger that disagrees with its
| type, is a defect and not a refusal.
*/

const LEAVE_TR_REQUEST = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * A little ledger the tests append postings to, kept as the kind and halves the figures read.
 *
 * @param  list<array{kind: LedgerKind, halves: int}>  $ledger
 * @param  list<Posting>  $postings
 * @return list<array{kind: LedgerKind, halves: int}>
 */
function leaveTrAppend(array $ledger, array $postings): array
{
    foreach ($postings as $posting) {
        $ledger[] = ['kind' => $posting->kind, 'halves' => $posting->days->halves];
    }

    return $ledger;
}

/**
 * The kinds of the entries of the one request in the ledger.
 *
 * @param  list<array{kind: LedgerKind, halves: int}>  $ledger
 * @return list<LedgerKind>
 */
function leaveTrKinds(array $ledger): array
{
    return array_values(array_map(static fn (array $entry): LedgerKind => $entry['kind'], array_filter(
        $ledger,
        static fn (array $entry): bool => $entry['kind'] !== LedgerKind::Entitlement
    )));
}

/**
 * The five figures in halves: entitled, adjusted, taken, pending, available.
 *
 * @param  list<array{kind: LedgerKind, halves: int}>  $ledger
 * @return list<int>
 */
function leaveTrFigures(array $ledger): array
{
    $figures = BalanceFigures::fromEntries($ledger);

    return [$figures->entitled->halves, $figures->adjusted->halves, $figures->taken->halves, $figures->pending->halves, $figures->available->halves];
}

/**
 * @param  list<Posting>  $postings
 * @return list<string> `kind:signed-days`
 */
function leaveTrNames(array $postings): array
{
    return array_map(static fn (Posting $posting): string => $posting->kind->value.':'.$posting->days->toStored(), $postings);
}

it('AC-53 row 1, submit: writes a hold of minus the days, and nothing for a type without a balance', function () {
    $three = LeaveDays::ofHalves(6);

    expect(leaveTrNames(Transitions::submit(LEAVE_TR_REQUEST, $three, true)))->toBe(['hold:-3.0000'])
        ->and(Transitions::submit(LEAVE_TR_REQUEST, $three, false))->toBe([]);

    $ledger = leaveTrAppend([['kind' => LedgerKind::Entitlement, 'halves' => 40]], Transitions::submit(LEAVE_TR_REQUEST, $three, true));

    // pending rises by 3 and available falls by 3.
    expect(leaveTrFigures($ledger))->toBe([40, 0, 0, 6, 34]);
});

it('AC-53 row 2, approve: takes the days and releases the hold, so available does not move', function () {
    $three = LeaveDays::ofHalves(6);
    $ledger = leaveTrAppend([['kind' => LedgerKind::Entitlement, 'halves' => 40]], Transitions::submit(LEAVE_TR_REQUEST, $three, true));
    $before = leaveTrFigures($ledger);

    $approval = Transitions::approve(LEAVE_TR_REQUEST, $three, leaveTrKinds($ledger), true);
    $after = leaveTrFigures(leaveTrAppend($ledger, $approval));

    expect(leaveTrNames($approval))->toBe(['take:-3.0000', 'release:3.0000'])
        // entitled 20, adjusted 0, taken 3, pending 0, available 17: pending 3 became taken 3.
        ->and($after)->toBe([40, 0, 6, 0, 34])
        ->and($after[4])->toBe($before[4]);
});

it('AC-53 row 3, reject: releases the hold, returning the days', function () {
    $three = LeaveDays::ofHalves(6);
    $ledger = leaveTrAppend([['kind' => LedgerKind::Entitlement, 'halves' => 40]], Transitions::submit(LEAVE_TR_REQUEST, $three, true));

    $rejection = Transitions::returnHold(LEAVE_TR_REQUEST, $three, leaveTrKinds($ledger), true);

    expect(leaveTrNames($rejection))->toBe(['release:3.0000'])
        ->and(leaveTrFigures(leaveTrAppend($ledger, $rejection)))->toBe([40, 0, 0, 0, 40]);
});

it('AC-53 row 4, cancel while pending: the same release as a rejection', function () {
    $half = LeaveDays::ofHalves(1);
    $ledger = leaveTrAppend([['kind' => LedgerKind::Entitlement, 'halves' => 4]], Transitions::submit(LEAVE_TR_REQUEST, $half, true));

    expect(leaveTrNames(Transitions::returnHold(LEAVE_TR_REQUEST, $half, leaveTrKinds($ledger), true)))->toBe(['release:0.5000'])
        ->and(leaveTrFigures(leaveTrAppend($ledger, Transitions::returnHold(LEAVE_TR_REQUEST, $half, leaveTrKinds($ledger), true))))->toBe([4, 0, 0, 0, 4]);
});

it('AC-53 row 5, cancel or revoke while approved: restores the days', function () {
    $three = LeaveDays::ofHalves(6);
    $ledger = leaveTrAppend([['kind' => LedgerKind::Entitlement, 'halves' => 40]], Transitions::submit(LEAVE_TR_REQUEST, $three, true));
    $ledger = leaveTrAppend($ledger, Transitions::approve(LEAVE_TR_REQUEST, $three, leaveTrKinds($ledger), true));

    $restore = Transitions::restore(LEAVE_TR_REQUEST, $three, leaveTrKinds($ledger), true);

    expect(leaveTrNames($restore))->toBe(['restore:3.0000'])
        ->and(leaveTrFigures(leaveTrAppend($ledger, $restore)))->toBe([40, 0, 0, 0, 40]);
});

it('round trips: submit then reject, and submit, approve, revoke, each return to the starting figures', function () {
    $start = [['kind' => LedgerKind::Entitlement, 'halves' => 40], ['kind' => LedgerKind::Adjustment, 'halves' => -3]];
    $days = LeaveDays::ofHalves(7);

    $rejected = leaveTrAppend($start, Transitions::submit(LEAVE_TR_REQUEST, $days, true));
    $rejected = leaveTrAppend($rejected, Transitions::returnHold(LEAVE_TR_REQUEST, $days, leaveTrKinds($rejected), true));

    $revoked = leaveTrAppend($start, Transitions::submit(LEAVE_TR_REQUEST, $days, true));
    $revoked = leaveTrAppend($revoked, Transitions::approve(LEAVE_TR_REQUEST, $days, leaveTrKinds($revoked), true));
    $revoked = leaveTrAppend($revoked, Transitions::restore(LEAVE_TR_REQUEST, $days, leaveTrKinds($revoked), true));

    expect(leaveTrFigures($rejected))->toBe(leaveTrFigures($start))
        ->and(leaveTrFigures($revoked))->toBe(leaveTrFigures($start))
        ->and(leaveTrFigures($start))->toBe([40, -3, 0, 0, 37]);
});

it('writes nothing, at any step, for a type without a balance (AC-39)', function () {
    $days = LeaveDays::ofHalves(4);

    expect(Transitions::submit(LEAVE_TR_REQUEST, $days, false))->toBe([])
        ->and(Transitions::approve(LEAVE_TR_REQUEST, $days, [], false))->toBe([])
        ->and(Transitions::returnHold(LEAVE_TR_REQUEST, $days, [], false))->toBe([])
        ->and(Transitions::restore(LEAVE_TR_REQUEST, $days, [], false))->toBe([]);
});

it('reverses exactly the days it is given, never a recount', function () {
    // A request of 2 days: whatever the type or the roster says now, the reverse is the stored 2.
    $stored = LeaveDays::ofHalves(4);
    $kinds = [LedgerKind::Hold, LedgerKind::Take, LedgerKind::Release];

    expect(leaveTrNames(Transitions::restore(LEAVE_TR_REQUEST, $stored, $kinds, true)))->toBe(['restore:2.0000'])
        ->and(leaveTrNames(Transitions::restore(LEAVE_TR_REQUEST, LeaveDays::ofHalves(1), $kinds, true)))->toBe(['restore:0.5000']);
});

it('refuses, as a defect, a step taken twice and a ledger that disagrees with its type', function () {
    $days = LeaveDays::ofHalves(4);
    $held = [LedgerKind::Hold];
    $approved = [LedgerKind::Hold, LedgerKind::Take, LedgerKind::Release];
    $restored = [LedgerKind::Hold, LedgerKind::Take, LedgerKind::Release, LedgerKind::Restore];
    $returned = [LedgerKind::Hold, LedgerKind::Release];

    $defects = [
        'approve twice' => fn () => Transitions::approve(LEAVE_TR_REQUEST, $days, $approved, true),
        'approve after a return' => fn () => Transitions::approve(LEAVE_TR_REQUEST, $days, $returned, true),
        'return twice' => fn () => Transitions::returnHold(LEAVE_TR_REQUEST, $days, $returned, true),
        'return after approval' => fn () => Transitions::returnHold(LEAVE_TR_REQUEST, $days, $approved, true),
        'restore twice' => fn () => Transitions::restore(LEAVE_TR_REQUEST, $days, $restored, true),
        'restore without a taking' => fn () => Transitions::restore(LEAVE_TR_REQUEST, $days, $held, true),
        'a hold on a type without a balance' => fn () => Transitions::approve(LEAVE_TR_REQUEST, $days, $held, false),
        'no hold on a type with a balance' => fn () => Transitions::returnHold(LEAVE_TR_REQUEST, $days, [], true),
        'restore, no hold, type with a balance' => fn () => Transitions::restore(LEAVE_TR_REQUEST, $days, [], true),
    ];

    foreach ($defects as $name => $call) {
        $outcome = 'ok';

        try {
            $call();
        } catch (LogicException) {
            $outcome = 'defect';
        }

        expect([$name => $outcome])->toBe([$name => 'defect']);
    }

    // Controls: the step that has not been taken yet is fine.
    expect(Transitions::approve(LEAVE_TR_REQUEST, $days, $held, true))->toHaveCount(2)
        ->and(Transitions::returnHold(LEAVE_TR_REQUEST, $days, $held, true))->toHaveCount(1)
        ->and(Transitions::restore(LEAVE_TR_REQUEST, $days, $approved, true))->toHaveCount(1);
});

it('attaches the request id to every posting it writes, and no note', function () {
    $days = LeaveDays::ofHalves(2);
    $held = [LedgerKind::Hold];

    foreach ([
        Transitions::submit(LEAVE_TR_REQUEST, $days, true),
        Transitions::approve(LEAVE_TR_REQUEST, $days, $held, true),
        Transitions::returnHold(LEAVE_TR_REQUEST, $days, $held, true),
        Transitions::restore(LEAVE_TR_REQUEST, $days, [LedgerKind::Hold, LedgerKind::Take, LedgerKind::Release], true),
    ] as $postings) {
        expect($postings)->not->toBe([]);

        foreach ($postings as $posting) {
            expect($posting->requestId)->toBe(LEAVE_TR_REQUEST)
                ->and($posting->note)->toBeNull();
        }
    }
});
