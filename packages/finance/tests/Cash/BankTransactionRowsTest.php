<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Every read and write of `bank_transactions` (T-042 plan step C2; Rulings
| 4, 8, 9 and 13; AC-29, AC-46, AC-59, AC-65, AC-77)
|--------------------------------------------------------------------------
|
| A transfer is two movement rows with one transfer id and no header table;
| these are the reads that find the legs, and the one writer that inserts
| them and the one compare-and-set that flips them on a reversal. This file
| is not in the plan's list of eight Cash tests: the movement classes need
| their own, and `FinancialAccountRowsTest` is about the other table.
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

function btrRows(): BankTransactionRows
{
    return app(BankTransactionRows::class);
}

function btrWriter(): BankTransactionWriter
{
    return app(BankTransactionWriter::class);
}

/**
 * A source and a destination financial account, one posted transfer between
 * them as two raw legs (the destination's inserted first, so insertion order
 * is not the order the reads must return), and a second unrelated transfer.
 *
 * @return array{from: string, to: string, transfer: string, out: string, in: string, other: string, entry: string, actor: string, world: array<string, mixed>}
 */
function btrWorld(): array
{
    $w = cashWorld();
    $from = CashSeed::financialAccount($w['cash'], ['code' => 'FROM']);
    $to = CashSeed::financialAccount($w['bank'], ['code' => 'TO', 'type' => 'bank']);
    $entry = CashSeed::entry($w['periods'][3], '2026-03-15', [[$w['bank'], '10.0000', '0.0000'], [$w['cash'], '0.0000', '10.0000']]);
    $transfer = strtoupper((string) Str::ulid());

    $in = CashSeed::leg($to, [
        'type' => 'transfer_in', 'amount' => '10.0000', 'transfer_id' => $transfer, 'contra_financial_account_id' => $from, 'journal_entry_id' => $entry,
    ]);
    $out = CashSeed::leg($from, [
        'type' => 'transfer_out', 'amount' => '-10.0000', 'transfer_id' => $transfer, 'contra_financial_account_id' => $to, 'journal_entry_id' => $entry,
    ]);

    $other = strtoupper((string) Str::ulid());
    CashSeed::leg($from, ['type' => 'transfer_out', 'amount' => '-1.0000', 'transfer_id' => $other, 'contra_financial_account_id' => $to]);

    return ['from' => $from, 'to' => $to, 'transfer' => $transfer, 'out' => $out, 'in' => $in, 'other' => $other, 'entry' => $entry, 'actor' => $w['actor'], 'world' => $w];
}

it('finds the legs of one transfer, the transfer_out first, and nothing of another', function () {
    $w = btrWorld();

    $legs = btrRows()->legsOfTransferUnlocked($w['transfer']);

    expect(array_map(fn (object $leg): string => (string) $leg->id, $legs))->toBe([$w['out'], $w['in']])
        ->and(array_map(fn (object $leg): string => (string) $leg->type, $legs))->toBe(['transfer_out', 'transfer_in'])
        ->and(btrRows()->legsOfTransferUnlocked(strtoupper((string) Str::ulid())))->toBe([]);
});

it('finds the same legs, in the same order, when it locks them', function () {
    $w = btrWorld();

    expect(array_map(fn (object $leg): string => (string) $leg->id, btrRows()->legsOfTransferForUpdate($w['transfer'])))->toBe([$w['out'], $w['in']]);
});

it('compiles each read to the lock its name states', function () {
    $w = btrWorld();

    $forUpdate = cashCompiled(fn () => btrRows()->legsOfTransferForUpdate($w['transfer']));
    $shared = cashCompiled(fn () => btrRows()->namesAccountSharedLock($w['from']));
    $plain = cashCompiled(fn () => btrRows()->legsOfTransferUnlocked($w['transfer']));

    expect($forUpdate)->toHaveCount(1)
        ->and($forUpdate[0])->toEndWith(' for update')
        ->and($forUpdate[0])->toContain('`bank_transactions`')
        ->and($shared)->toHaveCount(1)
        // `exists()` wraps the select, so the clause sits inside the wrapper.
        ->and($shared[0])->toContain(' lock in share mode)')
        ->and($plain)->toHaveCount(1)
        ->and($plain[0])->not->toContain('for update')
        ->and($plain[0])->not->toContain('lock in share mode');
});

it('says whether any movement names an account, as the account or as the contra (AC-29)', function () {
    $w = btrWorld();
    $lonely = CashSeed::financialAccount($w['world']['till'], ['code' => 'LONELY']);
    $asContra = CashSeed::financialAccount(FinanceSeed::account('1030', ['subtype' => 'cash']), ['code' => 'CONTRA']);

    expect(btrRows()->namesAccountSharedLock($w['from']))->toBeTrue()
        ->and(btrRows()->namesAccountSharedLock($w['to']))->toBeTrue()
        ->and(btrRows()->namesAccountSharedLock($lonely))->toBeFalse();

    // A leg that names an account only as its contra counts.
    CashSeed::leg($w['from'], ['type' => 'transfer_in', 'amount' => '1.0000', 'contra_financial_account_id' => $asContra]);

    expect(btrRows()->namesAccountSharedLock($asContra))->toBeTrue();
});

