<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PDOException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-043 - AC-59, AC-60, AC-61: nothing free-form or secret leaves by an audit
| row, a log line, a refusal or an error
|--------------------------------------------------------------------------
|
| The description is free text that is deliberately not audited; the reference
| and the reversal reason may be audited and nothing else. A sentinel is longer
| than 15 characters (a trace prints the first 15 of a string argument), so the
| part after those 15 characters is what is scanned for: it can only come from a
| message that carries the whole value.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-bank-transaction-fixture.php';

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

const QBS_DESCRIPTION = "SENTDESC-0043-PAYEE-ACME'Q-9";
const QBS_REFERENCE = 'SENTREF-0043-INVOICE-77';
const QBS_REASON = 'SENTREASON-0043-DUPLICATE-ENTRY';
const QBS_BANK = ['account_no' => 'SENTACCT-0043-9988776655', 'iban' => 'SENTIBAN-0043-GB00-1234', 'swift' => 'SENTSWIFT-0043-X'];

/**
 * The part of a sentinel after the 15 characters a trace may print.
 */
function qbsTail(string $sentinel): string
{
    return substr($sentinel, 15);
}

/**
 * Everything one throwable and its previous chain say.
 */
function qbsEverything(Throwable $thrown): string
{
    $parts = [];

    for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
        $parts[] = $link::class;
        $parts[] = $link->getMessage();
        $parts[] = (string) $link;
        $parts[] = $link->getTraceAsString();
        $parts[] = (string) $link->getCode();

        if ($link instanceof QueryException) {
            $parts[] = $link->getSql();
            $parts[] = (string) json_encode($link->getBindings());
        }

        if ($link instanceof PDOException) {
            $parts[] = (string) json_encode($link->errorInfo);
        }
    }

    return implode("\n", $parts);
}

/**
 * What the application's handler logs and renders for the throwable.
 *
 * @return array<string, string>
 */
function qbsHandlerOutput(Throwable $thrown): array
{
    $logged = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $context = [];

        foreach ($event->context as $key => $value) {
            $context[$key] = $value instanceof Throwable ? qbsEverything($value) : $value;
        }

        $logged[] = $event->message.' '.json_encode($context);
    });

    $handler = app(ExceptionHandler::class);
    $handler->report($thrown);

    $out = ['log' => implode("\n", $logged)];

    foreach ([false, true] as $debug) {
        config(['app.debug' => $debug]);

        $request = Request::create('/finance/bank-transactions', 'POST');
        $request->headers->set('Accept', 'application/json');

        $out['render debug='.($debug ? 'on' : 'off')] = (string) $handler->render($request, $thrown)->getContent();
    }

    config(['app.debug' => false]);

    return $out;
}

/**
 * @param  array<string, string>  $sinks
 * @param  list<string>  $tails
 */
function qbsAssertClean(array $sinks, array $tails, string $label): void
{
    foreach ($sinks as $name => $content) {
        foreach ($tails as $tail) {
            Assert::assertStringNotContainsString($tail, $content, "{$label}: [{$tail}] is in the {$name}");
            Assert::assertStringNotContainsString(trim((string) json_encode($tail), '"'), $content, "{$label}: the JSON form of [{$tail}] is in the {$name}");
        }
    }
}

function qbsTrigger(string $name, string $event, string $table, string $message = 'forced failure'): void
{
    FinanceSeed::connection()->unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} BEGIN SELECT RAISE(ABORT, '{$message}'); END;");
}

function qbsCaught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $caught) {
        return $caught;
    }

    Assert::fail('The call was expected to fail and succeeded.');
}

/**
 * Every column of every audit row, one string.
 */
function qbsAuditText(): string
{
    return implode("\n", FinanceSeed::connection()->table('audit_logs')->get()->map(
        static fn (object $row): string => implode("\n", array_map(static fn (mixed $value): string => (string) $value, (array) $row)),
    )->all());
}

// ------------------------------------------------------------------ the sinks of a whole life

