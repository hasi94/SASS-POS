<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionWriteFailed;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountWriteFailed;
use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use PDO;
use PDOException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| The two bank transaction writer operations on a failing database (T-043
| plan step B1; Ruling 9, AC-60, D-31; the T-042 BUG-1 shape)
|--------------------------------------------------------------------------
|
| A failed statement is raised by the framework as a QueryException whose
| message embeds the SQL with its bindings substituted, and the insert of a
| bank transaction binds its description, free text that may name a
| counterparty and is never audited. The writer replaces that exception with
| one that carries the SQLSTATE and the driver code only. What must survive the
| replacement is what the callers read off it: a duplicate key is still a
| UniqueConstraintViolationException, and a deadlock or a lock wait is still
| recognised by the framework's own concurrency detector, so the one retry
| still happens and an ordinary failure is not retried.
|
| The failures are injected under a real SQLite connection that fails the
| statement exactly where the PDO call would, so the framework builds the
| QueryException itself.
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

/** Over 15 characters, with a slash and a quote, as the plan names the sentinel. */
const BWF_SECRET = "SENTINEL-DESC/0043'x";

/**
 * The reversal reason the update binds. It is audited, so it is not a secret; it stands in for "a bound value" so the
 * statement text is checked. The reason is also the argument of the writer call, and a trace prints an argument cut at
 * 15 characters: the head below is the whole of it a trace can show, and the tail is only ever in the bound value, so a
 * leak of the binding is told from the argument and the whole of the throwable, trace included, can be scanned for it.
 */
const BWF_REASON_HEAD = 'REASON-0043-LED';

const BWF_REASON_TAIL = "GER/'q-TAIL-0043";

const BWF_REASON = BWF_REASON_HEAD.BWF_REASON_TAIL;

function bwfDriverError(string $sqlState, int $driverCode, string $driverMessage): PDOException
{
    $error = new class('SQLSTATE['.$sqlState.']: '.$driverMessage) extends PDOException
    {
        public function __construct(string $message)
        {
            parent::__construct($message);
        }

        public function state(string $state): void
        {
            $this->code = $state;
        }
    };

    $error->state($sqlState);
    $error->errorInfo = [$sqlState, $driverCode, $driverMessage];

    return $error;
}

function bwfDeadlock(): PDOException
{
    return bwfDriverError('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
}

function bwfLockWait(): PDOException
{
    return bwfDriverError('HY000', 1205, 'General error: 1205 Lock wait timeout exceeded; try restarting transaction');
}

function bwfLocked(): PDOException
{
    return bwfDriverError('HY000', 5, 'General error: 5 database is locked');
}

function bwfFailingConnection(PDOException $failure): Connection
{
    return new class($failure) extends SQLiteConnection
    {
        public function __construct(private readonly PDOException $failure)
        {
            parent::__construct(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'tenant']);
        }

        /**
         * @param  string  $query
         * @param  array<mixed>  $bindings
         */
        protected function runQueryCallback($query, $bindings, Closure $callback)
        {
            return parent::runQueryCallback($query, $bindings, function (): never {
                throw $this->failure;
            });
        }
    };
}

/**
 * @return array{0: BankTransactionWriter, 1: Connection}
 */
function bwfFailingWriter(PDOException $failure): array
{
    $connection = bwfFailingConnection($failure);

    $manager = new class(app(), app('db.factory'), $connection) extends DatabaseManager
    {
        public function __construct($app, $factory, private readonly Connection $fake)
        {
            parent::__construct($app, $factory);
        }

        public function connection($name = null)
        {
            return $this->fake;
        }
    };

    return [new BankTransactionWriter(new TenantConnection($manager, app('config'))), $connection];
}

/**
 * @return array<string, mixed>
 */
function bwfRow(): array
{
    return [
        'id' => '01JBWF000000000000000000A1', 'financial_account_id' => '01JBWF000000000000000000B1', 'type' => 'deposit',
        'transaction_date' => '2026-03-15', 'amount' => '10.0000', 'reference' => 'REF', 'contra_financial_account_id' => null,
        'description' => BWF_SECRET, 'status' => 'pending', 'journal_entry_id' => '01JBWF000000000000000000C1', 'transfer_id' => null,
        'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null,
        'created_by' => 'x', 'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
    ];
}

