<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ListBankTransactions;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsResult;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\BankTransactionSeed;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-043 plan step E1 - ListBankTransactions (AC-52, AC-53, AC-54)
|--------------------------------------------------------------------------
|
| One account's statement: transfer legs and bank transactions together, each
| signed, newest first, cancelled ones included, paged. The rows are written
| raw with fixed ids so the order is deterministic. `cashWorld()` is called once
| per test.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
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
function lbtList(?string $actor, mixed $account, array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null): ListBankTransactionsResult
{
    return app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($account, $filters, $size, $afterDate, $afterId, $actor));
}

/**
 * Five movements on the bank account on four dates, one of them a transfer leg and one cancelled, and one on the till.
 *
 * @return array{w: array<string, mixed>, bank: string, till: string, viewer: string, ids: array<string, string>}
 */
function lbtWorld(): array
{
    $w = cashWorld();
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $period = $w['periods'][3];

    $ids = [
        'a' => BankTransactionSeed::movement($period, $bank, $w['equity'], 'deposit', '10.0000', '2026-03-10', ['id' => '01HZ00000000000000000000A1'])['id'],
        'b' => BankTransactionSeed::movement($period, $bank, $w['equity'], 'withdrawal', '-4.0000', '2026-03-15', ['id' => '01HZ00000000000000000000B1'])['id'],
        'c' => BankTransactionSeed::movement($period, $bank, $w['sales'], 'interest', '0.5000', '2026-03-15', ['id' => '01HZ00000000000000000000C1', 'status' => 'cancelled'])['id'],
        'd' => BankTransactionSeed::movement($period, $bank, $w['equity'], 'bank_charge', '-1.0000', '2026-03-20', ['id' => '01HZ00000000000000000000D1', 'status' => 'cleared', 'reference' => 'FEE'])['id'],
    ];

    $entry = CashSeed::entry($period, '2026-03-12', [[$w['bank'], '2.0000', '0.0000'], [$w['cash'], '0.0000', '2.0000']]);
    $ids['leg'] = CashSeed::leg($bank, [
        'id' => '01HZ00000000000000000000E1', 'type' => 'transfer_in', 'amount' => '2.0000', 'transaction_date' => '2026-03-12',
        'transfer_id' => strtoupper((string) Str::ulid()), 'contra_financial_account_id' => $till, 'journal_entry_id' => $entry,
    ]);
    $ids['till'] = BankTransactionSeed::movement($period, $till, $w['equity'], 'cash_in', '3.0000', '2026-03-15', ['id' => '01HZ00000000000000000000F1'])['id'];

    return ['w' => $w, 'bank' => $bank, 'till' => $till, 'viewer' => FinanceSeed::actor('lbt-viewer', FinancePermissions::CASH_VIEW), 'ids' => $ids];
}

/**
 * @return list<string>
 */
function lbtIds(ListBankTransactionsResult $result): array
{
    return array_map(static fn ($row): string => $row->bankTransactionId, $result->rows);
}

it('lists one account\'s movements, transfer legs and transactions together, each signed, newest first by date then id, cancelled included (AC-52, AC-53)', function () {
    $x = lbtWorld();

    $result = lbtList($x['viewer'], $x['bank']);

    expect(lbtIds($result))->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b'], $x['ids']['leg'], $x['ids']['a']])
        ->and(array_map(static fn ($row): string => $row->amount, $result->rows))->toBe(['-1.0000', '0.5000', '-4.0000', '2.0000', '10.0000'])
        ->and(array_map(static fn ($row): string => $row->status, $result->rows))->toBe(['cleared', 'cancelled', 'pending', 'pending', 'pending'])
        ->and($result->rows[3]->transferId)->not->toBeNull()
        ->and($result->rows[0]->transferId)->toBeNull()
        ->and($result->nextAfterTransactionDate)->toBeNull()
        ->and($result->nextAfterBankTransactionId)->toBeNull()
        ->and($result->rows[0]->toArray())->toBe([
            'bank_transaction_id' => $x['ids']['d'], 'type' => 'bank_charge', 'amount' => '-1.0000', 'transaction_date' => '2026-03-20', 'reference' => 'FEE',
            'status' => 'cleared', 'journal_entry_id' => $result->rows[0]->journalEntryId, 'transfer_id' => null,
        ])
        ->and(lbtIds(lbtList($x['viewer'], $x['till'])))->toBe([$x['ids']['till']]);
});

it('carries no running balance, no total, no counter account and no bank detail on a row (AC-52, AC-53)', function () {
    $x = lbtWorld();

    $keys = array_keys(lbtList($x['viewer'], $x['bank'])->rows[0]->toArray());

    expect($keys)->toBe(['bank_transaction_id', 'type', 'amount', 'transaction_date', 'reference', 'status', 'journal_entry_id', 'transfer_id']);
});

