<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountWriteFailed;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| The writer of `financial_accounts` on a failing database (T-042 BUG-1, AC-73)
|--------------------------------------------------------------------------
|
| A failed statement is raised by the framework as a QueryException whose
| message embeds the SQL with its bindings, and the bindings of an insert or
| an update are the account number, the IBAN and the SWIFT code. The writer
| replaces that exception with one that carries the SQLSTATE and the driver
| code only. What must survive the replacement is what the callers read off
| the exception: a duplicate key is still a UniqueConstraintViolationException,
| and a deadlock or a lock wait is still recognised by the framework's own
| concurrency detector, so the handler's one retry still happens.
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
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

const FAWF_SECRETS = ['SENTACC00421', 'SENTIBAN00422', 'SENTSWFT042'];

/**
 * A driver exception the way PDO raises one: the SQLSTATE as the string code.
 */
function fawfDriverError(string $sqlState, int $driverCode, string $driverMessage): PDOException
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

function fawfDeadlock(): PDOException
{
    return fawfDriverError('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
}

function fawfLockWait(): PDOException
{
    return fawfDriverError('HY000', 1205, 'General error: 1205 Lock wait timeout exceeded; try restarting transaction');
}

/**
 * A SQLite connection whose every statement fails with `$failure` at the PDO
 * call, so the framework's own wrapping builds the QueryException.
 */
function fawfFailingConnection(PDOException $failure): Connection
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

function fawfFailingWriter(PDOException $failure): FinancialAccountWriter
{
    $connection = fawfFailingConnection($failure);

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

    return new FinancialAccountWriter(new TenantConnection($manager, app('config')));
}

/**
 * @return array<string, mixed>
 */
function fawfRow(string $code = 'BANKF'): array
{
    return [
        'id' => '01JFAWF000000000000000000A', 'code' => $code, 'name' => 'Bank', 'type' => 'bank', 'account_id' => '01JFAWF000000000000000000B',
        'account_no' => FAWF_SECRETS[0], 'iban' => FAWF_SECRETS[1], 'swift' => FAWF_SECRETS[2],
        'is_active' => true, 'allow_negative' => false, 'created_by' => 'x', 'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
    ];
}

/**
 * Every message in the chain, the throwable's own string form (message and
 * trace) and what a query exception would hand a logger beyond its message.
 */
function fawfEverythingReadable(Throwable $thrown): string
{
    $text = [(string) $thrown];

    for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
        $text[] = $link->getMessage();

        if ($link instanceof QueryException) {
            $text[] = $link->getSql().' '.json_encode($link->getBindings(), JSON_THROW_ON_ERROR);
        }
    }

    return implode("\n", $text);
}

function fawfAssertNoSecret(Throwable $thrown, string $what): void
{
    $readable = fawfEverythingReadable($thrown);

    foreach (FAWF_SECRETS as $secret) {
        Assert::assertStringNotContainsString($secret, $readable, "[{$secret}] is readable from the {$what}");
    }
}

function fawfCatch(Closure $work): Throwable
{
    try {
        $work();
    } catch (Throwable $thrown) {
        return $thrown;
    }

    Assert::fail('The write was expected to fail and succeeded.');
}

it('premise: the framework puts the bindings of a failed insert in the message of the exception it raises', function () {
    $raw = fawfCatch(fn () => fawfFailingConnection(fawfDeadlock())->table('financial_accounts')->insert(fawfRow()));

    expect($raw)->toBeInstanceOf(QueryException::class)
        ->and($raw->getMessage())->toContain(FAWF_SECRETS[0])->toContain(FAWF_SECRETS[1])->toContain(FAWF_SECRETS[2]);
});

it('raises no secret from a failed insert or update, and no previous exception to carry one (AC-73)', function (string $operation) {
    $writer = fawfFailingWriter(fawfDeadlock());

    $thrown = fawfCatch(fn () => $operation === 'insert'
        ? $writer->insert(fawfRow())
        : $writer->update('01JFAWF000000000000000000A', ['account_no' => FAWF_SECRETS[0], 'iban' => FAWF_SECRETS[1], 'swift' => FAWF_SECRETS[2]], '2026-11-10 10:00:00.000'));

    expect($thrown)->not->toBeInstanceOf(QueryException::class)
        ->and($thrown)->toBeInstanceOf(FinancialAccountWriteFailed::class)
        ->and($thrown->getPrevious())->toBeNull();

    fawfAssertNoSecret($thrown, "failed {$operation}");
})->with(['insert', 'update']);