function bwfOperation(BankTransactionWriter $writer, string $operation): void
{
    $operation === 'insert'
        ? $writer->insertTransaction(bwfRow())
        : $writer->markTransactionReversed('01JBWF000000000000000000A1', '01JBWF000000000000000000D1', '2026-03-16', BWF_REASON, '01JBWF000000000000000000E1', '2026-11-10 11:00:00.000');
}

/**
 * Every message in the chain, the throwable's own string form (message and
 * trace), its error info and what a query exception would hand a logger.
 */
function bwfEverythingReadable(Throwable $thrown): string
{
    $text = [(string) $thrown];

    for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
        $text[] = $link->getMessage();

        if ($link instanceof PDOException) {
            $text[] = json_encode($link->errorInfo, JSON_THROW_ON_ERROR);
        }

        if ($link instanceof QueryException) {
            $text[] = $link->getSql().' '.json_encode($link->getBindings(), JSON_THROW_ON_ERROR);
        }
    }

    return implode("\n", $text);
}

/**
 * Runs the work and returns what it threw. Call arguments are put in the trace for the duration, whatever the ini file says
 * (`zend.exception_ignore_args` is on in a production ini), so the scans of the trace read what a development trace holds.
 */
function bwfCatch(Closure $work): Throwable
{
    $before = ini_set('zend.exception_ignore_args', '0');

    try {
        $work();
    } catch (Throwable $thrown) {
        return $thrown;
    } finally {
        ini_set('zend.exception_ignore_args', $before === false ? '' : $before);
    }

    Assert::fail('The write was expected to fail and succeeded.');
}

it('premise: the framework puts the bindings of a failed insert in the message of the exception it raises', function () {
    $raw = bwfCatch(fn () => bwfFailingConnection(bwfDeadlock())->table('bank_transactions')->insert(bwfRow()));

    expect($raw)->toBeInstanceOf(QueryException::class)->and($raw->getMessage())->toContain(BWF_SECRET);
});

it('raises no sentinel from a failed insert or flip, and no previous exception to carry one (AC-60)', function (string $operation) {
    [$writer] = bwfFailingWriter(bwfDeadlock());

    $thrown = bwfCatch(fn () => bwfOperation($writer, $operation));

    expect($thrown)->not->toBeInstanceOf(QueryException::class)
        ->and($thrown)->toBeInstanceOf(BankTransactionWriteFailed::class)
        ->and($thrown->getPrevious())->toBeNull();

    // The trace is scanned for both: the insert's row is printed as `Array`, and the update's reason is cut at 15 characters.
    $needle = $operation === 'insert' ? BWF_SECRET : BWF_REASON_TAIL;

    Assert::assertStringNotContainsString($needle, bwfEverythingReadable($thrown), "the bound value is readable from the failed {$operation}");
    Assert::assertStringNotContainsString(substr($needle, 0, 8), bwfEverythingReadable($thrown));
})->with(['insert', 'update']);

it('premise: the trace of a failed flip prints the head of the reason it was called with and not the tail, and the framework\'s own message carries the whole bound reason', function () {
    [$writer] = bwfFailingWriter(bwfDeadlock());

    $raw = bwfCatch(fn () => bwfFailingConnection(bwfDeadlock())->table('bank_transactions')->where('id', 'x')->update(['reversal_reason' => BWF_REASON]));
    $thrown = bwfCatch(fn () => bwfOperation($writer, 'update'));

    expect($raw->getMessage())->toContain(BWF_REASON_TAIL)
        ->and((string) $thrown)->toContain(BWF_REASON_HEAD);

    Assert::assertStringNotContainsString(BWF_REASON_TAIL, (string) $thrown);
});