it('filters by from and to inclusively, by type and by status, and combines them (AC-52)', function () {
    $x = lbtWorld();
    $at = static fn (array $filters): array => lbtIds(lbtList($x['viewer'], $x['bank'], $filters));

    expect($at(['from' => '2026-03-15']))->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b']])
        ->and($at(['to' => '2026-03-12']))->toBe([$x['ids']['leg'], $x['ids']['a']])
        ->and($at(['from' => '2026-03-12', 'to' => '2026-03-15']))->toBe([$x['ids']['c'], $x['ids']['b'], $x['ids']['leg']])
        ->and($at(['from' => '2026-04-01']))->toBe([])
        ->and($at(['from' => '2026-03-20', 'to' => '2026-03-10']))->toBe([])
        ->and($at(['type' => 'transfer_in']))->toBe([$x['ids']['leg']])
        ->and($at(['type' => 'deposit']))->toBe([$x['ids']['a']])
        ->and($at(['status' => 'cancelled']))->toBe([$x['ids']['c']])
        ->and($at(['status' => 'cleared']))->toBe([$x['ids']['d']])
        ->and($at(['status' => 'pending']))->toBe([$x['ids']['b'], $x['ids']['leg'], $x['ids']['a']])
        ->and($at(['type' => 'withdrawal', 'status' => 'pending', 'from' => '2026-03-01']))->toBe([$x['ids']['b']]);
});

it('shows an expense payment movement in the account\'s page and filters it by type, cancelled included (T-046 AC-46)', function () {
    $x = lbtWorld();
    $expense = FinanceSeed::account('6100', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']);
    $paid = ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $expense, strtoupper(AccessSeed::branch()), $x['w']['actor'], [
        'movement' => ['id' => '01HZ00000000000000000000G1', 'reference' => 'BILL-9'], 'date' => '2026-03-16', 'amount' => '25.0000',
    ]);
    $at = static fn (array $filters): array => lbtIds(lbtList($x['viewer'], $x['bank'], $filters));
    $row = array_values(array_filter(lbtList($x['viewer'], $x['bank'])->rows, static fn ($candidate): bool => $candidate->bankTransactionId === $paid['movement']))[0] ?? null;

    expect($at(['type' => 'expense_payment']))->toBe([$paid['movement']])
        ->and($at([]))->toContain($paid['movement'])
        ->and($row?->toArray())->toBe([
            'bank_transaction_id' => $paid['movement'], 'type' => 'expense_payment', 'amount' => '-25.0000', 'transaction_date' => '2026-03-16', 'reference' => 'BILL-9',
            'status' => 'pending', 'journal_entry_id' => $paid['entry'], 'transfer_id' => null,
        ]);

    FinanceSeed::connection()->table('bank_transactions')->where('id', $paid['movement'])->update(['status' => 'cancelled']);

    expect($at(['type' => 'expense_payment', 'status' => 'cancelled']))->toBe([$paid['movement']])
        ->and($at(['type' => 'expense_payment', 'status' => 'pending']))->toBe([])
        ->and($at(['type' => 'withdrawal']))->toBe([$x['ids']['b']]);
});

it('accepts every one of the stored types as a filter and refuses a mis-cased, padded or unknown one as invalid_transaction_type (AC-52)', function () {
    $x = lbtWorld();

    foreach (BankTransactionType::cases() as $type) {
        expect(lbtList($x['viewer'], $x['bank'], ['type' => $type->value]))->toBeInstanceOf(ListBankTransactionsResult::class);
    }

    foreach (['Deposit', 'DEPOSIT', 'deposit ', 'cheque', '', null, 5, ['deposit']] as $bad) {
        $refused = FinanceRefusals::expect(FinanceRefusal::InvalidTransactionType, fn () => lbtList($x['viewer'], $x['bank'], ['type' => $bad]));

        expect($refused->field)->toBe('type');
    }
});

it('accepts the four stored statuses and refuses bounced, a mis-cased and a non-string status as validation (AC-52)', function () {
    $x = lbtWorld();

    foreach (['pending', 'cleared', 'reconciled', 'cancelled'] as $status) {
        expect(lbtList($x['viewer'], $x['bank'], ['status' => $status]))->toBeInstanceOf(ListBankTransactionsResult::class);
    }

    foreach (['bounced', 'Pending', 'pending ', '', null, 1] as $bad) {
        $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => lbtList($x['viewer'], $x['bank'], ['status' => $bad]));

        expect($refused->field)->toBe('status');
    }
});

