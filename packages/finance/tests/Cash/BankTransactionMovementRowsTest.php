<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Tests\Support\BankTransactionSeed;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The movement reads and the two bank transaction writer operations
| (T-043 plan step B1; AC-20 storage half, AC-52, AC-53, AC-60, AC-64)
|--------------------------------------------------------------------------
|
| A bank transaction is one `bank_transactions` row found by its id; a transfer
| leg is found by the same read. The page read serves one account's statement,
| transfer legs and transactions together. The writer is exercised directly,
| because a handler's own checks stand in front of it and would hide a missing
| guard (the T-042 W2 survivor lesson).
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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

function btmRows(): BankTransactionRows
{
    return app(BankTransactionRows::class);
}

function btmWriter(): BankTransactionWriter
{
    return app(BankTransactionWriter::class);
}

/**
 * A bank account and a till, a counter (equity) account, and five movements on
 * the bank account on four dates, plus one transfer leg on the same account and
 * one movement on the till.
 *
 * @return array{w: array<string, mixed>, bank: string, till: string, ids: array<string, string>}
 */
function btmWorld(): array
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

    $entry = CashSeed::entry($period, '2026-03-15', [[$w['bank'], '2.0000', '0.0000'], [$w['cash'], '0.0000', '2.0000']]);
    $transfer = strtoupper((string) Str::ulid());
    $ids['leg'] = CashSeed::leg($bank, [
        'id' => '01HZ00000000000000000000E1', 'type' => 'transfer_in', 'amount' => '2.0000', 'transaction_date' => '2026-03-12', 'transfer_id' => $transfer,
        'contra_financial_account_id' => $till, 'journal_entry_id' => $entry,
    ]);
    $ids['till'] = BankTransactionSeed::movement($period, $till, $w['equity'], 'cash_in', '3.0000', '2026-03-15', ['id' => '01HZ00000000000000000000F1'])['id'];

    return ['w' => $w, 'bank' => $bank, 'till' => $till, 'ids' => $ids];
}

/**
 * @param  list<object>  $rows
 * @return list<string>
 */
function btmIds(array $rows): array
{
    return array_map(static fn (object $row): string => (string) $row->id, $rows);
}

it('finds a bank transaction and a transfer leg by their ids, and nothing for an unknown one', function () {
    $x = btmWorld();

    $deposit = btmRows()->byIdUnlocked($x['ids']['a']);
    $leg = btmRows()->byIdUnlocked($x['ids']['leg']);

    Assert::assertSame('deposit', $deposit?->type);
    Assert::assertSame($x['bank'], $deposit->financial_account_id);
    Assert::assertSame('transfer_in', $leg?->type);
    Assert::assertNotNull($leg->transfer_id);
    Assert::assertNull(btmRows()->byIdUnlocked(strtoupper((string) Str::ulid())));
    Assert::assertSame($x['ids']['a'], btmRows()->byIdForUpdate($x['ids']['a'])?->id);
    Assert::assertSame($x['ids']['leg'], btmRows()->byIdForUpdate($x['ids']['leg'])?->id);
    Assert::assertNull(btmRows()->byIdForUpdate(strtoupper((string) Str::ulid())));
});

it('compiles byIdUnlocked without a lock and byIdForUpdate with one', function () {
    $x = btmWorld();

    $plain = cashCompiled(fn () => btmRows()->byIdUnlocked($x['ids']['a']));
    $forUpdate = cashCompiled(fn () => btmRows()->byIdForUpdate($x['ids']['a']));

    Assert::assertStringNotContainsString('for update', $plain[0] ?? '');
    Assert::assertStringNotContainsString('lock in share mode', $plain[0] ?? '');

    expect($plain)->toHaveCount(1)
        ->and($forUpdate)->toHaveCount(1)
        ->and($forUpdate[0])->toEndWith(' for update')
        ->and($forUpdate[0])->toContain('`bank_transactions`');
});

it('lists one account\'s movements only, transfer legs and cancelled rows included, newest first by date then id', function () {
    $x = btmWorld();

    $page = btmRows()->movementsPageUnlocked($x['bank'], [], 50, null, null);

    // 03-20 d; 03-15 c then b (id descending); 03-12 the leg; 03-10 a. The till's own movement is not here.
    expect(btmIds($page))->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b'], $x['ids']['leg'], $x['ids']['a']])
        ->and(btmIds(btmRows()->movementsPageUnlocked($x['till'], [], 50, null, null)))->toBe([$x['ids']['till']]);
});