it('inserts the two legs of a transfer in one statement, and a repeated leg type is a unique violation', function () {
    $w = btrWorld();
    $transfer = strtoupper((string) Str::ulid());
    $row = fn (string $type, string $account, string $contra, string $amount): array => [
        'id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $account, 'type' => $type, 'transaction_date' => '2026-03-16',
        'amount' => $amount, 'reference' => 'R1', 'contra_financial_account_id' => $contra, 'description' => null, 'status' => 'pending',
        'journal_entry_id' => $w['entry'], 'transfer_id' => $transfer, 'created_by' => null,
        'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW,
    ];
    $legs = [$row('transfer_out', $w['from'], $w['to'], '-5.0000'), $row('transfer_in', $w['to'], $w['from'], '5.0000')];

    [$statements] = cashStatements(fn () => btrWriter()->insertLegs($legs));

    expect(cashStatementsOn($statements, 'bank_transactions'))->toHaveCount(1)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer)->count())->toBe(2);

    $again = [$row('transfer_out', $w['from'], $w['to'], '-5.0000'), $row('transfer_in', $w['to'], $w['from'], '5.0000')];

    expect(fn () => btrWriter()->insertLegs($again))->toThrow(UniqueConstraintViolationException::class)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer)->count())->toBe(2);
});

it('refuses anything but exactly two legs, before any statement', function () {
    $w = btrWorld();
    $one = [['id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $w['from'], 'type' => 'transfer_out']];

    [$statements, $thrown] = cashStatements(fn () => btrWriter()->insertLegs($one));

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($statements)->toBe([])
        ->and(fn () => btrWriter()->insertLegs([]))->toThrow(LogicException::class)
        ->and(fn () => btrWriter()->insertLegs([$one[0], $one[0], $one[0]]))->toThrow(LogicException::class);
});

it('AC-59: flips both pending legs to cancelled with the reversal record, and nothing else moves', function () {
    $w = btrWorld();
    $reversal = CashSeed::entry($w['world']['periods'][4], '2026-04-05', [[$w['world']['cash'], '0.0000', '1.0000']]);
    $before = array_map(fn (object $row): array => (array) $row, btrRows()->legsOfTransferUnlocked($w['transfer']));

    $changed = btrWriter()->markTransferReversed($w['transfer'], $reversal, '2026-04-05', 'Sent in error', $w['actor'], '2026-04-05 09:00:00.000');

    $after = array_map(fn (object $row): array => (array) $row, btrRows()->legsOfTransferUnlocked($w['transfer']));

    expect($changed)->toBe(2)
        ->and(array_column($after, 'status'))->toBe(['cancelled', 'cancelled'])
        ->and(array_column($after, 'reversal_entry_id'))->toBe([$reversal, $reversal])
        ->and(array_column($after, 'reversal_date'))->toBe(['2026-04-05', '2026-04-05'])
        ->and(array_column($after, 'reversal_reason'))->toBe(['Sent in error', 'Sent in error'])
        ->and(array_column($after, 'reversed_at'))->toBe(['2026-04-05 09:00:00.000', '2026-04-05 09:00:00.000'])
        ->and(array_column($after, 'reversed_by'))->toBe([$w['actor'], $w['actor']])
        ->and(array_column($after, 'updated_at'))->toBe(['2026-04-05 09:00:00.000', '2026-04-05 09:00:00.000']);

    // Every other column of both legs is exactly as it was, and the other transfer's leg is untouched.
    $keep = static fn (array $row): array => array_diff_key($row, array_flip([
        'status', 'reversal_entry_id', 'reversal_date', 'reversal_reason', 'reversed_at', 'reversed_by', 'updated_at',
    ]));

    expect(array_map($keep, $after))->toBe(array_map($keep, $before))
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $w['other'])->value('status'))->toBe('pending');
});

it('is a compare-and-set, so a second reversal and a reconciled leg change nothing', function () {
    $w = btrWorld();
    $reversal = $w['entry'];

    expect(btrWriter()->markTransferReversed($w['transfer'], $reversal, '2026-03-20', 'First', $w['actor'], '2026-03-20 09:00:00.000'))->toBe(2);

    // A second attempt finds no leg that is neither cancelled nor reconciled.
    expect(btrWriter()->markTransferReversed($w['transfer'], $reversal, '2026-03-21', 'Second', $w['actor'], '2026-03-21 09:00:00.000'))->toBe(0)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $w['transfer'])->pluck('reversal_reason')->all())->toBe(['First', 'First']);

    // A reconciled leg is never flipped (AC-65): of a fresh transfer with one reconciled leg, only the other moves.
    $a = CashSeed::financialAccount($w['world']['till'], ['code' => 'RA']);
    $b = CashSeed::financialAccount(FinanceSeed::account('1031', ['subtype' => 'bank']), ['code' => 'RB']);
    $transfer = strtoupper((string) Str::ulid());
    CashSeed::leg($a, ['type' => 'transfer_out', 'transfer_id' => $transfer, 'contra_financial_account_id' => $b, 'status' => 'reconciled']);
    CashSeed::leg($b, ['type' => 'transfer_in', 'amount' => '10.0000', 'transfer_id' => $transfer, 'contra_financial_account_id' => $a]);

    expect(btrWriter()->markTransferReversed($transfer, $reversal, '2027-02-01', 'Late', $w['actor'], '2027-02-01 09:00:00.000'))->toBe(1)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer)->orderBy('type')->pluck('status')->all())->toBe(['cancelled', 'reconciled']);
});
