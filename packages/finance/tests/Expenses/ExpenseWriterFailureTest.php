<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Expenses;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionWriteFailed;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseWriteFailed;
use Flexipos\Finance\Expenses\ExpenseWriter;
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
| Every statement of the three expense writers on a failing database
| (T-046 plan step C1; Ruling 13, AC-64, D-18; the `BankTransactionWriter
| FailureTest` harness)
|--------------------------------------------------------------------------
|
| A failed statement is raised by the framework as a QueryException whose
| message embeds the SQL with its bindings substituted, and these writers bind
| names, descriptions, references and reasons: free text that is deliberately
| not audited. Each writer replaces that exception with one that carries the
| table, the operation, the SQLSTATE and the driver code only. What must survive
| the replacement is what the callers read off it: a duplicate key is still a
| UniqueConstraintViolationException, and a deadlock or a lock wait is still
| recognised by the framework's own concurrency detector, so the one retry still
| happens and an ordinary failure is not retried.
|
| The failures are injected under a real SQLite connection that fails the
| statement exactly where the PDO call would, so the framework builds the
| QueryException itself. Every operation is given a secret made of a 15-character
| head and a tail: a trace prints a string argument cut at 15 characters, so the
| tail is only ever in the bound value, and the whole of the throwable, trace
| included, can be scanned for it.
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

/** The first 15 characters of every secret: all a trace can print of a string argument. */
const EWF_HEAD = 'SENTINEL-0046-H';

/** The rest: with a slash and a quote, as the plan names the sentinel. */
const EWF_TAIL = "ED/'tail-secret-0046";

const EWF_SECRET = EWF_HEAD.EWF_TAIL;

function ewfDriverError(string $sqlState, int $driverCode, string $driverMessage): PDOException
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