it('keeps the description out of every audit row, log line, refusal and bank detail out of every output, through post, replay, conflict, refusals, reversal and reads (AC-59, AC-60, AC-21)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(QBS_BANK + ['bank_name' => 'SENTBANKNAME-0043-NATIONAL', 'branch_name' => 'SENTBRANCH-0043-MAIN']);
    $viewer = FinanceSeed::actor('qbs-view', FinancePermissions::CASH_VIEW);
    $reverser = FinanceSeed::actor('qbs-rev', FinancePermissions::CASH_REVERSE);
    $logged = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $refusals = [];
    $views = [];
    $capture = static function (callable $call) use (&$refusals): void {
        [, $thrown] = qbtTry($call);

        if ($thrown instanceof Throwable) {
            $refusals[] = $thrown->getMessage().' '.json_encode($thrown instanceof FinanceRefused ? $thrown->context : []);
        }
    };

    $body = qbtBody($x, ['type' => 'bank_charge', 'counter_account_id' => $x['expense'], 'amount' => '4', 'reference' => QBS_REFERENCE, 'description' => QBS_DESCRIPTION]);
    $views[] = qbtPost($x['transact'], $body);
    $views[] = qbtPost($x['transact'], $body);

    $texts = ['description' => QBS_DESCRIPTION, 'reference' => QBS_REFERENCE];
    $capture(fn () => qbtPost($x['transact'], array_merge($body, ['amount' => '5'])));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['type' => 'cash_in'] + $texts)));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['counter_account_id' => $x['w']['bank']] + $texts)));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['type' => 'withdrawal', 'amount' => '100000', 'counter_account_id' => $x['loan']] + $texts)));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['transaction_date' => '2031-01-01'] + $texts)));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['amount' => 'x'] + $texts)));
    $capture(fn () => qbtPost($x['transact'], qbtBody($x, ['financial_account_id' => strtoupper((string) Str::ulid())] + $texts)));
    $capture(fn () => qbtPost($viewer, qbtBody($x, $texts)));

    $request = ['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => QBS_REASON];
    $views[] = app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($request, $reverser));
    $views[] = app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($request, $reverser));
    $capture(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['reason' => 'other'] + $request, $reverser)));
    $capture(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => strtoupper((string) Str::ulid())] + $request, $reverser)));
    $views[] = app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($body['bank_transaction_id'], $viewer));
    $page = app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($x['bank'], [], 200, null, null, $viewer));

    $outputs = implode("\n", array_map(static fn ($view): string => (string) json_encode($view->toArray()), $views)).json_encode(array_map(static fn ($row): array => $row->toArray(), $page->rows));
    $audit = qbsAuditText();
    $log = implode("\n", $logged);
    $refused = implode("\n", $refusals);

    // The harness can see what it scans for: the audit row carries the reference and the reversal reason, the view the description.
    Assert::assertStringContainsString(qbsTail(QBS_REFERENCE), $audit);
    Assert::assertStringContainsString(qbsTail(QBS_REASON), $audit);
    Assert::assertStringContainsString(qbsTail(QBS_DESCRIPTION), $outputs);
    Assert::assertNotSame('', $refused);

    // The description is in no audit row, log line or refusal; the reference and the reason are in no log line or refusal.
    qbsAssertClean(['audit' => $audit, 'log' => $log, 'refusals' => $refused], [qbsTail(QBS_DESCRIPTION)], 'description');
    qbsAssertClean(['log' => $log, 'refusals' => $refused], [qbsTail(QBS_REFERENCE)], 'reference');
    qbsAssertClean(['log' => $log], [qbsTail(QBS_REASON)], 'reason');

    // No bank detail of the financial account anywhere: not in an audit row, a log line, a refusal, a view or a list row.
    foreach ([...array_values(QBS_BANK), 'SENTBANKNAME-0043-NATIONAL', 'SENTBRANCH-0043-MAIN'] as $detail) {
        qbsAssertClean(['audit' => $audit, 'log' => $log, 'refusals' => $refused, 'outputs' => $outputs], [substr($detail, 0, 12)], 'bank detail');
    }

    // Exactly four audit rows: the journal's and the transaction's for the post, and the same pair for the one reversal; none for a refusal, a replay or a read (AC-61).
    $actions = $connection->table('audit_logs')->pluck('action')->all();
    sort($actions);

    expect($actions)->toBe(['bank_transaction_posted', 'bank_transaction_reversed', 'journal_entry_posted', 'journal_entry_reversed']);
});

