<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ListTransfers;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ListTransfers\ListTransfers;
use Flexipos\Finance\Features\ListTransfers\ListTransfersHandler;
use Flexipos\Finance\Features\ListTransfers\ListTransfersResult;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step E3 - ListTransfers (AC-68, AC-70)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<array-key, mixed>  $filters
 */
function ltrList(?string $actor, array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null): ListTransfersResult
{
    return app(ListTransfersHandler::class)->handle(new ListTransfers($filters, $size, $afterDate, $afterId, $actor));
}

/**
 * @return list<string>
 */
function ltrIds(ListTransfersResult $result): array
{
    return array_map(static fn (array $row): string => substr((string) $row['transfer_id'], -1), $result->rows);
}

/**
 * Six posted transfers with fixed ids that end in A to F: A on March 10th, B and C on the 15th, D on the 20th, E on April
 * 2nd (and reversed), and F from the bank to a petty cash box on March 12th.
 *
 * @return array{w: array<string, mixed>, till: string, bank: string, petty: string, viewer: string}
 */
function ltrWorld(): array
{
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '1000.0000', '0.0000'], [$w['equity'], '0.0000', '1000.0000']]);

    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $petty = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'PETTY', 'type' => 'petty_cash']);

    $post = fn (string $letter, string $date, string $from, string $to, string $amount) => app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => str_repeat('0', 25).$letter, 'from_financial_account_id' => $from, 'to_financial_account_id' => $to,
        'amount' => $amount, 'transfer_date' => $date, 'reference' => 'ref '.$letter,
    ], $w['actor']));

    $post('A', '2026-03-10', $till, $bank, '10');
    $post('B', '2026-03-15', $till, $bank, '20');
    $post('C', '2026-03-15', $till, $bank, '30');
    $post('D', '2026-03-20', $till, $bank, '40');
    $post('E', '2026-04-02', $till, $bank, '50');
    $post('F', '2026-03-12', $bank, $petty, '5');

    app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => str_repeat('0', 25).'E', 'reversal_date' => '2026-04-03', 'reason' => 'Mistake'], $w['actor']));

    return ['w' => $w, 'till' => $till, 'bank' => $bank, 'petty' => $petty, 'viewer' => FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW)];
}

it('orders by transfer date descending then transfer id descending, one summary row per transfer, with no movements (AC-68)', function () {
    $x = ltrWorld();

    $all = ltrList($x['viewer']);

    expect(ltrIds($all))->toBe(['E', 'D', 'C', 'B', 'F', 'A'])
        ->and(array_keys($all->rows[0]))->toBe([
            'transfer_id', 'transfer_date', 'from_financial_account_id', 'to_financial_account_id', 'amount', 'reference', 'description', 'status', 'journal_entry_id',
        ])
        ->and($all->rows[0])->toMatchArray(['transfer_id' => str_repeat('0', 25).'E', 'amount' => '50.0000', 'status' => 'reversed', 'from_financial_account_id' => $x['till'], 'to_financial_account_id' => $x['bank']])
        ->and($all->rows[5])->toMatchArray(['amount' => '10.0000', 'status' => 'posted', 'reference' => 'ref A', 'description' => null])
        ->and($all->nextAfterTransferDate)->toBeNull()
        ->and($all->nextAfterTransferId)->toBeNull();
});

it('pages by the keyset of date and id, across a tie on the date (AC-68)', function () {
    $x = ltrWorld();

    $first = ltrList($x['viewer'], [], 2);

    expect(ltrIds($first))->toBe(['E', 'D'])
        ->and($first->nextAfterTransferDate)->toBe('2026-03-20')
        ->and($first->nextAfterTransferId)->toBe(str_repeat('0', 25).'D');

    $second = ltrList($x['viewer'], [], 2, $first->nextAfterTransferDate, $first->nextAfterTransferId);
    $third = ltrList($x['viewer'], [], 2, $second->nextAfterTransferDate, $second->nextAfterTransferId);

    // C and B share a date: the page boundary falls between them.
    expect(ltrIds($second))->toBe(['C', 'B'])
        ->and($second->nextAfterTransferId)->toBe(str_repeat('0', 25).'B')
        ->and(ltrIds($third))->toBe(['F', 'A'])
        ->and($third->nextAfterTransferDate)->toBeNull();

    $split = ltrList($x['viewer'], [], 1, '2026-03-15', str_repeat('0', 25).'C');

    expect(ltrIds($split))->toBe(['B']);
});

it('filters by date inclusively, by status and by an account that is the source or the destination (AC-68)', function () {
    $x = ltrWorld();
    $actor = $x['viewer'];

    expect(ltrIds(ltrList($actor, ['from' => '2026-03-15', 'to' => '2026-03-20'])))->toBe(['D', 'C', 'B'])
        ->and(ltrIds(ltrList($actor, ['from' => '2026-03-20'])))->toBe(['E', 'D'])
        ->and(ltrIds(ltrList($actor, ['to' => '2026-03-10'])))->toBe(['A'])
        ->and(ltrIds(ltrList($actor, ['from' => '2026-03-21', 'to' => '2026-03-01'])))->toBe([])
        ->and(ltrIds(ltrList($actor, ['status' => 'reversed'])))->toBe(['E'])
        ->and(ltrIds(ltrList($actor, ['status' => 'posted'])))->toBe(['D', 'C', 'B', 'F', 'A'])
        ->and(ltrIds(ltrList($actor, ['financial_account_id' => $x['petty']])))->toBe(['F'])
        ->and(ltrIds(ltrList($actor, ['financial_account_id' => $x['bank']])))->toBe(['E', 'D', 'C', 'B', 'F', 'A'])
        ->and(ltrIds(ltrList($actor, ['financial_account_id' => strtolower($x['till']), 'status' => 'posted', 'from' => '2026-03-11'])))->toBe(['D', 'C', 'B']);
});

it('refuses an invalid filter value or key, a page size outside 1 to 200 and a bad cursor (AC-68)', function () {
    $x = ltrWorld();
    $actor = $x['viewer'];

    foreach ([['from' => '2026-02-30'], ['to' => '20260301'], ['status' => 'Posted'], ['status' => 'cancelled'], ['financial_account_id' => 'nope'], ['account' => 'x']] as $filters) {
        FinanceRefusals::expect(FinanceRefusal::Validation, fn () => ltrList($actor, $filters), json_encode($filters, JSON_THROW_ON_ERROR));
    }

    foreach ([0, 201, '50', 2.0] as $size) {
        FinanceRefusals::expect(FinanceRefusal::PageSizeInvalid, fn () => ltrList($actor, [], $size));
    }

    foreach ([['2026-03-15', null], [null, str_repeat('0', 25).'C'], ['2026-02-30', str_repeat('0', 25).'C'], ['2026-03-15', 'nope']] as [$date, $id]) {
        FinanceRefusals::expect(FinanceRefusal::CursorInvalid, fn () => ltrList($actor, [], null, $date, $id));
    }
});

it('needs finance.cash.view and nothing else grants it (AC-68, AC-70)', function () {
    $x = ltrWorld();
    $others = FinanceSeed::actor('others', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE, FinancePermissions::JOURNAL_VIEW);

    foreach ([$others, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => ltrList($actor, ['bogus' => 1], 0));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([]);
    }

    expect($x['till'])->not->toBe('');
});
