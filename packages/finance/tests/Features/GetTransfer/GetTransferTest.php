<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetTransfer;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetTransfer\GetTransfer;
use Flexipos\Finance\Features\GetTransfer\GetTransferHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step E3 - GetTransfer (AC-67, AC-70)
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

function gtrGet(?string $actor, mixed $id): TransferView
{
    return app(GetTransferHandler::class)->handle(new GetTransfer($id, $actor));
}

/**
 * A posted transfer of 30.5 from a funded till to a bank account.
 *
 * @return array{w: array<string, mixed>, id: string, till: string, bank: string, viewer: string}
 */
function gtrWorld(): array
{
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $id = strtoupper((string) Str::ulid());

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $id, 'from_financial_account_id' => $till, 'to_financial_account_id' => $bank,
        'amount' => '30.5', 'transfer_date' => '2026-03-15', 'reference' => 'R-1', 'description' => 'Bank it',
    ], $w['actor']));

    return ['w' => $w, 'id' => $id, 'till' => $till, 'bank' => $bank, 'viewer' => FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW)];
}

it('returns the transfer with both movements signed, and the entry id and number (AC-67)', function () {
    $x = gtrWorld();

    $view = gtrGet($x['viewer'], strtolower($x['id']));
    $legs = FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $x['id'])->pluck('id', 'type')->all();
    $entry = (array) FinanceSeed::connection()->table('journal_entries')->where('source_id', $x['id'])->first();

    expect($view->transferId)->toBe($x['id'])
        ->and($view->transferDate)->toBe('2026-03-15')
        ->and($view->fromFinancialAccountId)->toBe($x['till'])
        ->and($view->toFinancialAccountId)->toBe($x['bank'])
        ->and($view->amount)->toBe('30.5000')
        ->and($view->outAmount)->toBe('-30.5000')
        ->and($view->inAmount)->toBe('30.5000')
        ->and($view->reference)->toBe('R-1')
        ->and($view->description)->toBe('Bank it')
        ->and($view->status)->toBe(TransferStatus::Posted)
        ->and($view->journalEntryId)->toBe($entry['id'])
        ->and($view->journalEntryNumber)->toBe('JE-000001')
        ->and($view->outMovementId)->toBe($legs['transfer_out'])
        ->and($view->inMovementId)->toBe($legs['transfer_in'])
        ->and($view->reversalEntryId)->toBeNull()
        ->and($view->replayed)->toBeFalse();
});

it('shows a reversed transfer with its reversal record and the reversal entry number (AC-67)', function () {
    $x = gtrWorld();
    $reverser = FinanceSeed::actor('reverser', FinancePermissions::CASH_REVERSE);

    app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $x['id'], 'reversal_date' => '2026-03-20', 'reason' => 'Wrong account'], $reverser));

    $view = gtrGet($x['viewer'], $x['id']);
    $reversal = (array) FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $view->journalEntryId)->first();

    expect($view->status)->toBe(TransferStatus::Reversed)
        ->and($view->reversalEntryId)->toBe($reversal['id'])
        ->and($view->reversalEntryNumber)->toBe($reversal['number'])
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('Wrong account')
        ->and($view->reversedBy)->toBe($reverser)
        ->and($view->outAmount)->toBe('-30.5000')
        ->and($view->inAmount)->toBe('30.5000');
});

it('refuses an unknown transfer and a malformed id (AC-67)', function () {
    $x = gtrWorld();

    expect(FinanceRefusals::expect(FinanceRefusal::TransferNotFound, fn () => gtrGet($x['viewer'], strtoupper((string) Str::ulid())))->field)->toBe('transfer_id');
    FinanceRefusals::expect(FinanceRefusal::InvalidTransferId, fn () => gtrGet($x['viewer'], 'nope'));
    FinanceRefusals::expect(FinanceRefusal::InvalidTransferId, fn () => gtrGet($x['viewer'], null));
});

it('needs finance.cash.view and nothing else grants it (AC-67, AC-70)', function () {
    $x = gtrWorld();
    $others = FinanceSeed::actor('others', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE, FinancePermissions::JOURNAL_VIEW);

    foreach ([$others, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => gtrGet($actor, $x['id']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_entries'))->toBe([]);
    }
});
