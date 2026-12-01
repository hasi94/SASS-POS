<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionWriteFailed;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriteFailed;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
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
| QA T-046 - nothing free-form leaves by an audit row, a log line, a refusal, an
| entry or an error (AC-62, AC-64), written from the spec
|--------------------------------------------------------------------------
|
| A sentinel description, reference and reason go through the whole life of an
| expense and its payment, and through failing writes injected as triggers on
| every table the task writes. A sentinel is longer than 15 characters (a trace
| prints the first 15 of a string argument), so the part after those 15 characters
| is what is scanned for: it can only come from a message that carries the whole
| value.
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

const QSX_DESCRIPTION = "SENTDESC-0046-PAYEE-ACME'Q-9";
const QSX_REFERENCE = 'SENTREF-0046-INVOICE-77';
const QSX_REASON = 'SENTREASON-0046-DUPLICATE-ENTRY';
const QSX_NAME = 'SENTNAME-0046-CATEGORY-LONG';

/**
 * Everything one throwable and its previous chain say.
 */
function qsxEverything(Throwable $thrown): string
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
 * What the application's handler logs and renders for a throwable.
 *
 * @return array<string, string>
 */
function qsxHandlerOutput(Throwable $thrown): array
{
    $logged = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $context = [];

        foreach ($event->context as $key => $value) {
            $context[$key] = $value instanceof Throwable ? qsxEverything($value) : $value;
        }

        $logged[] = $event->message.' '.json_encode($context);
    });

    $handler = app(ExceptionHandler::class);
    $handler->report($thrown);
    $out = ['log' => implode("\n", $logged)];

    foreach ([false, true] as $debug) {
        config(['app.debug' => $debug]);

        $request = Request::create('/finance/expenses', 'POST');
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
function qsxAssertClean(array $sinks, array $tails, string $label): void
{
    foreach ($sinks as $name => $content) {
        foreach ($tails as $tail) {
            Assert::assertStringNotContainsString($tail, $content, "{$label}: [{$tail}] is in the {$name}");
            Assert::assertStringNotContainsString(trim((string) json_encode($tail), '"'), $content, "{$label}: the JSON form of [{$tail}] is in the {$name}");
        }
    }
}

function qsxTrigger(string $name, string $event, string $table, string $when = ''): void
{
    FinanceSeed::connection()->unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} {$when} BEGIN SELECT RAISE(ABORT, 'forced failure'); END;");
}

/**
 * The 15-character head is what a trace may print; only the tail proves a whole value leaked.
 *
 * @return list<string>
 */
function qsxTails(): array
{
    return array_map(static fn (string $s): string => substr($s, 15), [QSX_DESCRIPTION, QSX_REFERENCE, QSX_REASON, QSX_NAME]);
}

function qsxCaught(callable $call): Throwable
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
function qsxAuditText(): string
{
    return implode("\n", FinanceSeed::connection()->table('audit_logs')->get()->map(
        static fn (object $row): string => implode("\n", array_map(static fn (mixed $value): string => (string) $value, (array) $row)),
    )->all());
}

/**
 * Every column of every row of the tables where caller text must not be, one string.
 *
 * @param  list<string>  $tables
 */
function qsxTablesText(array $tables): string
{
    $text = [];

    foreach ($tables as $table) {
        foreach (FinanceSeed::connection()->table($table)->get() as $row) {
            $text[] = $table.': '.json_encode((array) $row);
        }
    }

    return implode("\n", $text);
}

