<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-042 - lock order in both directions, and the compare-and-set on its own
|--------------------------------------------------------------------------
|
| The developers' reversal test moves money from the older account to the newer
| one only, so a handler that locked in request order (and not ascending)
| behaves the same as the correct one: QA's mutation run left that survivor
| alive. Here the transfer goes both ways and the order of the lock statements
| is read back from the recorded bindings (AC-57). The writer's two guards are
| exercised directly, because the handler's own checks stand in front of them.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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
 * The lock statements of a transaction in order: the table and the first binding of each.
 *
 * @param  list<string>  $after
 * @param  list<list<mixed>>  $bindings
 * @return list<array{kind: string, id: mixed}>
 */
function qloKinds(array $after, array $bindings): array
{
    $kinds = [];

    foreach ($after as $index => $sql) {
        foreach (['accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'] as $table) {
            if (preg_match('/\bfrom\s+"'.$table.'"/i', $sql) === 1) {
                $kinds[] = ['kind' => $table, 'id' => $bindings[$index][0] ?? null];

                break;
            }
        }
    }

    return $kinds;
}

it('locks the two ledger accounts and the two financial accounts in ascending id order whichever way the money moves, on a post and on a reversal (AC-57)', function (bool $fromHigher) {
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [
        [$w['cash'], '100.0000', '0.0000'], [$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '200.0000'],
    ]);

    $low = CashSeed::financialAccount($w['cash'], ['code' => 'LOW']);
    $high = CashSeed::financialAccount($w['bank'], ['code' => 'HIGH', 'type' => 'bank']);
    $poster = FinanceSeed::actor('qlo-post', FinancePermissions::CASH_TRANSFER);
    $reverser = FinanceSeed::actor('qlo-rev', FinancePermissions::CASH_REVERSE);

    Assert::assertTrue($low < $high, 'The fixture needs the first account to carry the lower id.');
    Assert::assertTrue(strtoupper($w['cash']) < strtoupper($w['bank']), 'The fixture needs the first ledger account to carry the lower id.');

    [$from, $to] = $fromHigher ? [$high, $low] : [$low, $high];
    $body = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $from, 'to_financial_account_id' => $to, 'amount' => '10', 'transfer_date' => '2026-03-15'];

    [, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => app(PostTransferHandler::class)->handle(new PostTransfer($body, $poster)));

    Assert::assertNull($thrown);

    $kinds = qloKinds($after, $bindings);
    $head = array_slice($kinds, 0, 4);

    Assert::assertSame(['accounts', 'accounts', 'financial_accounts', 'financial_accounts'], array_column($head, 'kind'));
    Assert::assertTrue($head[0]['id'] < $head[1]['id'], 'post: ledger accounts');
    Assert::assertTrue($head[2]['id'] < $head[3]['id'], 'post: financial accounts');

    [, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => app(ReverseTransferHandler::class)->handle(new ReverseTransfer([
        'transfer_id' => $body['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake',
    ], $reverser)));

    Assert::assertNull($thrown);

    $head = array_slice(qloKinds($after, $bindings), 0, 6);

    Assert::assertSame(['accounts', 'accounts', 'financial_accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'], array_column($head, 'kind'));
    Assert::assertTrue($head[0]['id'] < $head[1]['id'], 'reverse: ledger accounts');
    Assert::assertTrue($head[2]['id'] < $head[3]['id'], 'reverse: financial accounts');
})->with([[false], [true]]);

it('flips only the legs that are neither cancelled nor reconciled, of this transfer only, and reports how many (AC-65, AC-66)', function () {
    $w = cashWorld();
    $a = CashSeed::financialAccount($w['cash'], ['code' => 'A']);
    $b = CashSeed::financialAccount($w['bank'], ['code' => 'B', 'type' => 'bank']);
    $writer = app(BankTransactionWriter::class);
    $reverser = FinanceSeed::actor('qlo-w', FinancePermissions::CASH_REVERSE);

    $mine = strtoupper((string) Str::ulid());
    $other = strtoupper((string) Str::ulid());
    $entry = CashSeed::entry($w['periods'][1], '2026-03-15', [[$w['cash'], '1.0000', '0.0000'], [$w['equity'], '0.0000', '1.0000']]);
    $reversal = CashSeed::entry($w['periods'][1], '2026-03-20', [[$w['cash'], '0.0000', '1.0000'], [$w['equity'], '1.0000', '0.0000']]);

    $legs = [
        'out' => CashSeed::leg($a, ['transfer_id' => $mine, 'type' => 'transfer_out', 'amount' => '-1.0000', 'status' => 'pending', 'journal_entry_id' => $entry]),
        'in' => CashSeed::leg($b, ['transfer_id' => $mine, 'type' => 'transfer_in', 'amount' => '1.0000', 'status' => 'reconciled', 'journal_entry_id' => $entry]),
        'otherOut' => CashSeed::leg($a, ['transfer_id' => $other, 'type' => 'transfer_out', 'amount' => '-2.0000', 'status' => 'pending', 'journal_entry_id' => $entry]),
        'otherIn' => CashSeed::leg($b, ['transfer_id' => $other, 'type' => 'transfer_in', 'amount' => '2.0000', 'status' => 'cancelled', 'journal_entry_id' => $entry, 'reversal_reason' => 'earlier', 'reversal_entry_id' => $reversal]),
    ];

    $row = static fn (string $id): array => (array) FinanceSeed::connection()->table('bank_transactions')->where('id', $id)->first();
    $reconciledBefore = $row($legs['in']);
    $cancelledBefore = $row($legs['otherIn']);

    // One pending leg and one reconciled: exactly one row changes, the reconciled one is untouched.
    Assert::assertSame(1, $writer->markTransferReversed($mine, $reversal, '2026-03-20', 'mistake', $reverser, '2026-11-10 10:00:00.000'));
    Assert::assertSame('cancelled', $row($legs['out'])['status']);
    Assert::assertSame('mistake', $row($legs['out'])['reversal_reason']);
    Assert::assertSame($reconciledBefore, $row($legs['in']));

    // Another transfer, one cancelled leg already carrying its own reversal record: that record is not overwritten.
    Assert::assertSame(1, $writer->markTransferReversed($other, $reversal, '2026-03-21', 'second', $reverser, '2026-11-10 10:00:00.000'));
    Assert::assertSame($cancelledBefore, $row($legs['otherIn']));
    Assert::assertSame('cancelled', $row($legs['otherOut'])['status']);

    // Everything is flipped or final now: nothing changes, and the count says so.
    Assert::assertSame(0, $writer->markTransferReversed($mine, $reversal, '2026-03-22', 'again', $reverser, '2026-11-10 10:00:00.000'));
    Assert::assertSame(0, $writer->markTransferReversed($other, $reversal, '2026-03-22', 'again', $reverser, '2026-11-10 10:00:00.000'));
    Assert::assertSame(0, $writer->markTransferReversed(strtoupper((string) Str::ulid()), $reversal, '2026-03-22', 'again', $reverser, '2026-11-10 10:00:00.000'));
});
