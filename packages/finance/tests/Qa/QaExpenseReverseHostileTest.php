<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - reversing the payment of an expense (AC-48 to AC-53), written from
| the spec
|--------------------------------------------------------------------------
|
| The whole reversal and its entry, the replay and the refusals of a second
| reversal, a reconciled movement, the account's state, the period gate, the
| catch-up of an entry already reversed through the posting contract, and an
| expense that ends reversed. Every refusal asserts that nothing was written and
| the payment stays paid.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-expense-fixture.php';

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
 * A paid expense of `$amount` from the bank account on 2026-03-15, and what it wrote.
 *
 * @param  array<string, mixed>  $x
 * @return array{expense: string, payment: string, entry: string, movement: string, category: string}
 */
function qerPaid(array $x, string $amount = '25', string $faKey = 'faBank'): array
{
    $category = FinanceSeed::connection()->table('expense_categories')->where('code', 'RENT')->value('id') ?? qexCategory($x, 'RENT');
    $id = qexApproved($x, (string) $category, $amount);
    $payment = strtoupper((string) Str::ulid());
    $view = qexPay($x['payer'], qexPayBody($id, $x[$faKey], ['expense_payment_id' => $payment]));

    return ['expense' => $id, 'payment' => $payment, 'entry' => (string) $view->journalEntryId, 'movement' => (string) $view->bankTransactionId, 'category' => (string) $category];
}

/**
 * A direct call to the published posting contract, inside the transaction it requires.
 */
function qerContractReverse(string $entryId, string $date, string $text, string $actor): void
{
    FinanceSeed::connection()->transaction(static fn () => app(PostingService::class)->reverse(new ReversalRequest($entryId, $date, $text, $actor)));
}

