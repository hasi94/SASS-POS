<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - the movement type in the closed bank-transaction and journal code
| (AC-46, AC-65, AC-69, AC-70), written from the spec
|--------------------------------------------------------------------------
|
| The bank-transaction post that names the expense type, an id that is an expense
| movement's, the movement reversal of an expense movement, the movement reads, the
| manual journal reversal of a payment entry, and every earlier behaviour that must
| stay as it was.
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
 * The cash-side actors the closed handlers need, and the world with one payment made.
 *
 * @return array<string, mixed>
 */
function qcdWorld(): array
{
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $id = qexApproved($x, $category, '25');
    $payment = strtoupper((string) Str::ulid());
    $view = qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['expense_payment_id' => $payment, 'reference' => 'BILL-9']));

    return [
        ...$x,
        'category' => $category,
        'expense' => $id,
        'payment' => $payment,
        'movement' => (string) $view->bankTransactionId,
        'entry' => (string) $view->journalEntryId,
        'cashActor' => strtoupper(FinanceSeed::actor('qcd-cash', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST, FinancePermissions::CASH_REVERSE, FinancePermissions::CASH_VIEW)),
        'journalActor' => strtoupper(FinanceSeed::actor('qcd-journal', FinancePermissions::JOURNAL_REVERSE, FinancePermissions::JOURNAL_VIEW, FinancePermissions::JOURNAL_POST_MANUAL)),
    ];
}

/**
 * @param  array<string, mixed>  $body
 */
function qcdPost(?string $actor, array $body): mixed
{
    return app(PostBankTransactionHandler::class)->handle(new PostBankTransaction($body, $actor));
}

/**
 * @param  array<string, mixed>  $body
 */
function qcdReverse(?string $actor, array $body): mixed
{
    return app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($body, $actor));
}

// ------------------------------------------------------------------ post

it('refuses a bank-transaction post that names the expense payment type on every account type, nothing written (AC-69)', function (string $account) {
    $x = qcdWorld();
    $before = qexSnapshot();

    // Only the exact stored value is the type; a padded or mis-cased spelling is not a type at all (no trimming, no folding).
    foreach (['expense_payment' => 'transaction_type_not_supported@type', ' expense_payment' => 'invalid_transaction_type@type', 'EXPENSE_PAYMENT' => 'invalid_transaction_type@type'] as $type => $expected) {
        [$outcome] = qexTry(fn () => qcdPost($x['cashActor'], [
            'bank_transaction_id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $x[$account], 'type' => $type,
            'amount' => '5', 'transaction_date' => '2026-03-15', 'counter_account_id' => $x['operating'],
        ]));

        expect($outcome)->toBe($expected, $type);
    }

    expect(qexSnapshot())->toBe($before);
})->with(['faBank', 'faTill', 'faPetty']);

it('refuses a post whose id is an expense payment\'s movement idempotency_conflict, never a replay and never a duplicate-key error, with the same body shape too (AC-69)', function () {
    $x = qcdWorld();
    $before = qexSnapshot();

    foreach (['deposit', 'withdrawal'] as $type) {
        try {
            qcdPost($x['cashActor'], [
                'bank_transaction_id' => strtolower($x['movement']), 'financial_account_id' => $x['faBank'], 'type' => $type,
                'amount' => '25', 'transaction_date' => '2026-03-15', 'counter_account_id' => $x['equity'], 'reference' => 'BILL-9',
            ]);
            $outcome = 'ok';
        } catch (QueryException $e) {
            $outcome = 'query exception';
        } catch (\Throwable $e) {
            $outcome = $e instanceof FinanceRefused || $e instanceof PostingRefused ? $e->reason->value.'@'.$e->field : $e::class;
        }

        expect($outcome)->toBe('idempotency_conflict@bank_transaction_id', $type);
    }

    // Another account's deposit under the same id is the same conflict.
    expect(qexTry(fn () => qcdPost($x['cashActor'], [
        'bank_transaction_id' => $x['movement'], 'financial_account_id' => $x['faTill'], 'type' => 'cash_in',
        'amount' => '1', 'transaction_date' => '2026-03-15', 'counter_account_id' => $x['equity'],
    ]))[0])->toStartWith('idempotency_conflict@')
        ->and(qexSnapshot())->toBe($before);
});