it('names the operation, the SQLSTATE and the driver code of the failure and nothing else', function (string $operation) {
    [$writer] = bwfFailingWriter(bwfDeadlock());

    $thrown = bwfCatch(fn () => bwfOperation($writer, $operation));

    expect($thrown)->toBeInstanceOf(BankTransactionWriteFailed::class);

    assert($thrown instanceof BankTransactionWriteFailed);

    expect($thrown->operation)->toBe($operation)
        ->and($thrown->sqlState)->toBe('40001')
        ->and($thrown->driverCode)->toBe(1213)
        ->and($thrown->getMessage())->toContain('bank_transactions')->toContain($operation)->toContain('40001')->toContain('1213');

    foreach (['insert into', 'update `', 'Deadlock found', 'values'] as $driverOrSqlText) {
        Assert::assertStringNotContainsString($driverOrSqlText, $thrown->getMessage());
    }
})->with(['insert', 'update']);

it('is a class of its own, not the financial account failure', function () {
    [$writer] = bwfFailingWriter(bwfDeadlock());

    expect(bwfCatch(fn () => bwfOperation($writer, 'insert')))->not->toBeInstanceOf(FinancialAccountWriteFailed::class);
});

it('keeps a duplicate key a UniqueConstraintViolationException with no statement, no bindings and no sentinel', function () {
    $failure = bwfDriverError('23000', 19, 'Integrity constraint violation: 19 UNIQUE constraint failed: bank_transactions.id');
    [$writer] = bwfFailingWriter($failure);

    $thrown = bwfCatch(fn () => bwfOperation($writer, 'insert'));

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

    assert($thrown instanceof UniqueConstraintViolationException);

    expect($thrown->getBindings())->toBe([])
        ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBeFalse();

    Assert::assertStringNotContainsString('SENTINEL', bwfEverythingReadable($thrown));
});

it('keeps a deadlock, a lock wait and a locked database recognisable to the concurrency detector, and nothing else', function (PDOException $failure, bool $retryable) {
    [$writer] = bwfFailingWriter($failure);

    $thrown = bwfCatch(fn () => bwfOperation($writer, 'update'));

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBe($retryable);

    Assert::assertStringNotContainsString(BWF_REASON_TAIL, bwfEverythingReadable($thrown));
})->with([
    'deadlock, SQLSTATE 40001' => [fn () => bwfDeadlock(), true],
    'lock wait timeout, 1205' => [fn () => bwfLockWait(), true],
    'database is locked, 5' => [fn () => bwfLocked(), true],
    'a dropped connection is not a concurrency error' => [fn () => bwfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), false],
    'a value too long is not one either' => [fn () => bwfDriverError('22001', 1406, 'String data, right truncated: 1406 Data too long for column \'description\' at row 1'), false],
]);

it('runs the transaction twice on a deadlock, a lock wait or a locked database, and once on an ordinary failure (the one retry survives)', function (PDOException $failure, int $starts, string $operation) {
    [$writer, $connection] = bwfFailingWriter($failure);
    $attempts = 0;

    $thrown = bwfCatch(function () use ($writer, $connection, &$attempts, $operation): void {
        $connection->transaction(function () use ($writer, &$attempts, $operation): void {
            $attempts++;

            bwfOperation($writer, $operation);
        }, 2);
    });

    expect($attempts)->toBe($starts)->and($thrown)->toBeInstanceOf(BankTransactionWriteFailed::class);

    Assert::assertStringNotContainsString($operation === 'insert' ? 'SENTINEL' : BWF_REASON_TAIL, bwfEverythingReadable($thrown));
})->with([
    'deadlock, insert' => [fn () => bwfDeadlock(), 2, 'insert'],
    'lock wait, insert' => [fn () => bwfLockWait(), 2, 'insert'],
    'locked, update' => [fn () => bwfLocked(), 2, 'update'],
    'deadlock, update' => [fn () => bwfDeadlock(), 2, 'update'],
    'ordinary, insert' => [fn () => bwfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), 1, 'insert'],
    'ordinary, update' => [fn () => bwfDriverError('22001', 1406, 'Data too long'), 1, 'update'],
]);

it('wraps nothing that is not a database failure: a LogicException passes through untouched', function () {
    [$writer] = bwfFailingWriter(bwfDeadlock());

    $row = bwfRow();
    $row['type'] = 'transfer_out';

    expect(fn () => $writer->insertTransaction($row))->toThrow(\LogicException::class);
});