/**
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qerBody(string $payment, array $over = []): array
{
    return [...['expense_payment_id' => $payment, 'reversal_date' => '2026-03-20', 'reason' => 'Paid twice by mistake'], ...$over];
}

it('reverses a payment whole: the entry with the sides swapped and a fixed text, the original reversed, the payment and the movement cancelled with the caller\'s reason, the expense reversed, no new movement (AC-49)', function () {
    $x = qexWorld();
    $paid = qerPaid($x, '25');
    $connection = FinanceSeed::connection();
    $balance = app(FinancialAccounts::class)->balance($x['faBank']);
    $before = qexSnapshot();

    $view = qexReverse($x['reverser'], qerBody($paid['payment'], ['reason' => '  SENTINEL-REASON slash/quote\'  ']));
    $after = qexSnapshot();

    expect($balance)->toBe('75.0000')
        ->and(app(FinancialAccounts::class)->balance($x['faBank']))->toBe('100.0000')
        ->and($view->status)->toBe('reversed')
        ->and($view->paymentStatus)->toBe('cancelled')
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('SENTINEL-REASON slash/quote\'')
        ->and($view->reversedBy)->toBe($x['reverser'])
        ->and($view->reversedAt)->not->toBeNull()
        ->and($view->replayed)->toBeFalse();

    // No new movement: the same movement row, cancelled, with its amount, type and links unchanged.
    expect($after['movements'])->toHaveCount(count($before['movements']));
    $movement = (array) $connection->table('bank_transactions')->where('id', $paid['movement'])->first();
    expect($movement['status'])->toBe('cancelled')
        ->and($movement['type'])->toBe('expense_payment')
        ->and(Money::stored($movement['amount']))->toBe('-25.0000')
        ->and($movement['journal_entry_id'])->toBe($paid['entry'])
        ->and($movement['reversal_reason'])->toBe('SENTINEL-REASON slash/quote\'')
        ->and($movement['reversal_date'])->toBe('2026-03-20')
        ->and($movement['reversed_by'])->toBe($x['reverser'])
        ->and($movement['reversal_entry_id'])->toBe($view->reversalEntryId);

    // The reversal entry swaps the sides, carries only fixed words and the category code, and the original is reversed.
    $original = (array) $connection->table('journal_entries')->where('id', $paid['entry'])->first();
    $reversal = (array) $connection->table('journal_entries')->where('id', $view->reversalEntryId)->first();
    expect($original['status'])->toBe('reversed')
        ->and($reversal['description'])->toBe('Reversal of expense payment RENT')
        ->and($reversal['reversal_of_id'])->toBe($paid['entry'])
        ->and($reversal['entry_date'])->toBe('2026-03-20');

    $swap = static fn (string $id): array => $connection->table('journal_lines')->where('entry_id', $id)->orderBy('line_no')->get()
        ->map(static fn (object $l): array => [(int) $l->line_no, strtoupper((string) $l->account_id), Money::stored($l->debit), Money::stored($l->credit)])->all();

    expect($swap($paid['entry']))->toBe([[1, $x['operating'], '25.0000', '0.0000'], [2, $x['bank'], '0.0000', '25.0000']])
        ->and($swap($view->reversalEntryId))->toBe([[1, $x['operating'], '0.0000', '25.0000'], [2, $x['bank'], '25.0000', '0.0000']]);

    // The caller's text is nowhere in any entry or line.
    foreach (['journal_entries', 'journal_lines'] as $table) {
        foreach ($connection->table($table)->get() as $row) {
            expect(json_encode((array) $row))->not->toContain('SENTINEL');
        }
    }

    // Two audit rows in all: the journal's and the expense's, the second with the reason and without a description.
    $rows = array_slice(qexAudit(), $before['audit']);
    expect(array_column($rows, 'action'))->toBe(['journal_entry_reversed', 'expense_payment_reversed']);

    expect($rows[1]['subject_id'])->toBe($paid['expense'])
        ->and($rows[1]['after'])->toBe([
            'expense_payment_id' => $paid['payment'], 'financial_account_id' => $x['faBank'], 'amount' => '25.0000', 'reversal_date' => '2026-03-20',
            'reason' => 'SENTINEL-REASON slash/quote\'', 'journal_entry_id' => $paid['entry'], 'journal_entry_number' => $view->journalEntryNumber,
            'reversal_entry_id' => $view->reversalEntryId, 'reversal_entry_number' => $view->reversalEntryNumber, 'bank_transaction_id' => $paid['movement'],
        ]);

    // The expense stays in the list as reversed.
    expect($connection->table('expenses')->where('id', $paid['expense'])->value('status'))->toBe('reversed');
});

it('answers the identical reversal as a replay and refuses another date or reason already_reversed, never idempotency_conflict (AC-50)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);
    $first = qexReverse($x['reverser'], qerBody($paid['payment']));
    $before = qexSnapshot();

    $replay = qexReverse($x['reverser'], qerBody($paid['payment'], ['reason' => '  Paid twice by mistake  ']));
    expect($replay->replayed)->toBeTrue()
        ->and([...$replay->toArray(), 'replayed' => false])->toBe($first->toArray());

    foreach ([['reversal_date' => '2026-03-21'], ['reason' => 'Something else'], ['reversal_date' => '2026-03-21', 'reason' => 'Something else']] as $over) {
        [$outcome, $thrown] = qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'], $over)));

        expect($outcome)->toBe('already_reversed@expense_payment_id', json_encode($over))
            ->and(qexContext($thrown))->toBe(['expense_payment_id' => $paid['payment']]);
    }

    // A reversal is not itself reversible, and a reversed expense is never revived.
    expect(qexSnapshot())->toBe($before);
});

it('refuses an unknown or malformed payment, a missing or bad reason or date, and any other key, in that order (AC-48)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);
    $before = qexSnapshot();
    $cases = [
        'unknown payment' => [qerBody(strtoupper((string) Str::ulid())), 'expense_payment_not_found@expense_payment_id'],
        'malformed payment' => [qerBody('abc'), 'invalid_expense_payment_id@expense_payment_id'],
        'null payment' => [qerBody($paid['payment'], ['expense_payment_id' => null]), 'invalid_expense_payment_id@expense_payment_id'],
        'unknown key' => [qerBody($paid['payment'], ['amount' => '1']), 'unknown_field@amount'],
        'unknown key beats the payment id' => [qerBody('abc', ['expense_id' => 'x']), 'unknown_field@expense_id'],
        'bad date' => [qerBody($paid['payment'], ['reversal_date' => '2026-02-30']), 'invalid_date@reversal_date'],
        'null date' => [qerBody($paid['payment'], ['reversal_date' => null]), 'invalid_date@reversal_date'],
        'date-time' => [qerBody($paid['payment'], ['reversal_date' => '2026-03-20 10:00:00']), 'invalid_date@reversal_date'],
        'missing reason' => [['expense_payment_id' => $paid['payment'], 'reversal_date' => '2026-03-20'], 'reason_required@reason'],
        'null reason' => [qerBody($paid['payment'], ['reason' => null]), 'reason_required@reason'],
        'blank reason' => [qerBody($paid['payment'], ['reason' => '   ']), 'reason_required@reason'],
        '501 character reason' => [qerBody($paid['payment'], ['reason' => str_repeat('r', 501)]), 'invalid_reason@reason'],
        'control character in the reason' => [qerBody($paid['payment'], ['reason' => "a\tb"]), 'invalid_reason@reason'],
        'date before reason' => [['expense_payment_id' => $paid['payment'], 'reversal_date' => 'bad', 'reason' => ''], 'invalid_date@reversal_date'],
        'payment id before date' => [['expense_payment_id' => 'bad', 'reversal_date' => 'bad', 'reason' => ''], 'invalid_expense_payment_id@expense_payment_id'],
    ];

    foreach ($cases as $label => [$body, $expected]) {
        expect(qexTry(fn () => qexReverse($x['reverser'], $body))[0])->toBe($expected, $label);
    }

    // The look-up of the payment comes after the pure checks and before the state: an unknown payment with a bad reason is the reason.
    expect(qexSnapshot())->toBe($before)
        // Exactly 500 characters is a reason.
        ->and(qexReverse($x['reverser'], qerBody($paid['payment'], ['reason' => str_repeat('é', 500)]))->status)->toBe('reversed');
});

it('refuses a reconciled movement transaction_reconciled naming expense_payment_id, and reverses a cleared one (AC-51)', function () {
    $x = qexWorld();
    $reconciled = qerPaid($x, '10');
    $cleared = qerPaid($x, '10');
    FinanceSeed::connection()->table('bank_transactions')->where('id', $reconciled['movement'])->update(['status' => 'reconciled']);
    FinanceSeed::connection()->table('bank_transactions')->where('id', $cleared['movement'])->update(['status' => 'cleared']);
    $before = qexSnapshot();

    [$outcome, $thrown] = qexTry(fn () => qexReverse($x['reverser'], qerBody($reconciled['payment'])));

    expect($outcome)->toBe('transaction_reconciled@expense_payment_id')
        ->and(qexContext($thrown))->toBe(['financial_account_id' => $x['faBank']])
        ->and(qexSnapshot())->toBe($before)
        ->and(qexReverse($x['reverser'], qerBody($cleared['payment']))->status)->toBe('reversed');
});

it('refuses an inactive or deleted financial account naming expense_payment_id with the account id, and no balance is checked on a reversal (AC-51, D-15)', function () {
    $x = qexWorld();
    $a = qerPaid($x, '30');
    $b = qerPaid($x, '30', 'faTill');
    $connection = FinanceSeed::connection();

    $connection->table('financial_accounts')->where('id', $x['faBank'])->update(['is_active' => false]);
    $connection->table('financial_accounts')->where('id', $x['faTill'])->update(['deleted_at' => FinanceSeed::NOW]);
    $before = qexSnapshot();

    [$inactive, $thrownA] = qexTry(fn () => qexReverse($x['reverser'], qerBody($a['payment'])));
    [$deleted, $thrownB] = qexTry(fn () => qexReverse($x['reverser'], qerBody($b['payment'])));

    expect($inactive)->toBe('financial_account_inactive@expense_payment_id')
        ->and(qexContext($thrownA))->toBe(['financial_account_id' => $x['faBank']])
        ->and($deleted)->toBe('financial_account_not_live@expense_payment_id')
        ->and(qexContext($thrownB))->toBe(['financial_account_id' => $x['faTill']])
        ->and(qexSnapshot())->toBe($before);

    // The account is empty of the money it was paid: a reversal returns money and checks no balance.
    $connection->table('financial_accounts')->where('id', $x['faBank'])->update(['is_active' => true]);
    qerSpendBank($x);
    expect(qexReverse($x['reverser'], qerBody($a['payment']))->status)->toBe('reversed');
});

/**
 * Spend what is left in the bank ledger account by a raw entry, so the account holds less than a reversal returns.
 *
 * @param  array<string, mixed>  $x
 */