it('names the operation, the SQLSTATE and the driver code of the failure and nothing else (AC-73)', function () {
    $thrown = fawfCatch(fn () => fawfFailingWriter(fawfDeadlock())->insert(fawfRow()));

    expect($thrown)->toBeInstanceOf(FinancialAccountWriteFailed::class);

    assert($thrown instanceof FinancialAccountWriteFailed);

    expect($thrown->operation)->toBe('insert')
        ->and($thrown->sqlState)->toBe('40001')
        ->and($thrown->driverCode)->toBe(1213)
        ->and($thrown->getMessage())->toContain('insert')->toContain('40001')->toContain('1213');

    foreach (['insert into', 'Deadlock found', 'values'] as $driverOrSqlText) {
        Assert::assertStringNotContainsString($driverOrSqlText, $thrown->getMessage());
    }
});

it('keeps a deadlock and a lock wait timeout recognisable to the framework\'s concurrency detector, and nothing else (the retry still happens)', function (PDOException $failure, bool $retryable) {
    $thrown = fawfCatch(fn () => fawfFailingWriter($failure)->insert(fawfRow()));

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBe($retryable);

    fawfAssertNoSecret($thrown, 'failure');
})->with([
    'deadlock, SQLSTATE 40001' => [fn () => fawfDeadlock(), true],
    'lock wait timeout, 1205' => [fn () => fawfLockWait(), true],
    'a dropped connection is not a concurrency error' => [fn () => fawfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), false],
    'a value too long is not one either' => [fn () => fawfDriverError('22001', 1406, 'String data, right truncated: 1406 Data too long for column \'iban\' at row 1'), false],
]);

it('keeps a duplicate key a UniqueConstraintViolationException, with no secret in it (AC-31, AC-73)', function () {
    $failure = fawfDriverError('23000', 19, 'Integrity constraint violation: 19 UNIQUE constraint failed: financial_accounts.code');
    $thrown = fawfCatch(fn () => fawfFailingWriter($failure)->insert(fawfRow()));

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

    assert($thrown instanceof UniqueConstraintViolationException);

    expect($thrown->getBindings())->toBe([])
        ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBeFalse();

    fawfAssertNoSecret($thrown, 'duplicate-key error');
});

it('still raises the real duplicate-key exception for a duplicate code on a real database, with no secret in it (AC-31, AC-73)', function () {
    $w = cashWorld();
    CashSeed::financialAccount($w['bank'], ['code' => 'BANKF']);

    $row = array_merge(fawfRow('BANKF'), ['id' => strtoupper((string) Str::ulid()), 'account_id' => $w['cash'], 'created_by' => $w['actor']]);

    $thrown = fawfCatch(fn () => app(FinancialAccountWriter::class)->insert($row));

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

    fawfAssertNoSecret($thrown, 'duplicate code error');
});

/**
 * The real writer, except that the first `$failures` calls of `$operation`
 * fail through a failing connection (so through the real catch), and, for an
 * insert, `$before` runs first on the first call: a rival's commit.
 */
final class FawfFlakyWriter extends FinancialAccountWriter
{
    public int $calls = 0;

    public function __construct(
        private readonly string $operation,
        private readonly int $failures,
        private readonly FinancialAccountWriter $failing,
        private readonly ?Closure $before,
    ) {
        parent::__construct(app(TenantConnection::class));
    }

    public function insert(array $row): void
    {
        if ($this->operation !== 'insert') {
            parent::insert($row);

            return;
        }

        $this->calls++;

        if ($this->calls === 1 && $this->before !== null) {
            ($this->before)();
        }

        if ($this->calls <= $this->failures) {
            $this->failing->insert($row);
        }

        parent::insert($row);
    }

    public function update(string $id, array $columns, string $now): void
    {
        if ($this->operation !== 'update') {
            parent::update($id, $columns, $now);

            return;
        }

        $this->calls++;

        if ($this->calls <= $this->failures) {
            $this->failing->update($id, $columns, $now);
        }

        parent::update($id, $columns, $now);
    }
}

function fawfFlakyWriter(string $operation, int $failures, PDOException $failure, ?Closure $before = null): FawfFlakyWriter
{
    return new FawfFlakyWriter($operation, $failures, fawfFailingWriter($failure), $before);
}

/**
 * @param  array<string, mixed>  $w
 * @return array<string, mixed>
 */
function fawfCreateBody(array $w, string $code = 'BANKF'): array
{
    return [
        'code' => $code, 'name' => 'Bank', 'type' => 'bank', 'account_id' => $w['bank'],
        'account_no' => FAWF_SECRETS[0], 'iban' => FAWF_SECRETS[1], 'swift' => FAWF_SECRETS[2],
    ];
}

/**
 * @param  array<string, mixed>  $body
 */
function fawfCreate(array $body, string $actor): mixed
{
    return app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount($body, $actor));
}

