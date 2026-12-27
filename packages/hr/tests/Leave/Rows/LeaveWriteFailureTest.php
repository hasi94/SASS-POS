<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Rows;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\LeaveWriteFailed;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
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
| The writers of `leave_requests` and `leave_ledger_entries` on a failing
| database (T-044 plan step 7, AC-64, lesson 7; the T-042
| `FinancialAccountWriterFailureTest` shape)
|--------------------------------------------------------------------------
|
| A failed statement is raised by the framework as a QueryException whose
| message embeds the SQL with its bindings, and the bindings of a request insert
| or update are the reason or a note, and of a ledger insert the note: words a
| person typed about why they are away. The rows classes replace that exception
| with one that carries the table, the operation, the SQLSTATE and the driver
| code only. What must survive the replacement is what the callers read off the
| exception: a duplicate key is still a UniqueConstraintViolationException, and
| a deadlock or a lock wait is still recognised by the framework's own
| concurrency detector, so the one retry of the transaction helper still
| happens.
|
| The failures are injected under a real SQLite connection that fails the
| statement exactly where the PDO call would, so the framework builds the
| QueryException itself.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

const LEAVE_WF_SECRETS = ['SENTREASON-chemotherapy-0042', 'SENTNOTE-bereavement-0043', 'SENTLEDGERNOTE-0044'];

/**
 * A driver exception the way PDO raises one: the SQLSTATE as the string code.
 */
function leaveWfDriverError(string $sqlState, int $driverCode, string $driverMessage): PDOException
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