it('keeps every earlier posting unchanged beside an expense payment on the same account: a deposit and a withdrawal post, move the balance and reverse (AC-69)', function () {
    $x = qcdWorld();
    $accounts = app(FinancialAccounts::class);
    $deposit = strtoupper((string) Str::ulid());
    $withdrawal = strtoupper((string) Str::ulid());

    qcdPost($x['cashActor'], ['bank_transaction_id' => $deposit, 'financial_account_id' => $x['faBank'], 'type' => 'deposit', 'amount' => '10', 'transaction_date' => '2026-03-16', 'counter_account_id' => $x['equity']]);
    qcdPost($x['cashActor'], ['bank_transaction_id' => $withdrawal, 'financial_account_id' => $x['faBank'], 'type' => 'withdrawal', 'amount' => '5', 'transaction_date' => '2026-03-16', 'counter_account_id' => $x['equity']]);

    // 100 - 25 (expense) + 10 - 5.
    expect($accounts->balance($x['faBank']))->toBe('80.0000');

    $view = qcdReverse($x['cashActor'], ['bank_transaction_id' => $deposit, 'reversal_date' => '2026-03-17', 'reason' => 'x']);

    expect($view->status)->toBe('cancelled')
        ->and($accounts->balance($x['faBank']))->toBe('70.0000');

    // The overdraft rule counts the payment too: 70 left, a withdrawal of 70.0001 is refused.
    expect(qexTry(fn () => qcdPost($x['cashActor'], ['bank_transaction_id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $x['faBank'], 'type' => 'withdrawal', 'amount' => '70.0001', 'transaction_date' => '2026-03-16', 'counter_account_id' => $x['equity']]))[0])->toStartWith('insufficient_balance@');
});

// ------------------------------------------------------------------ reverse

it('refuses to reverse an expense payment\'s movement, cancelled or not, with any date and reason, naming the payment, and writes nothing (AC-69)', function (bool $reverseFirst) {
    $x = qcdWorld();

    if ($reverseFirst) {
        qexReverse($x['reverser'], ['expense_payment_id' => $x['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);
    }

    $before = qexSnapshot();

    foreach ([
        ['reversal_date' => '2026-03-20', 'reason' => 'mistake'],
        ['reversal_date' => '2031-01-01', 'reason' => 'another'],
        ['reversal_date' => '2026-03-14', 'reason' => 'before the original'],
    ] as $over) {
        [$outcome, $thrown] = qexTry(fn () => qcdReverse($x['cashActor'], ['bank_transaction_id' => strtolower($x['movement']), ...$over]));

        expect($outcome)->toBe('reversal_owned_by_source@bank_transaction_id')
            ->and(qexContext($thrown))->toBe(['expense_payment_id' => $x['payment']]);
    }

    expect(qexSnapshot())->toBe($before);
})->with([[false], [true]]);

it('judges the movement reversal in order: the key, the body, an unknown movement, the ownership refusal (AC-69)', function () {
    $x = qcdWorld();

    expect(qexTry(fn () => qcdReverse($x['cashActor'], ['bank_transaction_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => 'x']))[0])->toBe('bank_transaction_not_found@bank_transaction_id')
        ->and(qexTry(fn () => qcdReverse($x['viewer'], ['bank_transaction_id' => $x['movement'], 'reversal_date' => '2026-03-20', 'reason' => 'x']))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qcdReverse($x['reverser'], ['bank_transaction_id' => $x['movement'], 'reversal_date' => '2026-03-20', 'reason' => 'x']))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qcdReverse($x['cashActor'], ['bank_transaction_id' => $x['movement'], 'reversal_date' => 'bad', 'reason' => 'x']))[0])->toBe('invalid_date@reversal_date')
        ->and(qexTry(fn () => qcdReverse($x['cashActor'], ['bank_transaction_id' => $x['movement'], 'reversal_date' => '2026-03-20', 'reason' => '']))[0])->toBe('reason_required@reason');
});

// ------------------------------------------------------------------ reads

it('shows the expense payment through get and list of bank transactions with its type, negative amount, reference and status, and the expense account as its counter account (AC-46)', function () {
    $x = qcdWorld();
    $get = fn (string $id) => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $x['cashActor']));
    $list = fn (array $filters = []) => app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($x['faBank'], $filters, null, null, null, $x['cashActor']));

    $view = $get($x['movement']);

    expect($view->type)->toBe('expense_payment')
        ->and($view->amount)->toBe('-25.0000')
        ->and($view->transactionDate)->toBe('2026-03-15')
        ->and($view->reference)->toBe('BILL-9')
        ->and($view->status)->toBe('pending')
        ->and($view->counterAccountId)->toBe($x['operating'])
        ->and($view->journalEntryId)->toBe($x['entry'])
        ->and($view->transferId)->toBeNull()
        ->and($view->contraFinancialAccountId)->toBeNull()
        ->and($view->createdBy)->toBe($x['payer']);

    $rows = $list(['type' => 'expense_payment'])->rows;
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->bankTransactionId)->toBe($x['movement'])
        ->and($rows[0]->type)->toBe('expense_payment')
        ->and($rows[0]->status)->toBe('pending')
        ->and($list(['type' => 'deposit'])->rows)->toBe([])
        ->and($list()->rows)->toHaveCount(1);

    qexReverse($x['reverser'], ['expense_payment_id' => $x['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);

    $view = $get($x['movement']);
    expect($view->status)->toBe('cancelled')
        ->and($view->amount)->toBe('-25.0000')
        ->and($view->type)->toBe('expense_payment')
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('mistake')
        ->and($view->reversalEntryId)->not->toBeNull()
        ->and($list(['type' => 'expense_payment'])->rows[0]->status)->toBe('cancelled')
        // The movement list holds one row still: a reversal created no new movement.
        ->and($list()->rows)->toHaveCount(1);
});

it('lets a financial account with an expense movement be neither deleted nor changed to hide it: has_movements stays (AC-46)', function () {
    $x = qcdWorld();
    $actor = $x['actor'];

    [$outcome] = qexTry(fn () => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($x['faBank'], $actor)));

    expect($outcome)->toStartWith('has_movements@');
});

// ------------------------------------------------------------------ the manual journal reversal

it('refuses to reverse a payment\'s entry through the manual journal path, naming the source and writing nothing, while manual, opening and sale entries still reverse (AC-70)', function () {
    $x = qcdWorld();
    $reverse = fn (string $entry) => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entry, '2026-03-25', 'oops', $x['journalActor']));
    $before = qexSnapshot();

    [$outcome, $thrown] = qexTry(fn () => $reverse(strtolower($x['entry'])));

    expect($outcome)->toBe('reversal_owned_by_source@entry_id')
        ->and(qexContext($thrown))->toBe(['source_type' => 'expense_payment', 'source_id' => $x['payment']])
        ->and(qexSnapshot())->toBe($before);

    // The key is still first: a caller without it learns nothing about whose entry this is.
    expect(qexTry(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($x['entry'], '2026-03-25', 'x', $x['payer'])))[0])->toBe('not_permitted@-');

    foreach (['manual', 'opening', 'sale'] as $type) {
        $entry = CashSeed::entry($x['periods'][3], '2026-03-10', [[$x['bank'], '1.0000', '0.0000'], [$x['equity'], '0.0000', '1.0000']], 'posted', ['source_type' => $type, 'source_id' => strtoupper((string) Str::ulid()), 'source_purpose' => 'payment']);

        expect(qexTry(fn () => $reverse($entry))[0])->toBe('ok', $type);
    }
});

it('refuses the journal reversal of a payment entry already reversed too, and its reversal entry is not reversible by hand (AC-70, AC-50)', function () {
    $x = qcdWorld();
    $view = qexReverse($x['reverser'], ['expense_payment_id' => $x['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);
    $reverse = fn (string $entry) => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entry, '2026-03-26', 'oops', $x['journalActor']));
    $before = qexSnapshot();

    expect(qexTry(fn () => $reverse($x['entry']))[0])->toBe('reversal_owned_by_source@entry_id')
        ->and(qexTry(fn () => $reverse((string) $view->reversalEntryId))[0])->not->toBe('ok')
        ->and(qexSnapshot())->toBe($before);
});