function ewfDeadlock(): PDOException
{
    return ewfDriverError('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
}

function ewfLockWait(): PDOException
{
    return ewfDriverError('HY000', 1205, 'General error: 1205 Lock wait timeout exceeded; try restarting transaction');
}

function ewfLocked(): PDOException
{
    return ewfDriverError('HY000', 5, 'General error: 5 database is locked');
}

function ewfFailingConnection(PDOException $failure): Connection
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
 * The three writers over a connection that fails every statement with `$failure`.
 *
 * @return array{0: array{category: ExpenseCategoryWriter, expense: ExpenseWriter, payment: ExpensePaymentWriter}, 1: Connection}
 */
function ewfFailingWriters(PDOException $failure): array
{
    $connection = ewfFailingConnection($failure);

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

    $tenant = new TenantConnection($manager, app('config'));

    return [[
        'category' => new ExpenseCategoryWriter($tenant),
        'expense' => new ExpenseWriter($tenant),
        'payment' => new ExpensePaymentWriter($tenant),
    ], $connection];
}

/**
 * Every statement the three writers can send, as `name => [table, operation, call]`. Each call puts the secret in
 * the free text the statement binds (the row of an insert prints as `Array`, an argument is cut at 15 characters),
 * or, where the statement binds none, in the actor id or the time, which are bound all the same.
 *
 * @return array<string, array{0: string, 1: string, 2: Closure(array<string, object>, string): mixed}>
 */
function ewfOperations(): array
{
    $id = '01JEWF000000000000000000A1';
    $now = '2026-11-10 11:00:00.000';

    return [
        'category insert' => ['expense_categories', 'insert', fn (array $w, string $secret) => $w['category']->insert([
            'id' => $id, 'code' => 'RENT', 'name' => $secret, 'account_id' => $id, 'is_active' => true, 'created_by' => null,
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ])],
        'category update' => ['expense_categories', 'update', fn (array $w, string $secret) => $w['category']->update($id, ['name' => $secret], $now)],
        'category set_active' => ['expense_categories', 'set_active', fn (array $w, string $secret) => $w['category']->setActive($id, false, $secret)],
        'category soft_delete' => ['expense_categories', 'soft_delete', fn (array $w, string $secret) => $w['category']->softDelete($id, $secret)],
        'expense insert' => ['expenses', 'insert', fn (array $w, string $secret) => $w['expense']->insert([
            'id' => $id, 'category_id' => $id, 'branch_id' => $id, 'expense_date' => '2026-03-10', 'amount' => '1.0000', 'reference' => $secret,
            'description' => $secret, 'status' => 'submitted', 'created_by' => $id, 'created_at' => $now, 'updated_at' => $now,
        ])],
        'expense approve' => ['expenses', 'approve', fn (array $w, string $secret) => $w['expense']->approve($id, $secret, $now)],
        'expense reject' => ['expenses', 'reject', fn (array $w, string $secret) => $w['expense']->reject($id, $id, $secret, $now)],
        'expense cancel' => ['expenses', 'cancel', fn (array $w, string $secret) => $w['expense']->cancel($id, ExpenseStatus::Approved, $id, $secret, $now)],
        'expense mark_paid' => ['expenses', 'mark_paid', fn (array $w, string $secret) => $w['expense']->markPaid($id, $secret)],
        'expense mark_reversed' => ['expenses', 'mark_reversed', fn (array $w, string $secret) => $w['expense']->markReversed($id, $secret)],
        'payment insert' => ['expense_payments', 'insert', fn (array $w, string $secret) => $w['payment']->insert([
            'id' => $id, 'expense_id' => $id, 'financial_account_id' => $id, 'payment_date' => '2026-03-15', 'amount' => '1.0000',
            'reference' => $secret, 'status' => 'paid', 'created_at' => $now, 'updated_at' => $now,
        ])],
        'payment mark_reversed' => ['expense_payments', 'mark_reversed', fn (array $w, string $secret) => $w['payment']->markReversed($id, $id, '2026-03-16', $secret, $id, $now)],
    ];
}

/**
 * Every message in the chain, the throwable's own string form (message and
 * trace), its error info and what a query exception would hand a logger.
 */
function ewfEverythingReadable(Throwable $thrown): string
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
function ewfCatch(Closure $work): Throwable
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

/**
 * Every operation name as a one-argument dataset row.
 *
 * @return array<string, array{0: string}>
 */
function ewfNames(): array
{
    $names = array_keys(ewfOperations());

    return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
}

it('premise: the framework puts the bindings of a failed insert in the message of the exception it raises', function () {
    $raw = ewfCatch(fn () => ewfFailingConnection(ewfDeadlock())->table('expenses')->insert(['description' => EWF_SECRET]));

    expect($raw)->toBeInstanceOf(QueryException::class)->and($raw->getMessage())->toContain(EWF_SECRET);
});

it('premise: a trace prints the head of a string argument and not its tail', function () {
    [$writers] = ewfFailingWriters(ewfDeadlock());

    $thrown = ewfCatch(fn () => $writers['expense']->reject('01JEWF000000000000000000A1', '01JEWF000000000000000000A1', EWF_SECRET, '2026-11-10 11:00:00.000'));

    expect((string) $thrown)->toContain(EWF_HEAD);

    Assert::assertStringNotContainsString(EWF_TAIL, (string) $thrown);
});

it('raises no secret from any failed statement, and no previous exception to carry one (AC-64)', function (string $name) {
    [$table, $operation, $call] = ewfOperations()[$name];
    [$writers] = ewfFailingWriters(ewfDeadlock());

    $thrown = ewfCatch(fn () => $call($writers, EWF_SECRET));

    expect($thrown)->not->toBeInstanceOf(QueryException::class)
        ->and($thrown)->toBeInstanceOf(ExpenseWriteFailed::class)
        ->and($thrown->getPrevious())->toBeNull();

    Assert::assertStringNotContainsString(EWF_TAIL, ewfEverythingReadable($thrown), "{$name}: the bound value is readable");
    Assert::assertStringNotContainsString(substr(EWF_TAIL, 0, 8), ewfEverythingReadable($thrown), "{$name}: the bound value is readable");
})->with(ewfNames());

it('names the table, the operation, the SQLSTATE and the driver code of the failure and nothing else', function (string $name) {
    [$table, $operation, $call] = ewfOperations()[$name];
    [$writers] = ewfFailingWriters(ewfDeadlock());

    $thrown = ewfCatch(fn () => $call($writers, EWF_SECRET));

    expect($thrown)->toBeInstanceOf(ExpenseWriteFailed::class);

    assert($thrown instanceof ExpenseWriteFailed);

    expect($thrown->table)->toBe($table)
        ->and($thrown->operation)->toBe($operation)
        ->and($thrown->sqlState)->toBe('40001')
        ->and($thrown->driverCode)->toBe(1213)
        ->and($thrown->getMessage())->toContain($table)->toContain($operation)->toContain('40001')->toContain('1213');

    foreach (['insert into', 'update `', 'update "', 'Deadlock found', 'values'] as $driverOrSqlText) {
        Assert::assertStringNotContainsString($driverOrSqlText, $thrown->getMessage());
    }
})->with(ewfNames());

it('is a class of its own, not the movement failure', function () {
    [$writers] = ewfFailingWriters(ewfDeadlock());

    expect(ewfCatch(fn () => ewfOperations()['expense insert'][2]($writers, EWF_SECRET)))->not->toBeInstanceOf(BankTransactionWriteFailed::class);
});

it('keeps a duplicate key on an insert a UniqueConstraintViolationException with no statement, no bindings and no secret', function (string $name) {
    $failure = ewfDriverError('23000', 19, 'Integrity constraint violation: 19 UNIQUE constraint failed: expenses.id');
    [$writers] = ewfFailingWriters($failure);

    $thrown = ewfCatch(fn () => ewfOperations()[$name][2]($writers, EWF_SECRET));

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

    assert($thrown instanceof UniqueConstraintViolationException);

    expect($thrown->getBindings())->toBe([])
        ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBeFalse();

    Assert::assertStringNotContainsString(EWF_TAIL, ewfEverythingReadable($thrown));
})->with(['category insert' => ['category insert'], 'expense insert' => ['expense insert'], 'payment insert' => ['payment insert']]);

it('keeps a deadlock, a lock wait and a locked database recognisable to the concurrency detector, and nothing else', function (PDOException $failure, bool $retryable) {
    foreach (ewfOperations() as $name => [, , $call]) {
        [$writers] = ewfFailingWriters($failure);

        $thrown = ewfCatch(fn () => $call($writers, EWF_SECRET));

        expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBe($retryable, $name);

        Assert::assertStringNotContainsString(EWF_TAIL, ewfEverythingReadable($thrown));
    }
})->with([
    'deadlock, SQLSTATE 40001' => [fn () => ewfDeadlock(), true],
    'lock wait timeout, 1205' => [fn () => ewfLockWait(), true],
    'database is locked, 5' => [fn () => ewfLocked(), true],
    'a dropped connection is not a concurrency error' => [fn () => ewfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), false],
    'a value too long is not one either' => [fn () => ewfDriverError('22001', 1406, 'String data, right truncated: 1406 Data too long for column \'description\' at row 1'), false],
]);