function leaveWfDeadlock(): PDOException
{
    return leaveWfDriverError('40001', 1213, 'Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
}

function leaveWfLockWait(): PDOException
{
    return leaveWfDriverError('HY000', 1205, 'General error: 1205 Lock wait timeout exceeded; try restarting transaction');
}

/**
 * A SQLite connection whose every statement fails with `$failure` at the PDO
 * call, so the framework's own wrapping builds the QueryException.
 */
function leaveWfFailingConnection(PDOException $failure): Connection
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

function leaveWfTenant(Connection $connection): TenantConnection
{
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

    return new TenantConnection($manager, app('config'));
}

function leaveWfRequests(PDOException $failure): RequestRows
{
    return new RequestRows(leaveWfTenant(leaveWfFailingConnection($failure)));
}

function leaveWfLedger(PDOException $failure): LedgerRows
{
    return new LedgerRows(leaveWfTenant(leaveWfFailingConnection($failure)));
}

/**
 * @return array<string, mixed>
 */
function leaveWfRequestRow(string $id = '01JLEAVEWF000000000000000A'): array
{
    return [
        'id' => $id, 'employee_id' => '01JLEAVEWF000000000000000B', 'leave_type_id' => '01JLEAVEWF000000000000000C',
        'branch_id' => '01JLEAVEWF000000000000000D', 'period_year' => 2026, 'from_date' => '2026-12-07',
        'to_date' => '2026-12-08', 'days' => '2.0000', 'is_half_day' => false, 'half_day_period' => null,
        'reason' => LEAVE_WF_SECRETS[0], 'status' => 'pending', 'requested_by' => '01JLEAVEWF000000000000000B',
        'created_at' => '2026-11-10 09:00:00.000', 'updated_at' => '2026-11-10 09:00:00.000',
    ];
}

/**
 * @return array<string, mixed>
 */
function leaveWfLedgerRow(): array
{
    return [
        'id' => '01JLEAVEWF000000000000000E', 'employee_id' => '01JLEAVEWF000000000000000B',
        'leave_type_id' => '01JLEAVEWF000000000000000C', 'period_year' => 2026, 'kind' => 'adjustment', 'days' => '1.0000',
        'request_id' => null, 'note' => LEAVE_WF_SECRETS[2], 'created_by' => '01JLEAVEWF000000000000000B',
        'created_at' => '2026-11-10 09:00:00.000',
    ];
}

/**
 * Every message in the chain, the throwable's own string form (message and
 * trace) and what a query exception would hand a logger beyond its message.
 */
function leaveWfEverythingReadable(Throwable $thrown): string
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

function leaveWfAssertNoSecret(Throwable $thrown, string $what): void
{
    $readable = leaveWfEverythingReadable($thrown);

    foreach (LEAVE_WF_SECRETS as $secret) {
        Assert::assertStringNotContainsString($secret, $readable, "[{$secret}] is readable from the {$what}");
    }
}

function leaveWfCatch(Closure $work): Throwable
{
    try {
        $work();
    } catch (Throwable $thrown) {
        return $thrown;
    }

    Assert::fail('The write was expected to fail and succeeded.');
}

it('premise: the framework puts the bindings of a failed insert in the message of the exception it raises', function () {
    $raw = leaveWfCatch(fn () => leaveWfFailingConnection(leaveWfDeadlock())->table('leave_requests')->insert(leaveWfRequestRow()));

    expect($raw)->toBeInstanceOf(QueryException::class)
        ->and($raw->getMessage())->toContain(LEAVE_WF_SECRETS[0]);

    $rawLedger = leaveWfCatch(fn () => leaveWfFailingConnection(leaveWfDeadlock())->table('leave_ledger_entries')->insert(leaveWfLedgerRow()));

    expect($rawLedger)->toBeInstanceOf(QueryException::class)
        ->and($rawLedger->getMessage())->toContain(LEAVE_WF_SECRETS[2]);
});

it('raises no text from a failed insert or update of a request, and no previous exception to carry one (AC-64)', function () {
    $insert = leaveWfCatch(fn () => leaveWfRequests(leaveWfDeadlock())->insert(leaveWfRequestRow()));
    $update = leaveWfCatch(fn () => leaveWfRequests(leaveWfDeadlock())->update('01JLEAVEWF000000000000000A', [
        'status' => 'cancelled', 'cancel_note' => LEAVE_WF_SECRETS[1], 'decision_note' => LEAVE_WF_SECRETS[0],
    ]));

    foreach ([[$insert, 'failed insert'], [$update, 'failed update']] as [$thrown, $what]) {
        expect($thrown)->not->toBeInstanceOf(QueryException::class)
            ->and($thrown)->toBeInstanceOf(LeaveWriteFailed::class)
            ->and($thrown->getPrevious())->toBeNull();

        leaveWfAssertNoSecret($thrown, $what);
    }
});

it('raises no text from a failed ledger insert carrying a note, and no previous exception to carry one (AC-64)', function () {
    $thrown = leaveWfCatch(fn () => leaveWfLedger(leaveWfDeadlock())->insert(leaveWfLedgerRow()));

    expect($thrown)->not->toBeInstanceOf(QueryException::class)
        ->and($thrown)->toBeInstanceOf(LeaveWriteFailed::class)
        ->and($thrown->getPrevious())->toBeNull();

    leaveWfAssertNoSecret($thrown, 'failed ledger insert');
});

it('names the table, the operation, the SQLSTATE and the driver code of the failure and nothing else (AC-64)', function () {
    $thrown = leaveWfCatch(fn () => leaveWfRequests(leaveWfDeadlock())->insert(leaveWfRequestRow()));

    expect($thrown)->toBeInstanceOf(LeaveWriteFailed::class);

    assert($thrown instanceof LeaveWriteFailed);

    expect($thrown->table)->toBe('leave_requests')
        ->and($thrown->operation)->toBe('insert')
        ->and($thrown->sqlState)->toBe('40001')
        ->and($thrown->driverCode)->toBe(1213)
        ->and($thrown->getMessage())->toContain('leave_requests')
        ->and($thrown->getMessage())->toContain('insert')
        ->and($thrown->getMessage())->toContain('40001')
        ->and($thrown->getMessage())->toContain('1213');

    foreach (['insert into', 'Deadlock found', 'values'] as $driverOrSqlText) {
        Assert::assertStringNotContainsString($driverOrSqlText, $thrown->getMessage());
    }

    $update = leaveWfCatch(fn () => leaveWfRequests(leaveWfLockWait())->update('X', ['status' => 'approved']));
    $ledger = leaveWfCatch(fn () => leaveWfLedger(leaveWfLockWait())->insert(leaveWfLedgerRow()));

    expect($update)->toBeInstanceOf(LeaveWriteFailed::class)
        ->and($ledger)->toBeInstanceOf(LeaveWriteFailed::class);

    assert($update instanceof LeaveWriteFailed);
    assert($ledger instanceof LeaveWriteFailed);

    expect([$update->table, $update->operation, $update->sqlState, $update->driverCode])->toBe(['leave_requests', 'update', 'HY000', 1205])
        ->and([$ledger->table, $ledger->operation, $ledger->sqlState, $ledger->driverCode])->toBe(['leave_ledger_entries', 'insert', 'HY000', 1205]);
});

it('keeps a deadlock and a lock wait timeout recognisable to the framework\'s concurrency detector, and nothing else', function () {
    $cases = [
        'deadlock, SQLSTATE 40001' => [leaveWfDeadlock(), true],
        'lock wait timeout, 1205' => [leaveWfLockWait(), true],
        'a dropped connection is not a concurrency error' => [leaveWfDriverError('HY000', 2006, 'General error: 2006 MySQL server has gone away'), false],
        'a value too long is not one either' => [leaveWfDriverError('22001', 1406, 'String data, right truncated: 1406 Data too long for column \'reason\' at row 1'), false],
    ];

    foreach ($cases as $name => [$failure, $retryable]) {
        foreach ([
            'request insert' => fn () => leaveWfRequests($failure)->insert(leaveWfRequestRow()),
            'request update' => fn () => leaveWfRequests($failure)->update('X', ['reason' => LEAVE_WF_SECRETS[0]]),
            'ledger insert' => fn () => leaveWfLedger($failure)->insert(leaveWfLedgerRow()),
        ] as $write => $call) {
            $thrown = leaveWfCatch($call);

            expect(["{$name} / {$write}" => (new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown)])
                ->toBe(["{$name} / {$write}" => $retryable]);

            leaveWfAssertNoSecret($thrown, "{$name} / {$write}");
        }
    }
});

it('keeps a duplicate key a UniqueConstraintViolationException, with no text in it', function () {
    $failure = leaveWfDriverError('23000', 19, 'Integrity constraint violation: 19 UNIQUE constraint failed: leave_requests.id');

    foreach ([
        'request insert' => fn () => leaveWfRequests($failure)->insert(leaveWfRequestRow()),
        'ledger insert' => fn () => leaveWfLedger($failure)->insert(leaveWfLedgerRow()),
    ] as $write => $call) {
        $thrown = leaveWfCatch($call);

        expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

        assert($thrown instanceof UniqueConstraintViolationException);

        expect($thrown->getBindings())->toBe([])
            ->and((new ConcurrencyErrorDetector)->causedByConcurrencyError($thrown))->toBeFalse();

        leaveWfAssertNoSecret($thrown, "duplicate-key error of the {$write}");
    }
});

it('still raises the real duplicate-key exception for a second request id on a real database, with no text in it', function () {
    $employee = LeaveSeed::employee('wf-employee');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('WF');
    $existing = LeaveSeed::request($employee, $type, $branch);

    $row = array_merge(leaveWfRequestRow($existing), [
        'employee_id' => $employee, 'leave_type_id' => $type, 'branch_id' => $branch, 'requested_by' => $employee,
    ]);

    $thrown = leaveWfCatch(fn () => app(RequestRows::class)->insert($row));

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class);

    leaveWfAssertNoSecret($thrown, 'duplicate request id error');
});

