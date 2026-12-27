<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The one read of an expense for a view, on the SQLite stand-in (T-046 plan
| step C3; AC-42, AC-47, AC-54, AC-56, AC-57)
|--------------------------------------------------------------------------
|
| `ExpenseReads::viewUnlocked` is what every get, every replay and every write's
| answer goes through. These cases prove it from real rows: an unpaid expense
| costs two statements and names no payment, a paid one names every fact of
| AC-47 including both entry numbers, and corrupt data (a payment whose movement
| id is null, whose entry is not two lines, an expense that does not exist) is a
| RuntimeException and never a view. Nothing here takes a lock or a transaction
| (AC-56).
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/expense-fixture.php';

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
 * An approved expense on a world, and a till to pay it from.
 *
 * @return array{w: array<string, mixed>, category: string, expense: string, fa: string}
 */
function exdWorld(string $status = 'approved'): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    return [
        'w' => $w,
        'category' => $category,
        'expense' => ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => $status, 'amount' => '25.5000']),
        'fa' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL']),
    ];
}

/**
 * A payment of the expense with its movement and its entry, all raw.
 *
 * @param  array{w: array<string, mixed>, category: string, expense: string, fa: string}  $x
 * @param  array<string, mixed>  $payment
 * @return array{payment: string, movement: string, entry: string}
 */
function exdPay(array $x, array $payment = []): array
{
    $paymentId = strtoupper((string) Str::ulid());
    $moved = ExpenseSeed::paymentMovement($x['w']['periods'][3], $paymentId, $x['fa'], $x['w']['operating'], '25.5000');

    ExpenseSeed::payment($x['expense'], $x['fa'], array_merge([
        'id' => $paymentId, 'amount' => '25.5000', 'bank_transaction_id' => $moved['id'], 'journal_entry_id' => $moved['entry'],
        'created_by' => $x['w']['payer'], 'reference' => 'CHQ-9',
    ], $payment));

    return ['payment' => $paymentId, 'movement' => $moved['id'], 'entry' => $moved['entry']];
}

it('reads an unpaid expense in two plain statements, with no payment fact, no lock and no transaction (AC-30, AC-56)', function () {
    $x = exdWorld('submitted');

    [$statements, $thrown] = cashStatements(function () use ($x, &$view): void {
        $view = app(ExpenseReads::class)->viewUnlocked($x['expense'], false);
    });

    expect($thrown)->toBeNull()
        ->and($statements)->toHaveCount(2)
        ->and($view->status)->toBe('submitted')
        ->and($view->categoryCode)->toBe('RENT')
        ->and($view->amount)->toBe('25.5000')
        ->and($view->recordedBy)->toBe($x['w']['recorder'])
        ->and($view->expensePaymentId)->toBeNull()
        ->and($view->journalEntryNumber)->toBeNull()
        ->and($view->replayed)->toBeFalse();

    foreach ($statements as $sql) {
        expect(stripos($sql, 'for update'))->toBeFalse()
            ->and(stripos($sql, 'insert'))->toBeFalse()
            ->and(stripos($sql, 'update '))->toBeFalse();
    }

    expect(app(ExpenseReads::class)->viewUnlocked($x['expense'], true)->replayed)->toBeTrue();
});

it('names every fact of a paid expense, with the entry number and the movement (AC-47)', function () {
    $x = exdWorld('paid');
    $paid = exdPay($x);
    FinanceSeed::connection()->table('journal_entries')->where('id', $paid['entry'])->update(['number' => 'JE-000042']);

    $view = app(ExpenseReads::class)->viewUnlocked($x['expense'], false);

    expect($view->expensePaymentId)->toBe($paid['payment'])
        ->and($view->financialAccountId)->toBe($x['fa'])
        ->and($view->paymentDate)->toBe('2026-03-15')
        ->and($view->paymentReference)->toBe('CHQ-9')
        ->and($view->paymentStatus)->toBe('paid')
        ->and($view->bankTransactionId)->toBe($paid['movement'])
        ->and($view->journalEntryId)->toBe($paid['entry'])
        ->and($view->journalEntryNumber)->toBe('JE-000042')
        ->and($view->paidBy)->toBe($x['w']['payer'])
        ->and($view->reversalEntryId)->toBeNull();
});

it('names the reversal entry and its number once the payment is reversed', function () {
    $x = exdWorld('reversed');
    $paid = exdPay($x);
    $reversal = CashSeed::entry($x['w']['periods'][3], '2026-03-20', [[$x['w']['cash'], '25.5000', '0.0000'], [$x['w']['operating'], '0.0000', '25.5000']]);
    FinanceSeed::connection()->table('journal_entries')->where('id', $reversal)->update(['number' => 'JE-000043']);
    FinanceSeed::connection()->table('expense_payments')->where('id', $paid['payment'])->update([
        'status' => 'cancelled', 'reversal_entry_id' => $reversal, 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Wrong account',
        'reversed_at' => FinanceSeed::NOW, 'reversed_by' => $x['w']['reverser'],
    ]);

    $view = app(ExpenseReads::class)->viewUnlocked($x['expense'], false);

    expect($view->paymentStatus)->toBe('cancelled')
        ->and($view->reversalEntryId)->toBe($reversal)
        ->and($view->reversalEntryNumber)->toBe('JE-000043')
        ->and($view->reversalReason)->toBe('Wrong account')
        ->and($view->reversedBy)->toBe($x['w']['reverser']);
});

it('raises, never answers, when the payment has no movement, or its entry is not its two lines (AC-42)', function (string $corruption) {
    $x = exdWorld('paid');
    $paid = exdPay($x);

    if ($corruption === 'null movement id') {
        FinanceSeed::connection()->table('expense_payments')->where('id', $paid['payment'])->update(['bank_transaction_id' => null]);
    } elseif ($corruption === 'one line') {
        FinanceSeed::connection()->table('journal_lines')->where('entry_id', $paid['entry'])->where('line_no', 2)->delete();
    } else {
        FinanceSeed::connection()->table('journal_lines')->where('entry_id', $paid['entry'])->delete();
    }

    expect(fn () => app(ExpenseReads::class)->viewUnlocked($x['expense'], false))->toThrow(RuntimeException::class);
})->with(['null movement id' => ['null movement id'], 'one line' => ['one line'], 'no lines' => ['no lines']]);

it('raises, never answers, for an expense that does not exist', function () {
    exdWorld();

    expect(fn () => app(ExpenseReads::class)->viewUnlocked('01HZ00000000000000000000ZZ', false))->toThrow(RuntimeException::class);
});