it('keeps the description out of every audit row, entry, line, movement description and log line, and the bank details out of every view, through a whole life (AC-62, AC-64)', function () {
    $x = qexWorld();
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faBank'])->update([
        'account_no' => 'SENTACCT-0046-9988776655', 'iban' => 'SENTIBAN-0046-GB00-1234', 'swift' => 'SENTSWIFT-0046-X', 'bank_name' => 'SENTBANKNAME-0046-NATIONAL',
    ]);
    $category = qexCategory($x, 'RENT', ['name' => QSX_NAME]);
    $logged = [];
    $views = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $refusals = [];
    $capture = static function (callable $call) use (&$refusals, &$views): void {
        try {
            $result = $call();
            $views[] = json_encode($result instanceof ExpenseView ? $result->toArray() : []);
        } catch (FinanceRefused $refused) {
            $refusals[] = $refused->getMessage().' '.json_encode($refused->context);
        }
    };

    $record = qexRecordBody($x, $category, ['description' => QSX_DESCRIPTION, 'reference' => QSX_REFERENCE]);
    $capture(fn () => qexRecord($x['recorder'], $record));
    $capture(fn () => qexRecord($x['recorder'], $record));
    $capture(fn () => qexRecord($x['recorder'], [...$record, 'description' => QSX_DESCRIPTION.'x']));
    // One expense takes the decisions: refused self-approval, a rejection, and the refusals after it.
    $capture(fn () => qexApprove($x['recorderApprover'], $record['expense_id']));
    $capture(fn () => qexReject($x['approver'], $record['expense_id'], QSX_REASON));
    $capture(fn () => qexApprove($x['approver'], $record['expense_id']));
    $capture(fn () => qexReject($x['approver'], $record['expense_id'], QSX_REASON.'2'));
    $capture(fn () => qexCancel($x['canceller'], $record['expense_id'], QSX_REASON));

    // Another is approved, paid, refused and replayed, reversed, refused and replayed.
    $second = qexRecordBody($x, $category, ['description' => QSX_DESCRIPTION, 'reference' => QSX_REFERENCE]);
    $capture(fn () => qexRecord($x['recorder'], $second));
    $capture(fn () => qexApprove($x['approver'], $second['expense_id']));
    $pay = qexPayBody($second['expense_id'], $x['faBank'], ['reference' => QSX_REFERENCE]);
    $capture(fn () => qexPay($x['payer'], $pay));
    $capture(fn () => qexPay($x['payer'], $pay));
    $capture(fn () => qexPay($x['payer'], [...$pay, 'reference' => QSX_REFERENCE.'2']));
    $capture(fn () => qexCancel($x['canceller'], $second['expense_id'], QSX_REASON));
    $reverse = ['expense_payment_id' => $pay['expense_payment_id'], 'reversal_date' => '2026-03-20', 'reason' => QSX_REASON];
    $capture(fn () => qexReverse($x['reverser'], $reverse));
    $capture(fn () => qexReverse($x['reverser'], $reverse));
    $capture(fn () => qexReverse($x['reverser'], [...$reverse, 'reason' => QSX_REASON.'2']));
    $capture(fn () => qexPay($x['payer'], qexPayBody($second['expense_id'], $x['faBank'], ['reference' => QSX_REFERENCE])));

    // Over-sized free text is refused without echoing it.
    $capture(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['description' => str_repeat('D', 501)])));
    $capture(fn () => qexCreateCategory($x['manager'], ['code' => 'N1', 'name' => QSX_NAME.str_repeat('N', 150), 'account_id' => $x['operating']]));

    $tails = qsxTails();
    $sinks = [
        'audit rows' => qsxAuditText(),
        'log lines' => implode("\n", $logged),
        'refusals' => implode("\n", $refusals),
        'journal entries and lines' => qsxTablesText(['journal_entries', 'journal_lines']),
        'bank transactions descriptions' => implode("\n", FinanceSeed::connection()->table('bank_transactions')->pluck('description')->all()),
    ];

    // The description is the one thing no table but the expense itself may hold; the name only in its category and the audit rows.
    foreach ([substr(QSX_DESCRIPTION, 15)] as $tail) {
        foreach (['audit rows', 'log lines', 'refusals', 'journal entries and lines', 'bank transactions descriptions'] as $sink) {
            Assert::assertStringNotContainsString($tail, $sinks[$sink], "the description is in the {$sink}");
        }
    }

    // The reference and the reason may be on the payment, the movement and the audit rows, never in an entry, a log line or a refusal.
    foreach ([substr(QSX_REFERENCE, 15), substr(QSX_REASON, 15)] as $tail) {
        foreach (['log lines', 'refusals', 'journal entries and lines', 'bank transactions descriptions'] as $sink) {
            Assert::assertStringNotContainsString($tail, $sinks[$sink], "caller text is in the {$sink}");
        }
    }

    foreach (['SENTACCT', 'SENTIBAN', 'SENTSWIFT', 'SENTBANKNAME'] as $detail) {
        foreach ([...$views, qsxAuditText(), implode("\n", $logged), implode("\n", $refusals)] as $out) {
            Assert::assertStringNotContainsString($detail, $out, "the bank detail {$detail} is out");
        }
    }

    // The audit rows carry the category's name but never the expense description.
    expect(qsxAuditText())->not->toContain(substr(QSX_DESCRIPTION, 15))
        ->and(count($views))->toBeGreaterThan(8);
});

// ------------------------------------------------------------------ failing writes