it('still raises the real duplicate-key exception for a second entitlement and a second entry of a kind for a request, with no text in it', function () {
    $employee = LeaveSeed::employee('wf-ledger');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('WF2');
    $request = LeaveSeed::request($employee, $type, $branch);
    LeaveSeed::entry($employee, $type, 'entitlement', '10.0000');
    LeaveSeed::entry($employee, $type, 'hold', '-2.0000', ['request_id' => $request]);

    $second = fn (array $overrides) => fn () => app(LedgerRows::class)->insert(array_merge(
        leaveWfLedgerRow(),
        ['id' => strtoupper((string) Str::ulid()), 'employee_id' => $employee, 'leave_type_id' => $type, 'created_by' => $employee],
        $overrides,
    ));

    $entitlement = leaveWfCatch($second(['kind' => 'entitlement', 'days' => '5.0000']));
    $hold = leaveWfCatch($second(['kind' => 'hold', 'days' => '-2.0000', 'request_id' => $request]));

    expect($entitlement)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($hold)->toBeInstanceOf(UniqueConstraintViolationException::class);

    leaveWfAssertNoSecret($entitlement, 'second entitlement error');
    leaveWfAssertNoSecret($hold, 'second hold error');
});

/**
 * The real rows class, except that the first `$failures` calls of its insert
 * fail through a failing connection (so through the real catch).
 */