function qerSpendBank(array $x): void
{
    CashSeed::entry($x['periods'][2], '2026-02-10', [[$x['equity'], '70.0000', '0.0000'], [$x['bank'], '0.0000', '70.0000']]);
}

it('returns the period gate and the posting refusals of the reversal date unchanged, leaving the payment paid and the expense paid (AC-53)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);
    $before = qexSnapshot();
    $connection = FinanceSeed::connection();

    // Before the original's own date.
    expect(qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'], ['reversal_date' => '2026-03-14'])))[0])->toStartWith('reversal_before_original@');

    // The same day as the original is allowed by the service; closed and soft-closed periods are not.
    $connection->table('fiscal_periods')->where('id', $x['periods'][4])->update(['status' => 'closed']);
    expect(qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'], ['reversal_date' => '2026-04-10'])))[0])->toStartWith('period_closed@');

    $connection->table('fiscal_periods')->where('id', $x['periods'][4])->update(['status' => 'soft_closed']);
    expect(qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'], ['reversal_date' => '2026-04-10'])))[0])->toStartWith('period_soft_closed@')
        ->and(qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'], ['reversal_date' => '2031-04-10'])))[0])->toStartWith('no_fiscal_period@')
        ->and(qexSnapshot())->toBe($before)
        ->and(ExpenseSeed::row('expense_payments', $paid['payment'])['status'])->toBe('paid')
        ->and(ExpenseSeed::row('expenses', $paid['expense'])['status'])->toBe('paid');

    // The expense reverse key never grants the period permission: the holder of the adjustment key may reverse into it.
    $adjuster = strtoupper(FinanceSeed::actor('qer-adj', FinancePermissions::EXPENSES_REVERSE, FinancePermissions::PERIODS_POST_ADJUSTMENT));
    expect(qexReverse($adjuster, qerBody($paid['payment'], ['reversal_date' => '2026-04-10']))->reversalDate)->toBe('2026-04-10');
});

it('reverses on the day of the payment itself (AC-53, boundary)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);

    expect(qexReverse($x['reverser'], qerBody($paid['payment'], ['reversal_date' => '2026-03-15']))->reversalDate)->toBe('2026-03-15');
});

// ------------------------------------------------------------------ AC-52: the catch-up

it('catches the payment, the movement and the expense up when the entry was already reversed through the posting contract with the same date and the fixed text, writing no second entry (AC-52)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);
    $connection = FinanceSeed::connection();

    qerContractReverse($paid['entry'], '2026-03-20', 'Reversal of expense payment RENT', $x['reverser']);
    $entries = $connection->table('journal_entries')->count();
    $audit = $connection->table('audit_logs')->count();

    expect(ExpenseSeed::row('expense_payments', $paid['payment'])['status'])->toBe('paid');

    $view = qexReverse($x['reverser'], qerBody($paid['payment'], ['reason' => 'The caller reason']));

    expect($view->status)->toBe('reversed')
        ->and($view->paymentStatus)->toBe('cancelled')
        ->and($view->reversalReason)->toBe('The caller reason')
        ->and($connection->table('journal_entries')->count())->toBe($entries)
        ->and($connection->table('bank_transactions')->where('id', $paid['movement'])->value('status'))->toBe('cancelled')
        ->and($connection->table('audit_logs')->count())->toBe($audit + 1)
        ->and($connection->table('audit_logs')->orderByDesc('created_at')->orderByDesc('id')->value('action'))->not->toBeNull();
});

it('refuses the catch-up when the earlier reversal has another date or other text, leaving the payment, the movement and the expense as they were (AC-52, D-40)', function (string $date, string $text) {
    $x = qexWorld();
    $paid = qerPaid($x);
    qerContractReverse($paid['entry'], $date, $text, $x['reverser']);
    $before = qexSnapshot();

    expect(qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'])))[0])->toStartWith('already_reversed@')
        ->and(qexSnapshot())->toBe($before)
        ->and(ExpenseSeed::row('expense_payments', $paid['payment'])['status'])->toBe('paid')
        ->and(ExpenseSeed::row('expenses', $paid['expense'])['status'])->toBe('paid')
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('id', $paid['movement'])->value('status'))->toBe('pending');
})->with([
    'another text, the same date' => ['2026-03-20', 'A different text'],
    'the fixed text, another date' => ['2026-03-21', 'Reversal of expense payment RENT'],
    'both different' => ['2026-03-22', 'Whatever'],
]);

// ------------------------------------------------------------------ a reversed expense is final

it('ends the expense reversed and refuses every further operation on it, and the manual journal path cannot reverse the reversal entry (AC-50, AC-70)', function () {
    $x = qexWorld();
    $paid = qerPaid($x);
    $view = qexReverse($x['reverser'], qerBody($paid['payment']));
    $before = qexSnapshot();

    foreach ([
        'approve' => fn () => qexApprove($x['approver'], $paid['expense']),
        'reject' => fn () => qexReject($x['approver'], $paid['expense'], 'x'),
        'cancel' => fn () => qexCancel($x['canceller'], $paid['expense'], 'x'),
        'pay' => fn () => qexPay($x['payer'], qexPayBody($paid['expense'], $x['faBank'])),
    ] as $label => $call) {
        [$outcome, $thrown] = qexTry($call);

        expect($outcome)->toBe('invalid_expense_status@expense_id', $label)
            ->and(qexContext($thrown)['status'])->toBe('reversed', $label);
    }

    // The reversal entry is itself a reversal: the service will not reverse it again, through the manual journal path either.
    $reverse = fn () => app(ReverseJournalEntryHandler::class)->handle(
        new ReverseJournalEntry((string) $view->reversalEntryId, '2026-03-25', 'oops', $x['actor']),
    );

    expect(qexTry($reverse)[0])->not->toBe('ok')
        ->and(qexSnapshot())->toBe($before);
});

it('refuses a reversal whose expense is not paid, whatever the payment says, naming the expense status and writing nothing (AC-48)', function (string $status) {
    $x = qexWorld();
    $paid = qerPaid($x);
    FinanceSeed::connection()->table('expenses')->where('id', $paid['expense'])->update(['status' => $status]);
    $before = qexSnapshot();

    [$outcome, $thrown] = qexTry(fn () => qexReverse($x['reverser'], qerBody($paid['payment'])));

    expect($outcome)->toBe('invalid_expense_status@expense_id')
        ->and(qexContext($thrown))->toBe(['status' => $status, 'allowed' => ['paid']])
        ->and(qexSnapshot())->toBe($before);
})->with(['submitted', 'approved', 'rejected', 'cancelled', 'reversed']);