it('filters a page by from and to inclusively, by type and by status, and combines them', function () {
    $x = btmWorld();
    $at = static fn (array $filters): array => btmIds(btmRows()->movementsPageUnlocked($x['bank'], $filters, 50, null, null));

    expect($at(['from' => '2026-03-15']))->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b']])
        ->and($at(['to' => '2026-03-12']))->toBe([$x['ids']['leg'], $x['ids']['a']])
        ->and($at(['from' => '2026-03-12', 'to' => '2026-03-15']))->toBe([$x['ids']['c'], $x['ids']['b'], $x['ids']['leg']])
        ->and($at(['type' => 'transfer_in']))->toBe([$x['ids']['leg']])
        ->and($at(['type' => 'deposit']))->toBe([$x['ids']['a']])
        ->and($at(['status' => 'cancelled']))->toBe([$x['ids']['c']])
        ->and($at(['status' => 'cleared']))->toBe([$x['ids']['d']])
        ->and($at(['status' => 'pending']))->toBe([$x['ids']['b'], $x['ids']['leg'], $x['ids']['a']])
        ->and($at(['type' => 'withdrawal', 'status' => 'cleared']))->toBe([]);
});

it('pages with an exclusive keyset cursor, never repeating or skipping a row, ties on the date included', function () {
    $x = btmWorld();

    $first = btmRows()->movementsPageUnlocked($x['bank'], [], 3, null, null);
    $last = $first[2];
    $second = btmRows()->movementsPageUnlocked($x['bank'], [], 3, (string) $last->transaction_date, (string) $last->id);

    expect(btmIds($first))->toBe([$x['ids']['d'], $x['ids']['c'], $x['ids']['b']])
        ->and(btmIds($second))->toBe([$x['ids']['leg'], $x['ids']['a']]);

    // A cursor in the middle of a tie: after c, the same date's lower id (b) follows, and c itself is not repeated.
    $tie = btmRows()->movementsPageUnlocked($x['bank'], [], 50, '2026-03-15', $x['ids']['c']);

    expect(btmIds($tie))->toBe([$x['ids']['b'], $x['ids']['leg'], $x['ids']['a']]);
});

it('reads a page through the (financial_account_id, transaction_date) index with no full scan (stand-in plan; the engine plan is [ENGINE])', function () {
    $x = btmWorld();

    $plan = FinanceSeed::connection()->select(
        'EXPLAIN QUERY PLAN select * from "bank_transactions" where "financial_account_id" = ? order by "transaction_date" desc, "id" desc limit 51',
        [$x['bank']],
    );

    $detail = implode(' | ', array_map(static fn (object $row): string => (string) $row->detail, $plan));

    expect($detail)->toContain('bank_transactions_financial_account_id_transaction_date_index')
        ->and($detail)->not->toMatch('/SCAN bank_transactions(?! USING)/');
});

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function btmRow(array $x, array $over = []): array
{
    $entry = CashSeed::entry($x['w']['periods'][3], '2026-03-15', [[$x['w']['bank'], '7.0000', '0.0000'], [$x['w']['equity'], '0.0000', '7.0000']]);

    return array_merge([
        'id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $x['bank'], 'type' => 'deposit', 'transaction_date' => '2026-03-15',
        'amount' => '7.0000', 'reference' => 'REF', 'contra_financial_account_id' => null, 'description' => 'A description', 'status' => 'pending',
        'journal_entry_id' => $entry, 'transfer_id' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null,
        'reversed_at' => null, 'reversed_by' => null, 'created_by' => $x['w']['actor'], 'created_at' => '2026-11-10 10:00:00.000',
        'updated_at' => '2026-11-10 10:00:00.000',
    ], $over);
}

it('inserts one bank transaction row exactly as given', function () {
    $x = btmWorld();
    $row = btmRow($x);

    btmWriter()->insertTransaction($row);

    $stored = BankTransactionSeed::row($row['id']);

    expect($stored)->not->toBeNull()
        ->and(array_diff_key((array) $stored, ['amount' => 1]))->toEqual(array_diff_key($row, ['amount' => 1]))
        ->and((float) ($stored['amount'] ?? 0))->toBe(7.0);
});

it('refuses a transfer type or a set transfer id before any statement, so a transfer leg is never written here', function () {
    $x = btmWorld();
    $before = FinanceSeed::connection()->table('bank_transactions')->count();

    foreach ([['type' => 'transfer_out'], ['type' => 'transfer_in'], ['transfer_id' => strtoupper((string) Str::ulid())], ['type' => 'mystery']] as $bad) {
        [$statements, $thrown] = cashStatements(fn () => btmWriter()->insertTransaction(btmRow($x, $bad)));

        expect($thrown)->toBeInstanceOf(LogicException::class)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([]);
    }

    expect(FinanceSeed::connection()->table('bank_transactions')->count())->toBe($before);
});