final class LeaveWfFlakyRequests extends RequestRows
{
    public int $calls = 0;

    public function __construct(private readonly int $failures, private readonly RequestRows $failing)
    {
        parent::__construct(app(TenantConnection::class));
    }

    public function insert(array $row): void
    {
        $this->calls++;

        if ($this->calls <= $this->failures) {
            $this->failing->insert($row);
        }

        parent::insert($row);
    }
}

it('retries once after a deadlock or a lock wait, the way the transaction helper does with the attempts leave states', function () {
    foreach (['dead' => leaveWfDeadlock(), 'wait' => leaveWfLockWait()] as $name => $failure) {
        $employee = LeaveSeed::employee('wf-retry-'.$name);
        $branch = LeaveSeed::branch();
        $type = LeaveSeed::type('WR-'.strtoupper($name));
        $rows = new LeaveWfFlakyRequests(1, leaveWfRequests($failure));
        $id = strtoupper((string) Str::ulid());
        $row = array_merge(leaveWfRequestRow($id), ['employee_id' => $employee, 'leave_type_id' => $type, 'branch_id' => $branch, 'requested_by' => $employee]);

        app(TenantConnection::class)->get()->transaction(fn () => $rows->insert($row), LeaveLimits::TRANSACTION_ATTEMPTS);

        expect($rows->calls)->toBe(2)
            ->and(LeaveSeed::count('leave_requests'))->toBeGreaterThanOrEqual(1)
            ->and(LeaveSeed::row('leave_requests', $id))->not->toBeNull()
            ->and(LeaveSeed::connection()->transactionLevel())->toBe(0);
    }
});

it('gives up after the one retry: a deadlock twice reaches the caller with no text in it, and nothing is written', function () {
    $employee = LeaveSeed::employee('wf-twice');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('WT');
    $rows = new LeaveWfFlakyRequests(5, leaveWfRequests(leaveWfDeadlock()));
    $id = strtoupper((string) Str::ulid());
    $row = array_merge(leaveWfRequestRow($id), ['employee_id' => $employee, 'leave_type_id' => $type, 'branch_id' => $branch, 'requested_by' => $employee]);

    $thrown = leaveWfCatch(fn () => app(TenantConnection::class)->get()->transaction(fn () => $rows->insert($row), LeaveLimits::TRANSACTION_ATTEMPTS));

    expect($rows->calls)->toBe(2)
        ->and($thrown)->toBeInstanceOf(LeaveWriteFailed::class)
        ->and(LeaveSeed::row('leave_requests', $id))->toBeNull()
        ->and(LeaveSeed::connection()->transactionLevel())->toBe(0);

    leaveWfAssertNoSecret($thrown, 'error of an insert that deadlocked twice');
});
