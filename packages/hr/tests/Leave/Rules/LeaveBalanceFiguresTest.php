<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Leave\Rules\BalanceFigures;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use LogicException;

/*
|--------------------------------------------------------------------------
| BalanceFigures: the five figures of a balance from its ledger entries, and
| Posting: the invariants of an entry (T-044 plan step 6; AC-20, D-6, D-7)
|--------------------------------------------------------------------------
|
| Pure. Figures from every kind alone and mixed; `available = entitled +
| adjusted - taken - pending` on every row; the figures never depend on the
| order of the entries.
*/

/**
 * @param  list<array{LedgerKind, int}>  $entries  kind and signed halves
 * @return list<array{kind: LedgerKind, halves: int}>
 */
function leaveBfEntries(array $entries): array
{
    return array_map(static fn (array $entry): array => ['kind' => $entry[0], 'halves' => $entry[1]], $entries);
}

/**
 * @return array<string, string>
 */
function leaveBfColumns(BalanceFigures $figures): array
{
    return $figures->toColumns();
}

it('is all zero for a triple with no entry', function () {
    expect(leaveBfColumns(BalanceFigures::none()))->toBe([
        'entitled' => '0.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000', 'available' => '0.0000',
    ])->and(leaveBfColumns(BalanceFigures::fromEntries([])))->toBe(leaveBfColumns(BalanceFigures::none()));
});

it('derives each figure from its own kinds, one kind at a time', function () {
    // [name, kind, signed halves, entitled, adjusted, taken, pending, available] in halves.
    $rows = [
        ['entitlement 10', LedgerKind::Entitlement, 20, 20, 0, 0, 0, 20],
        ['adjustment +1', LedgerKind::Adjustment, 2, 0, 2, 0, 0, 2],
        ['adjustment -1.5', LedgerKind::Adjustment, -3, 0, -3, 0, 0, -3],
        ['hold 3', LedgerKind::Hold, -6, 0, 0, 0, 6, -6],
        ['release 3', LedgerKind::Release, 6, 0, 0, 0, -6, 6],
        ['take 3', LedgerKind::Take, -6, 0, 0, 6, 0, -6],
        ['restore 3', LedgerKind::Restore, 6, 0, 0, -6, 0, 6],
    ];

    foreach ($rows as [$name, $kind, $halves, $entitled, $adjusted, $taken, $pending, $available]) {
        $figures = BalanceFigures::fromEntries(leaveBfEntries([[$kind, $halves]]));

        expect([$name => [$figures->entitled->halves, $figures->adjusted->halves, $figures->taken->halves, $figures->pending->halves, $figures->available->halves]])
            ->toBe([$name => [$entitled, $adjusted, $taken, $pending, $available]]);
    }
});

it('derives the figures of a mixed ledger, and available is entitled plus adjusted minus taken minus pending on every row', function () {
    $datasets = [
        'entitled only' => [[LedgerKind::Entitlement, 40]],
        'entitled and held' => [[LedgerKind::Entitlement, 40], [LedgerKind::Hold, -10]],
        'held then approved' => [[LedgerKind::Entitlement, 40], [LedgerKind::Hold, -10], [LedgerKind::Take, -10], [LedgerKind::Release, 10]],
        'approved then revoked' => [
            [LedgerKind::Entitlement, 40], [LedgerKind::Hold, -10], [LedgerKind::Take, -10], [LedgerKind::Release, 10], [LedgerKind::Restore, 10],
        ],
        'held then rejected' => [[LedgerKind::Entitlement, 40], [LedgerKind::Hold, -10], [LedgerKind::Release, 10]],
        'adjusted both ways' => [[LedgerKind::Entitlement, 40], [LedgerKind::Adjustment, 4], [LedgerKind::Adjustment, -6]],
        'overdrawn' => [[LedgerKind::Entitlement, 10], [LedgerKind::Hold, -11]],
        'two requests' => [
            [LedgerKind::Entitlement, 40], [LedgerKind::Hold, -6], [LedgerKind::Hold, -4], [LedgerKind::Take, -6], [LedgerKind::Release, 6],
        ],
    ];

    $rowsExamined = 0;

    foreach ($datasets as $name => $entries) {
        $figures = BalanceFigures::fromEntries(leaveBfEntries($entries));
        $identity = $figures->entitled->halves + $figures->adjusted->halves - $figures->taken->halves - $figures->pending->halves;

        expect([$name => $figures->available->halves])->toBe([$name => $identity]);

        // The order of the entries never matters.
        expect(BalanceFigures::fromEntries(leaveBfEntries(array_reverse($entries)))->equals($figures))->toBeTrue();

        $rowsExamined++;
    }

    expect($rowsExamined)->toBe(8);
});

