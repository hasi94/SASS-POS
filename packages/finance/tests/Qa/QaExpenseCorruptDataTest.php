<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetExpense\GetExpense;
use Flexipos\Finance\Features\GetExpense\GetExpenseHandler;
use Flexipos\Finance\Features\ListExpenses\ListExpenses;
use Flexipos\Finance\Features\ListExpenses\ListExpensesHandler;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-046 - corrupt data is an error, never a refusal and never a guess (AC-42),
| written from the spec
|--------------------------------------------------------------------------
|
| A payment whose entry is not exactly two lines (a debit then a credit on two
| accounts), whose movement is gone, or an entry that exists under the payment's key
| with no payment row: every read, replay and reversal raises a RuntimeException, and
| writes nothing. The list, which reads no line, still shows the row.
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
 * @return array{0: string, 1: ?Throwable}
 */
function qcrTry(callable $call): array
{
    try {
        $call();
    } catch (Throwable $thrown) {
        return [$thrown instanceof FinanceRefused ? 'refusal:'.$thrown->reason->value : ($thrown instanceof RuntimeException ? 'runtime' : $thrown::class), $thrown];
    }

    return ['ok', null];
}

/**
 * One paid expense and the ways its stored rows can be made wrong.
 *
 * @return array<string, mixed>
 */
function qcrPaid(): array
{
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $id = qexApproved($x, $category, '10');
    $payment = strtoupper((string) Str::ulid());
    $view = qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['expense_payment_id' => $payment]));

    return [...$x, 'category' => $category, 'expense' => $id, 'payment' => $payment, 'entry' => (string) $view->journalEntryId, 'movement' => (string) $view->bankTransactionId];
}

/**
 * Every operation that reads the stored payment, as `label => call`.
 *
 * @param  array<string, mixed>  $x
 * @return array<string, callable(): mixed>
 */
function qcrReaders(array $x): array
{
    return [
        'get' => fn () => app(GetExpenseHandler::class)->handle(new GetExpense($x['expense'], $x['viewer'])),
        'replay of the payment' => fn () => qexPay($x['payer'], qexPayBody($x['expense'], $x['faBank'], ['expense_payment_id' => $x['payment']])),
        'reversal' => fn () => qexReverse($x['reverser'], ['expense_payment_id' => $x['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'x']),
    ];
}

it('raises an error, never a refusal, on every read, replay and reversal when the payment\'s entry is not exactly its two lines, and writes nothing (AC-42)', function (string $label, callable $break) {
    $x = qcrPaid();
    $break($x);
    $before = qexSnapshot();

    foreach (qcrReaders($x) as $reader => $call) {
        [$outcome] = qcrTry($call);

        expect($outcome)->toBe('runtime', $label.' / '.$reader);
    }

    expect(qexSnapshot())->toBe($before);

    // The list reads no line: the row is still there.
    expect(app(ListExpensesHandler::class)->handle(new ListExpenses([], null, null, null, $x['viewer']))->rows)->toHaveCount(1);
})->with([
    'line 2 missing' => ['line 2 missing', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->delete()],
    'line 1 missing' => ['line 1 missing', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 1)->delete()],
    'both lines missing' => ['both lines missing', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->delete()],
    'a third line' => ['a third line', function (array $x): void {
        $line = (array) FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->first();
        FinanceSeed::connection()->table('journal_lines')->insert([...$line, 'id' => strtoupper((string) Str::ulid()), 'line_no' => 3]);
    }],
    'the credit first' => ['the credit first', function (array $x): void {
        $connection = FinanceSeed::connection();
        $connection->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 1)->update(['line_no' => 9]);
        $connection->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['line_no' => 1]);
        $connection->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 9)->update(['line_no' => 2]);
    }],
    'two debits' => ['two debits', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['debit' => '10.0000', 'credit' => '0.0000'])],
    'a both-sided second line' => ['a both-sided second line', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['debit' => '10.0000'])],
    'a zero second line' => ['a zero second line', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['credit' => '0.0000'])],
    'both lines on one account' => ['both lines on one account', fn (array $x) => FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['account_id' => $x['operating']])],
]);

it('raises an error when the payment names no movement, on every read and replay (AC-42)', function () {
    $x = qcrPaid();
    FinanceSeed::connection()->table('expense_payments')->where('id', $x['payment'])->update(['bank_transaction_id' => null]);
    $before = qexSnapshot();

    foreach (['get', 'replay of the payment'] as $reader) {
        expect(qcrTry(qcrReaders($x)[$reader])[0])->toBe('runtime', $reader);
    }

    expect(qexSnapshot())->toBe($before);
});

it('raises an error, with nothing written, when an entry exists under the payment\'s key and no payment row carries the id, for both answers of the posting service (AC-42)', function (bool $sameRequest) {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $id = qexApproved($x, $category, '10');
    $payment = strtoupper((string) Str::ulid());

    // The entry the payment would post, put there directly through the published contract: the same request is a replay for the
    // service, any other under the same key is a conflict.
    $request = new PostingRequest(
        'expense_payment', $payment, 'payment', '2026-03-15', $sameRequest ? 'Expense payment RENT' : 'Something else', null,
        [
            new PostingLine($x['operating'], '10.0000', '0', null, ['branch_id' => $x['branch']]),
            new PostingLine($x['bank'], '0', '10.0000', null, []),
        ],
        $x['payer'],
    );
    FinanceSeed::connection()->transaction(static fn () => app(PostingService::class)->post($request));
    $before = qexSnapshot();

    [$outcome] = qcrTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['expense_payment_id' => $payment])));

    expect($outcome)->toBe('runtime')
        ->and(qexSnapshot())->toBe($before)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with([[true], [false]]);

it('raises an error when the payment\'s ledger account is not the account its entry credits, or its entry is missing a line, on a reversal peek, writing nothing (AC-42, AC-48)', function () {
    $x = qcrPaid();
    FinanceSeed::connection()->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->update(['account_id' => $x['cash']]);
    $before = qexSnapshot();

    expect(qcrTry(fn () => qexReverse($x['reverser'], ['expense_payment_id' => $x['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'x']))[0])->toBe('runtime')
        ->and(qexSnapshot())->toBe($before);
});