it('retries a create once after a deadlock on the insert, and the second attempt writes the one row (the transaction helper still sees the failure)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-create', FinancePermissions::CASH_MANAGE);
    $writer = fawfFlakyWriter('insert', 1, fawfDeadlock());
    app()->instance(FinancialAccountWriter::class, $writer);

    $view = fawfCreate(fawfCreateBody($w), $manager);

    expect($writer->calls)->toBe(2)
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('code', 'BANKF')->count())->toBe(1)
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('id', $view->id)->value('account_no'))->toBe(FAWF_SECRETS[0])
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('retries a create once after a lock wait timeout on the insert', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-lockwait', FinancePermissions::CASH_MANAGE);
    $writer = fawfFlakyWriter('insert', 1, fawfLockWait());
    app()->instance(FinancialAccountWriter::class, $writer);

    fawfCreate(fawfCreateBody($w), $manager);

    expect($writer->calls)->toBe(2)
        ->and(FinanceSeed::connection()->table('financial_accounts')->count())->toBe(1);
});

it('gives up after the one retry: a deadlock twice reaches the caller with no secret in it, and nothing is written (AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-twice', FinancePermissions::CASH_MANAGE);
    $writer = fawfFlakyWriter('insert', 5, fawfDeadlock());
    app()->instance(FinancialAccountWriter::class, $writer);

    $thrown = fawfCatch(fn () => fawfCreate(fawfCreateBody($w), $manager));

    expect($writer->calls)->toBe(2)
        ->and($thrown)->toBeInstanceOf(FinancialAccountWriteFailed::class)
        ->and(FinanceSeed::connection()->table('financial_accounts')->count())->toBe(0)
        ->and(FinanceSeed::connection()->table('audit_logs')->where('action', CreateFinancialAccountHandler::ACTION)->count())->toBe(0)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    fawfAssertNoSecret($thrown, 'error of a create that deadlocked twice');
});

it('retries an update once after a deadlock, and the second attempt applies the change', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-update', FinancePermissions::CASH_MANAGE);
    $created = fawfCreate(fawfCreateBody($w), $manager);

    $writer = fawfFlakyWriter('update', 1, fawfDeadlock());
    app()->instance(FinancialAccountWriter::class, $writer);

    app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($created->id, ['name' => 'Renamed'], $manager));

    expect($writer->calls)->toBe(2)
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('id', $created->id)->value('name'))->toBe('Renamed');
});

it('gives up an update after the one retry, with no secret in the error and the stored values untouched (AC-73)', function () {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-update2', FinancePermissions::CASH_MANAGE);
    $created = fawfCreate(fawfCreateBody($w), $manager);

    $writer = fawfFlakyWriter('update', 5, fawfDeadlock());
    app()->instance(FinancialAccountWriter::class, $writer);

    $thrown = fawfCatch(fn () => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($created->id, [
        'account_no' => 'SENTACC00999', 'iban' => 'SENTIBAN00998',
    ], $manager)));

    expect($writer->calls)->toBe(2)
        ->and($thrown)->toBeInstanceOf(FinancialAccountWriteFailed::class)
        ->and(FinanceSeed::connection()->table('financial_accounts')->where('id', $created->id)->value('account_no'))->toBe(FAWF_SECRETS[0]);

    foreach (['SENTACC00999', 'SENTIBAN00998'] as $secret) {
        Assert::assertStringNotContainsString($secret, fawfEverythingReadable($thrown));
    }
});

it('still answers code_in_use or ledger_account_in_use when a rival wins the unique index after the checks, secrets in the body and all', function (string $race) {
    $w = cashWorld();
    $manager = FinanceSeed::actor('fawf-race', FinancePermissions::CASH_MANAGE);
    $rival = null;

    $writer = fawfFlakyWriter('insert', 0, fawfDeadlock(), function () use (&$rival, $w, $race): void {
        $rival = CashSeed::financialAccount($race === 'code' ? $w['till'] : $w['bank'], ['code' => $race === 'code' ? 'BANKF' : 'RIVAL']);
    });
    app()->instance(FinancialAccountWriter::class, $writer);

    $refused = FinanceRefusals::expect(
        $race === 'code' ? FinanceRefusal::CodeInUse : FinanceRefusal::LedgerAccountInUse,
        fn () => fawfCreate(fawfCreateBody($w), $manager),
    );

    // The rival committed inside the handler's own transaction here, which the refusal rolled back with it.
    expect($refused->context)->toBe(['holder' => $rival])
        ->and(FinanceSeed::connection()->table('financial_accounts')->count())->toBe(0);
})->with(['code', 'ledger account']);