it('gives the worked example: 20 granted, 3 held, approved, then revoked', function () {
    $ledger = [[LedgerKind::Entitlement, 40]];
    $afterGrant = BalanceFigures::fromEntries(leaveBfEntries($ledger));

    $ledger[] = [LedgerKind::Hold, -6];
    $held = BalanceFigures::fromEntries(leaveBfEntries($ledger));

    array_push($ledger, [LedgerKind::Take, -6], [LedgerKind::Release, 6]);
    $approved = BalanceFigures::fromEntries(leaveBfEntries($ledger));

    $ledger[] = [LedgerKind::Restore, 6];
    $revoked = BalanceFigures::fromEntries(leaveBfEntries($ledger));

    expect(leaveBfColumns($afterGrant))->toBe(['entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000', 'available' => '20.0000'])
        ->and(leaveBfColumns($held))->toBe(['entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '3.0000', 'available' => '17.0000'])
        ->and(leaveBfColumns($approved))->toBe(['entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '3.0000', 'pending' => '0.0000', 'available' => '17.0000'])
        ->and(leaveBfColumns($revoked))->toBe(['entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000', 'available' => '20.0000']);
});

it('compares figures by their stored columns', function () {
    $a = BalanceFigures::fromEntries(leaveBfEntries([[LedgerKind::Entitlement, 4]]));
    $b = BalanceFigures::fromEntries(leaveBfEntries([[LedgerKind::Entitlement, 2], [LedgerKind::Entitlement, 2]]));
    $c = BalanceFigures::fromEntries(leaveBfEntries([[LedgerKind::Entitlement, 5]]));

    expect($a->equals($b))->toBeTrue()->and($a->equals($c))->toBeFalse();
});

it('holds the invariants of a posting: sign by kind, never zero, a request exactly where the kind belongs to one', function () {
    $two = LeaveDays::ofHalves(2);
    $request = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    // Good ones.
    foreach ([
        [LedgerKind::Hold, $two->negate(), $request, null],
        [LedgerKind::Take, $two->negate(), $request, null],
        [LedgerKind::Release, $two, $request, null],
        [LedgerKind::Restore, $two, $request, null],
        [LedgerKind::Entitlement, $two, null, null],
        [LedgerKind::Adjustment, $two, null, 'a note'],
        [LedgerKind::Adjustment, $two->negate(), null, 'a note'],
    ] as $args) {
        expect(new Posting(...$args))->toBeInstanceOf(Posting::class);
    }

    // Bad ones, each differing from a good one in one way.
    foreach ([
        'hold positive' => [LedgerKind::Hold, $two, $request, null],
        'take positive' => [LedgerKind::Take, $two, $request, null],
        'release negative' => [LedgerKind::Release, $two->negate(), $request, null],
        'restore negative' => [LedgerKind::Restore, $two->negate(), $request, null],
        'entitlement negative' => [LedgerKind::Entitlement, $two->negate(), null, null],
        'zero' => [LedgerKind::Adjustment, LeaveDays::zero(), null, 'a note'],
        'hold without a request' => [LedgerKind::Hold, $two->negate(), null, null],
        'entitlement with a request' => [LedgerKind::Entitlement, $two, $request, null],
        'adjustment with a request' => [LedgerKind::Adjustment, $two, $request, 'a note'],
        'note on a hold' => [LedgerKind::Hold, $two->negate(), $request, 'a note'],
        'note on an entitlement' => [LedgerKind::Entitlement, $two, null, 'a note'],
    ] as $name => $args) {
        $outcome = 'built';

        try {
            new Posting(...$args);
        } catch (LogicException) {
            $outcome = 'refused';
        }

        expect([$name => $outcome])->toBe([$name => 'refused']);
    }
});