it('writes a row of the expense payment type through the same insert and still refuses a transfer type, a transfer id and an unknown type with zero statements (T-046 AC-65)', function () {
    $x = btmWorld();
    $row = btmRow($x, ['type' => 'expense_payment', 'amount' => '-7.0000']);

    btmWriter()->insertTransaction($row);

    expect(BankTransactionSeed::row($row['id']))->not->toBeNull()
        ->and((string) (BankTransactionSeed::row($row['id'])['type'] ?? ''))->toBe('expense_payment');

    foreach ([['type' => 'expense_payment', 'transfer_id' => strtoupper((string) Str::ulid())], ['type' => 'transfer_out'], ['type' => 'transfer_in'], ['type' => 'mystery']] as $bad) {
        [$statements, $thrown] = cashStatements(fn () => btmWriter()->insertTransaction(btmRow($x, $bad)));

        expect($thrown)->toBeInstanceOf(LogicException::class)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([]);
    }
});

it('flips an expense payment row to cancelled like any other single-account movement (T-046 AC-49)', function () {
    $x = btmWorld();
    $row = btmRow($x, ['type' => 'expense_payment', 'amount' => '-7.0000']);
    btmWriter()->insertTransaction($row);
    $reversal = CashSeed::entry($x['w']['periods'][3], '2026-03-16', [[$x['w']['equity'], '5.0000', '0.0000'], [$x['w']['bank'], '0.0000', '5.0000']]);

    $changed = btmWriter()->markTransactionReversed($row['id'], $reversal, '2026-03-16', 'Paid twice', $x['w']['actor'], '2026-11-10 11:00:00.000');

    expect($changed)->toBe(1)
        ->and((string) (BankTransactionSeed::row($row['id'])['status'] ?? ''))->toBe('cancelled');
});

it('answers a duplicate id with a unique violation that carries no statement and no bindings', function () {
    $x = btmWorld();
    $row = btmRow($x, ['id' => $x['ids']['a'], 'description' => 'SENTINEL-DUP-0042']);

    $thrown = null;

    try {
        btmWriter()->insertTransaction($row);
    } catch (UniqueConstraintViolationException $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($thrown?->getBindings())->toBe([])
        ->and($thrown?->getMessage())->not->toContain('SENTINEL-DUP-0042');
});

it('flips a pending and a cleared transaction to cancelled, changing only the reversal record', function (string $status) {
    $x = btmWorld();
    $seed = BankTransactionSeed::movement($x['w']['periods'][3], $x['bank'], $x['w']['equity'], 'deposit', '5.0000', '2026-03-15', ['status' => $status]);
    $reversal = CashSeed::entry($x['w']['periods'][3], '2026-03-16', [[$x['w']['equity'], '5.0000', '0.0000'], [$x['w']['bank'], '0.0000', '5.0000']]);
    $before = (array) BankTransactionSeed::row($seed['id']);

    $changed = btmWriter()->markTransactionReversed($seed['id'], $reversal, '2026-03-16', 'Entered twice', $x['w']['actor'], '2026-11-10 11:00:00.000');

    $after = (array) BankTransactionSeed::row($seed['id']);

    expect($changed)->toBe(1)
        ->and(array_diff_assoc($after, $before))->toEqual([
            'status' => 'cancelled', 'reversal_entry_id' => $reversal, 'reversal_date' => '2026-03-16', 'reversal_reason' => 'Entered twice',
            'reversed_at' => '2026-11-10 11:00:00.000', 'reversed_by' => $x['w']['actor'], 'updated_at' => '2026-11-10 11:00:00.000',
        ]);
})->with(['pending', 'cleared']);

it('changes nothing for a cancelled or reconciled transaction, an unknown id, or a transfer leg\'s own id', function () {
    $x = btmWorld();
    $reconciled = BankTransactionSeed::movement($x['w']['periods'][3], $x['bank'], $x['w']['equity'], 'deposit', '5.0000', '2026-03-15', ['status' => 'reconciled']);
    $reversal = CashSeed::entry($x['w']['periods'][3], '2026-03-16', [[$x['w']['equity'], '5.0000', '0.0000'], [$x['w']['bank'], '0.0000', '5.0000']]);
    $rows = fn (): array => FinanceSeed::connection()->table('bank_transactions')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    $before = $rows();

    foreach ([$x['ids']['c'], $reconciled['id'], strtoupper((string) Str::ulid()), $x['ids']['leg']] as $id) {
        expect(btmWriter()->markTransactionReversed($id, $reversal, '2026-03-16', 'Reason', $x['w']['actor'], '2026-11-10 11:00:00.000'))->toBe(0, $id);
    }

    expect($rows())->toBe($before);
});

it('compiles the flip with its three guards: the id, a null transfer id and the two status checks', function () {
    $x = btmWorld();

    $sql = cashCompiled(fn () => btmWriter()->markTransactionReversed($x['ids']['a'], $x['ids']['a'], '2026-03-16', 'r', $x['w']['actor'], '2026-11-10 11:00:00.000'));

    expect($sql)->toHaveCount(1)
        ->and($sql[0])->toContain("where `id` = '".$x['ids']['a']."' and `transfer_id` is null")
        ->and($sql[0])->toContain("and `status` <> 'cancelled' and `status` <> 'reconciled'");
});