it('refuses a bad date filter as invalid_date and an unknown filter key as validation (AC-52)', function () {
    $x = lbtWorld();

    foreach (['from', 'to'] as $bound) {
        foreach (['2026-02-30', '2026-1-1', '', null, 20260315, "2026-03-15\n"] as $bad) {
            $refused = FinanceRefusals::expect(FinanceRefusal::InvalidDate, fn () => lbtList($x['viewer'], $x['bank'], [$bound => $bad]));

            expect($refused->field)->toBe($bound);
        }
    }

    $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => lbtList($x['viewer'], $x['bank'], ['financial_account_id' => 'x', 'q' => 'y']));

    expect($refused->context)->toBe(['fields' => ['financial_account_id', 'q']]);
});

it('refuses page sizes of 0, 201, a numeric string, a float and a negative as page_size_invalid, and defaults to 50 (AC-52)', function () {
    $x = lbtWorld();

    foreach ([0, 201, '50', 5.0, -1, true, []] as $bad) {
        FinanceRefusals::expect(FinanceRefusal::PageSizeInvalid, fn () => lbtList($x['viewer'], $x['bank'], [], $bad));
    }

    expect(lbtList($x['viewer'], $x['bank'], [], 200)->rows)->toHaveCount(5)
        ->and(lbtList($x['viewer'], $x['bank'], [], 1)->rows)->toHaveCount(1)
        ->and(lbtList($x['viewer'], $x['bank'])->rows)->toHaveCount(5);

    // The default is 50: with 51 movements a default page holds 50 and says there is more.
    $many = CashSeed::financialAccount(FinanceSeed::account('1030', ['subtype' => 'bank']), ['code' => 'MANY', 'type' => 'bank']);

    foreach (range(1, 51) as $n) {
        CashSeed::leg($many, ['type' => 'deposit', 'amount' => '1.0000', 'journal_entry_id' => null, 'transaction_date' => '2026-03-15']);
    }

    $page = lbtList($x['viewer'], $many);

    expect($page->rows)->toHaveCount(50)->and($page->nextAfterBankTransactionId)->not->toBeNull();
});

it('pages by keyset over five rows at size two, never repeating or skipping one, and hands back the cursor only while there is more (AC-52)', function () {
    $x = lbtWorld();
    $seen = [];
    $afterDate = null;
    $afterId = null;
    $pages = 0;

    do {
        $page = lbtList($x['viewer'], $x['bank'], [], 2, $afterDate, $afterId);
        $seen = array_merge($seen, lbtIds($page));
        $afterDate = $page->nextAfterTransactionDate;
        $afterId = $page->nextAfterBankTransactionId;
        $pages++;

        expect(($afterDate === null) === ($afterId === null))->toBeTrue();
    } while ($afterDate !== null && $pages < 5);

    expect($seen)->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b'], $x['ids']['leg'], $x['ids']['a']])
        ->and($pages)->toBe(3);
});

it('refuses a partial or malformed cursor as cursor_invalid (AC-52)', function () {
    $x = lbtWorld();

    foreach ([['2026-03-15', null], [null, $x['ids']['b']], ['2026-02-30', $x['ids']['b']], ['2026-03-15', 'nope'], ['2026-03-15', 5]] as [$date, $id]) {
        $refused = FinanceRefusals::expect(FinanceRefusal::CursorInvalid, fn () => lbtList($x['viewer'], $x['bank'], [], 2, $date, $id));

        expect($refused->field)->toBe('cursor');
    }
});

it('refuses an unknown account as financial_account_not_found and a malformed id as validation, and still lists a soft-deleted account (AC-52)', function () {
    $x = lbtWorld();

    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => lbtList($x['viewer'], strtoupper((string) Str::ulid())));

    foreach ([null, '', 'nope', 5] as $bad) {
        $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => lbtList($x['viewer'], $bad));

        expect($refused->field)->toBe('financial_account_id');
    }

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['deleted_at' => FinanceSeed::NOW]);

    expect(lbtIds(lbtList($x['viewer'], $x['bank'])))->toHaveCount(5);
});

it('reads one page in one statement of bank_transactions and reads no journal line, begins no transaction and writes nothing (AC-53, AC-54)', function () {
    $x = lbtWorld();
    $state = cashState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => lbtList($x['viewer'], $x['bank'], [], 2));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_lines'))->toBe([])
        ->and(cashStatementsOn($before, 'journal_entries'))->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);
});

it('refuses a caller without finance.cash.view before it validates or reads anything (AC-51)', function () {
    $x = lbtWorld();
    $poster = FinanceSeed::actor('lbt-other', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_MANAGE);

    foreach ([$poster, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => lbtList($actor, 'not even an id', ['junk' => 1], 0));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }
});