it('runs the transaction twice on a deadlock, a lock wait or a locked database, and once on an ordinary failure (the one retry survives)', function (PDOException $failure, int $starts, string $name) {
    [$writers, $connection] = ewfFailingWriters($failure);
    $call = ewfOperations()[$name][2];
    $attempts = 0;

    $thrown = ewfCatch(function () use ($call, $writers, $connection, &$attempts): void {
        $connection->transaction(function () use ($call, $writers, &$attempts): void {
            $attempts++;

            $call($writers, EWF_SECRET);
        }, 2);
    });

    expect($attempts)->toBe($starts)->and($thrown)->toBeInstanceOf(ExpenseWriteFailed::class);

    Assert::assertStringNotContainsString(EWF_TAIL, ewfEverythingReadable($thrown));
})->with([
    'deadlock, expense insert' => [fn () => ewfDeadlock(), 2, 'expense insert'],
    'lock wait, category insert' => [fn () => ewfLockWait(), 2, 'category insert'],
    'locked, payment mark_reversed' => [fn () => ewfLocked(), 2, 'payment mark_reversed'],
    'deadlock, expense reject' => [fn () => ewfDeadlock(), 2, 'expense reject'],
    'ordinary, expense insert' => [fn () => ewfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), 1, 'expense insert'],
    'ordinary, category update' => [fn () => ewfDriverError('22001', 1406, 'Data too long'), 1, 'category update'],
]);

it('wraps nothing that is not a database failure: a LogicException passes through untouched', function () {
    [$writers] = ewfFailingWriters(ewfDeadlock());

    expect(fn () => $writers['category']->update('x', ['code' => 'X'], '2026-11-10 11:00:00.000'))->toThrow(\LogicException::class)
        ->and(fn () => $writers['expense']->cancel('x', ExpenseStatus::Paid, 'a', 'b', '2026-11-10 11:00:00.000'))->toThrow(\LogicException::class);
});