// ------------------------------------------------------------------ failing writes

it('keeps the description, the reference and the amount out of the error a failing movement insert raises, and rolls everything back (AC-60, AC-22)', function () {
    $x = qbtWorld();
    $state = cashState();
    qbsTrigger('qa_fail_btx_insert', 'INSERT', 'bank_transactions');

    $thrown = qbsCaught(fn () => qbtPost($x['transact'], qbtBody($x, ['reference' => QBS_REFERENCE, 'description' => QBS_DESCRIPTION, 'amount' => '12.3456'])));

    Assert::assertNull($thrown->getPrevious(), 'a previous exception is carried');
    Assert::assertStringContainsString('bank_transactions', $thrown->getMessage());
    Assert::assertStringContainsString('insert', $thrown->getMessage());
    Assert::assertNotInstanceOf(FinanceRefused::class, $thrown);

    qbsAssertClean(['everything' => qbsEverything($thrown)] + qbsHandlerOutput($thrown), [qbsTail(QBS_DESCRIPTION), qbsTail(QBS_REFERENCE), '12.3456'], 'insert');

    expect(cashState())->toBe($state)->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('keeps the reversal reason and the stored description out of the error a failing reversal flip raises, and leaves the entry and the movement as they were (AC-60, AC-22)', function () {
    $x = qbtWorld();
    $reverser = FinanceSeed::actor('qbs-rev2', FinancePermissions::CASH_REVERSE);
    $body = qbtBody($x, ['reference' => QBS_REFERENCE, 'description' => QBS_DESCRIPTION]);
    qbtPost($x['transact'], $body);
    $state = cashState();
    qbsTrigger('qa_fail_btx_update', 'UPDATE', 'bank_transactions');

    $thrown = qbsCaught(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => QBS_REASON], $reverser)));

    Assert::assertNull($thrown->getPrevious(), 'a previous exception is carried');
    Assert::assertStringContainsString('bank_transactions', $thrown->getMessage());
    Assert::assertStringContainsString('update', $thrown->getMessage());
    Assert::assertNotInstanceOf(FinanceRefused::class, $thrown);

    qbsAssertClean(['everything' => qbsEverything($thrown)] + qbsHandlerOutput($thrown), [qbsTail(QBS_REASON), qbsTail(QBS_DESCRIPTION), qbsTail(QBS_REFERENCE)], 'update');

    expect(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('id', $body['bank_transaction_id'])->value('status'))->toBe('pending')
        ->and(FinanceSeed::connection()->table('journal_entries')->where('source_id', $body['bank_transaction_id'])->value('status'))->toBe('posted')
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('retries a failing write once when it was a deadlock or a lock wait, never otherwise, and the final error is still clean (AC-60, AC-32)', function (string $phrase, int $begins) {
    $x = qbtWorld();
    $state = cashState();
    qbsTrigger('qa_fail_btx_retry', 'INSERT', 'bank_transactions', $phrase);
    $topLevel = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$topLevel): void {
        if ($event->connection->transactionLevel() === 1) {
            $topLevel++;
        }
    });

    $thrown = qbsCaught(fn () => qbtPost($x['transact'], qbtBody($x, ['description' => QBS_DESCRIPTION, 'reference' => QBS_REFERENCE])));

    expect($topLevel)->toBe($begins)->and(cashState())->toBe($state);

    qbsAssertClean(['everything' => qbsEverything($thrown)], [qbsTail(QBS_DESCRIPTION), qbsTail(QBS_REFERENCE)], $phrase);
})->with([
    'a deadlock' => ['Deadlock found when trying to get lock; try restarting transaction', 2],
    'a lock wait' => ['Lock wait timeout exceeded; try restarting transaction', 2],
    'an ordinary failure' => ['disk image is malformed', 1],
]);