it('leaks no description, reference, reason or name through a failing write of any table the task writes, as the sanitized failure of its writer, and rolls the request back (AC-64)', function (string $label, string $table, string $event, string $when, string $step, string $class) {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT', ['name' => QSX_NAME]);

    // The state the failing step starts from.
    $record = qexRecordBody($x, $category, ['description' => QSX_DESCRIPTION, 'reference' => QSX_REFERENCE]);
    $paymentId = '01HZ0000000000000000000P46';

    if ($step !== 'record' && $step !== 'create category') {
        qexRecord($x['recorder'], $record);
    }

    if (in_array($step, ['pay', 'reverse'], true)) {
        qexApprove($x['approver'], $record['expense_id']);
    }

    if ($step === 'reverse') {
        qexPay($x['payer'], qexPayBody($record['expense_id'], $x['faBank'], ['expense_payment_id' => $paymentId, 'reference' => QSX_REFERENCE]));
    }

    qsxTrigger('t046_qa_fail', $event, $table, $when);
    $before = qexSnapshot();

    $thrown = qsxCaught(fn () => match ($step) {
        'create category' => qexCreateCategory($x['manager'], ['code' => 'NEW1', 'name' => QSX_NAME, 'account_id' => $x['operating']]),
        'record' => qexRecord($x['recorder'], $record),
        'approve' => qexApprove($x['approver'], $record['expense_id']),
        'reject' => qexReject($x['approver'], $record['expense_id'], QSX_REASON),
        'cancel' => qexCancel($x['canceller'], $record['expense_id'], QSX_REASON),
        'pay' => qexPay($x['payer'], qexPayBody($record['expense_id'], $x['faBank'], ['expense_payment_id' => $paymentId, 'reference' => QSX_REFERENCE])),
        default => qexReverse($x['reverser'], ['expense_payment_id' => $paymentId, 'reversal_date' => '2026-03-20', 'reason' => QSX_REASON]),
    });

    qsxAssertClean(['the error and its chain' => qsxEverything($thrown)], qsxTails(), $label);
    qsxAssertClean(qsxHandlerOutput($thrown), qsxTails(), $label);

    // The error a writer of this task or of the movement table throws is its own sanitized class, not the framework's.
    expect($thrown)->toBeInstanceOf($class, $label)
        ->and($thrown)->not->toBeInstanceOf(FinanceRefused::class)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    FinanceSeed::connection()->unprepared('DROP TRIGGER t046_qa_fail');
    expect(qexSnapshot())->toBe($before, $label.': nothing was written');
})->with([
    'the category insert' => ['category insert', 'expense_categories', 'INSERT', '', 'create category', ExpenseWriteFailed::class],
    'the expense insert' => ['expense insert', 'expenses', 'INSERT', '', 'record', ExpenseWriteFailed::class],
    'the approval flip' => ['approve flip', 'expenses', 'UPDATE', '', 'approve', ExpenseWriteFailed::class],
    'the rejection flip' => ['reject flip', 'expenses', 'UPDATE', '', 'reject', ExpenseWriteFailed::class],
    'the cancellation flip' => ['cancel flip', 'expenses', 'UPDATE', '', 'cancel', ExpenseWriteFailed::class],
    'the payment insert' => ['payment insert', 'expense_payments', 'INSERT', '', 'pay', ExpenseWriteFailed::class],
    'the movement insert' => ['movement insert', 'bank_transactions', 'INSERT', '', 'pay', BankTransactionWriteFailed::class],
    'the expense flip to paid' => ['expense paid flip', 'expenses', 'UPDATE', '', 'pay', ExpenseWriteFailed::class],
    'the entry insert of a payment' => ['payment entry insert', 'journal_entries', 'INSERT', '', 'pay', QueryException::class],
    'the payment reversal flip' => ['payment reversal flip', 'expense_payments', 'UPDATE', '', 'reverse', ExpenseWriteFailed::class],
    'the movement reversal flip' => ['movement reversal flip', 'bank_transactions', 'UPDATE', '', 'reverse', BankTransactionWriteFailed::class],
    'the expense reversal flip' => ['expense reversal flip', 'expenses', 'UPDATE', '', 'reverse', ExpenseWriteFailed::class],
    'the entry insert of a reversal' => ['reversal entry insert', 'journal_entries', 'INSERT', '', 'reverse', QueryException::class],
]);

it('keeps a duplicate-key failure of each of the three writers recognisable by its kind and free of the bound text, in its message, string form, trace and whole chain (AC-64)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT', ['name' => 'Rent']);
    $record = qexRecordBody($x, $category, ['description' => QSX_DESCRIPTION, 'reference' => QSX_REFERENCE]);
    qexRecord($x['recorder'], $record);
    qexApprove($x['approver'], $record['expense_id']);
    qexPay($x['payer'], qexPayBody($record['expense_id'], $x['faBank'], ['reference' => QSX_REFERENCE]));

    $connection = FinanceSeed::connection();
    $expense = (array) $connection->table('expenses')->where('id', $record['expense_id'])->first();
    $payment = (array) $connection->table('expense_payments')->where('expense_id', $record['expense_id'])->first();
    $row = (array) $connection->table('expense_categories')->where('id', $category)->first();

    $attempts = [
        'expense' => fn () => app(ExpenseWriter::class)->insert([...$expense, 'description' => QSX_DESCRIPTION, 'reference' => QSX_REFERENCE]),
        'payment' => fn () => app(ExpensePaymentWriter::class)->insert([...$payment, 'reference' => QSX_REFERENCE]),
        'category' => fn () => app(ExpenseCategoryWriter::class)->insert([...$row, 'id' => strtoupper((string) Str::ulid()), 'name' => QSX_NAME]),
    ];

    foreach ($attempts as $label => $attempt) {
        $thrown = qsxCaught($attempt);

        expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class, $label)
            ->and($thrown instanceof UniqueConstraintViolationException ? $thrown->getBindings() : null)->toBe([], $label);

        qsxAssertClean(['the error and its chain' => qsxEverything($thrown)], qsxTails(), $label);
        qsxAssertClean(qsxHandlerOutput($thrown), qsxTails(), $label);
    }
});
