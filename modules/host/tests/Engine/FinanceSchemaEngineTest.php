<?php

use Flexipos\Contracts\Access\AccessDecision;
use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Contracts\Finance\AccountKind;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\PeriodGate;
use Flexipos\Contracts\Finance\PeriodGateRefused;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\CreateAccount\CreateAccount;
use Flexipos\Finance\Features\CreateAccount\CreateAccountHandler;
use Flexipos\Finance\Features\CreateFiscalYear\CreateFiscalYear;
use Flexipos\Finance\Features\CreateFiscalYear\CreateFiscalYearHandler;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccount;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccountHandler;
use Flexipos\Finance\Features\GetBalanceSheet\GetBalanceSheet;
use Flexipos\Finance\Features\GetBalanceSheet\GetBalanceSheetHandler;
use Flexipos\Finance\Features\GetGeneralLedger\GetGeneralLedger;
use Flexipos\Finance\Features\GetGeneralLedger\GetGeneralLedgerHandler;
use Flexipos\Finance\Features\GetProfitAndLoss\GetProfitAndLoss;
use Flexipos\Finance\Features\GetProfitAndLoss\GetProfitAndLossHandler;
use Flexipos\Finance\Features\GetTrialBalance\GetTrialBalance;
use Flexipos\Finance\Features\GetTrialBalance\GetTrialBalanceHandler;
use Flexipos\Finance\Features\TransitionFiscalPeriod\TransitionFiscalPeriod;
use Flexipos\Finance\Features\TransitionFiscalPeriod\TransitionFiscalPeriodHandler;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-032 step 20 - the finance tables and their locks, against a real
| MySQL/MariaDB connection. NOT VERIFIED while ENGINE_HOLD is set.
|--------------------------------------------------------------------------
|
| Only the first case below runs under the hold. Everything after it is written
| for gate G-1 and has NEVER BEEN RUN against an engine, exactly as
| SalesSchemaEngineTest and PricingSchemaEngineTest were: nothing in this file is
| claimed to pass, and no result of it appears in any report. Nothing here may
| reach a real MySQL or MariaDB server before the hold is lifted, and the local
| engine hosts databases belonging to other projects: the one database this file
| touches is created and dropped by its **exact name** through EngineDatabase,
| never by a sweep and never by LIKE.
|
| What each case is, and is not.
|
| - The schema cases (the decimal shape, the generated control marker, the
|   code collation, migrating twice) are the `[ENGINE]` halves of criteria the
|   SQLite stand-in cannot prove: it compiles no generated-column uniqueness the
|   way MySQL does and compares text on its own collation.
| - The lock cases are **single-process and non-blocking**, the shape
|   SalesSchemaEngineTest uses: one session holds a lock and the other session,
|   with `innodb_lock_wait_timeout = 1`, times out on it, which is a lock wait
|   and is told apart from a deadlock by its error text. The first session then
|   commits and the second proceeds. The second session calls the **real**
|   handler or gate, through the tenant connection pointed at it, so what is
|   shown is the handler's own lock order and not a re-statement of it.
| - Rows are built with explicit ids, never `insertGetId` (T-028 W-2), and with
|   the foreign-key checks off on both sessions so a row can be written without
|   its whole parent graph (the locks and keys under test are not the foreign
|   keys).
| - **Not built: the 1213 case** (plan risk 3, a re-parent against a concurrent
|   child create, or an account delete against a product update that already
|   references the account, then a clean retry through `transaction(..., 2)`).
|   A deadlock needs two statements blocked on each other at the same moment,
|   which a single process cannot produce: the second statement would simply
|   hang until the timeout, and a timeout is not a deadlock. Building it needs a
|   child process holding one session, and writing that blind, for a case that
|   cannot run, would ship a test most likely wrong at G-1. The retry's shape is
|   the one the stand-in tests prove with an injected deadlock; its engine
|   evidence is still owed.
| - The two-first-year race (AC-35) is shown in its **sequential** form: the
|   second create finds the first's committed year by its locking read and is
|   refused `fiscal_year_not_contiguous`, overlapping and then gapped. The
|   simultaneous form (both sessions find no year) has the same single-process
|   limit as the 1213 case, and the unique indexes on the two start dates are
|   shown directly by the schema case.
*/

function financeEngineTenantName(): string
{
    return 'flexipos_t8test_t032_tenant';
}

/**
 * Migrate the tenant tree into the fixture database and return its connection name.
 */
function financeEngineMigrate(): string
{
    $name = EngineConnection::connectionName(financeEngineTenantName());
    EngineConnection::connection(financeEngineTenantName());

    expect(Artisan::call('migrate', [
        '--database' => $name,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $name;
}

function financeEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * One migrated database seen through two connections, foreign-key checks off on both, the shipped seed (the chart and
 * the current year) removed so each case starts from empty tables, and the permission resolver bound to one that allows
 * everything (the resolver is not what this file is about).
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function financeEngineTwoSessions(): array
{
    $firstName = financeEngineMigrate();

    config(['database.connections.t032_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t032_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    $first->table('fiscal_periods')->delete();
    $first->table('fiscal_years')->delete();
    $first->table('accounts')->update(['parent_id' => null]);
    $first->table('accounts')->delete();

    app()->instance(PermissionResolver::class, new class implements PermissionResolver
    {
        public function decide(string $employeeId, string $permissionKey, ?string $branchId): AccessDecision
        {
            return AccessDecision::allow();
        }
    });

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't032_second'];
}

/**
 * Run a call with the tenant connection pointed at one session.
 *
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function financeEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');

    config(['tenancy.connection' => $connectionName]);

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
    }
}

/**
 * @param  array<string, mixed>  $fields
 */
function financeEngineCreateAccount(string $session, array $fields): string
{
    return financeEngineAs($session, static fn (): string => app(CreateAccountHandler::class)->handle(new CreateAccount($fields, financeEngineId()))->accountId);
}

/**
 * The refusal a callable ends in, or null when it does not refuse.
 */
function financeEngineRefusal(callable $work): ?FinanceRefusal
{
    try {
        $work();
    } catch (FinanceRefused $refused) {
        return $refused->reason;
    }

    return null;
}

/**
 * Assert that a call is blocked on a lock the other session holds: a lock wait timeout, not a deadlock.
 */
function financeEngineExpectLockWait(callable $work): void
{
    $caught = null;

    try {
        $work();
    } catch (QueryException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getMessage())->toContain('Lock wait timeout');

    expect($caught->getMessage())->not->toContain('Deadlock');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function financeEngineAccountRow(string $code, array $overrides = []): array
{
    $id = $overrides['id'] ?? financeEngineId();

    return array_merge([
        'id' => $id, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null, 'created_by' => null, 'updated_by' => null,
        'code' => $code, 'name' => 'Account '.$code, 'description' => null, 'type' => 'asset', 'subtype' => null, 'parent_id' => null,
        'path' => $id, 'depth' => 0, 'normal_balance' => 'debit', 'is_postable' => true, 'is_system' => false, 'control_type' => 'none',
        'currency' => null, 'is_active' => true, 'sort_order' => 0, 'opening_balance' => null, 'opening_balance_date' => null,
    ], $overrides);
}

/**
 * One period transition through the real handler, on one session.
 */
function financeEngineTransition(string $session, string $period, string $to, string $from): void
{
    financeEngineAs($session, static function () use ($period, $to, $from): void {
        app(TransitionFiscalPeriodHandler::class)->handle(
            new TransitionFiscalPeriod($period, ['status' => $to, 'expected_status' => $from], financeEngineId())
        );
    });
}

/**
 * A year through the real handler, and its twelve period ids by sequence.
 *
 * @return array{year: string, periods: list<string>}
 */
function financeEngineCreateYear(Connection $connection, string $session, string $name, string $start): array
{
    financeEngineAs($session, static fn () => app(CreateFiscalYearHandler::class)->handle(new CreateFiscalYear(['name' => $name, 'start_date' => $start], financeEngineId())));

    $year = (string) $connection->table('fiscal_years')->where('start_date', $start)->value('id');

    /** @var list<string> $periods */
    $periods = $connection->table('fiscal_periods')->where('fiscal_year_id', $year)->orderBy('start_date')->pluck('id')->all();

    return ['year' => $year, 'periods' => $periods];
}

/**
 * `column => [precision, scale]` for every decimal the accounts migration declares, read from the file itself so the
 * expectation cannot drift from it.
 *
 * @return array<string, array{0: int, 1: int}>
 */
function financeEngineDeclaredDecimals(): array
{
    $file = base_path((string) config('schema.tenant_migration_path')).'/2026_11_15_003201_create_accounts_table.php';
    $code = SourceRules::codeOnly((string) file_get_contents($file));
    $declared = [];

    preg_match_all('/->\s*(?:decimal|unsignedDecimal)\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', $code, $matches, PREG_SET_ORDER);

    foreach ($matches as $match) {
        $declared[$match[1]] = [(int) $match[2], (int) $match[3]];
    }

    return $declared;
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(financeEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('applies the three finance tables with the declared decimal, and migrating twice is a no-op', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $connectionName = financeEngineMigrate();
        $declared = financeEngineDeclaredDecimals();

        expect($declared)->toHaveKey('opening_balance');

        /** @var array<int, object{table_name: string, column_name: string, column_type: string}> $columns */
        $columns = DB::connection($connectionName)->select(
            'select table_name, column_name, column_type from information_schema.columns where table_schema = ? and table_name = ? and data_type = ?',
            [$tenantName, 'accounts', 'decimal']
        );

        $seen = [];

        foreach ($columns as $column) {
            $seen[strtolower($column->column_name)] = strtolower($column->column_type);
        }

        foreach ($declared as $column => [$precision, $scale]) {
            expect($seen[$column] ?? null)->toBe("decimal({$precision},{$scale})", "Expected [accounts.{$column}] to be decimal({$precision},{$scale}).");
        }

        $before = DB::connection($connectionName)->select('select table_name from information_schema.tables where table_schema = ?', [$tenantName]);

        expect(Artisan::call('migrate', ['--database' => $connectionName, '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0)
            ->and(DB::connection($connectionName)->select('select table_name from information_schema.tables where table_schema = ?', [$tenantName]))->toEqual($before);
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-3, AC-17: the code index refuses ab1 against AB1 on the real collation, and the generated control marker holds one live holder', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        $connection = $sessions['first'];

        $connection->table('accounts')->insert(financeEngineAccountRow('AB1'));

        // The application folds to upper case, so a lower-case code reaches the index only through a raw insert; the real
        // collation compares it equal to the stored form and the unique index refuses it.
        expect(fn () => $connection->table('accounts')->insert(financeEngineAccountRow('ab1')))->toThrow(UniqueConstraintViolationException::class);

        // A soft-deleted account keeps its code reserved (AC-3).
        $connection->table('accounts')->where('code', 'AB1')->update(['deleted_at' => now()]);

        expect(fn () => $connection->table('accounts')->insert(financeEngineAccountRow('AB1')))->toThrow(UniqueConstraintViolationException::class);

        // A second live `ar` is refused by the generated marker; a soft-deleted holder and a different single type are not.
        $ar = ['type' => 'asset', 'subtype' => 'receivable', 'control_type' => 'ar'];

        $connection->table('accounts')->insert(financeEngineAccountRow('AR1', $ar));

        expect(fn () => $connection->table('accounts')->insert(financeEngineAccountRow('AR2', $ar)))->toThrow(UniqueConstraintViolationException::class);

        $connection->table('accounts')->where('code', 'AR1')->update(['deleted_at' => now()]);
        $connection->table('accounts')->insert(financeEngineAccountRow('AR2', $ar));
        $connection->table('accounts')->insert(financeEngineAccountRow('AP1', ['type' => 'liability', 'subtype' => 'payable', 'control_type' => 'ap', 'normal_balance' => 'credit']));

        expect($connection->table('accounts')->whereNull('deleted_at')->whereIn('control_type', ['ar', 'ap'])->count())->toBe(2);

        // Both start-date indexes exist: the period index is the complete overlap backstop (every period starts on the 1st).
        $connection->table('fiscal_years')->insert(['id' => financeEngineId(), 'created_at' => now(), 'updated_at' => now(), 'name' => 'A', 'start_date' => '2031-01-01', 'end_date' => '2031-12-31', 'status' => 'open']);

        expect(fn () => $connection->table('fiscal_years')->insert(['id' => financeEngineId(), 'created_at' => now(), 'updated_at' => now(), 'name' => 'B', 'start_date' => '2031-01-01', 'end_date' => '2031-12-31', 'status' => 'open']))
            ->toThrow(UniqueConstraintViolationException::class);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-17: a create whose snapshot predates a committed ar is refused control_account_exists by the handler\'s locking read, leaving one live holder', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $ar = ['name' => 'Receivables', 'type' => 'asset', 'subtype' => 'receivable', 'control_type' => 'ar'];

        // The first session fixes its snapshot while no `ar` exists.
        $first->beginTransaction();

        try {
            expect($first->table('accounts')->whereNull('deleted_at')->where('control_type', 'ar')->count())->toBe(0);

            // The second session creates the control account and commits.
            financeEngineCreateAccount($sessions['secondName'], ['code' => 'ar'] + $ar);

            // The first's handler pre-check is a locking read, so it sees the committed holder whatever its snapshot.
            $refusal = financeEngineRefusal(static fn () => financeEngineCreateAccount($sessions['firstName'], ['code' => 'ar2'] + $ar));

            expect($refusal)->toBe(FinanceRefusal::ControlAccountExists);
        } finally {
            $first->rollBack();
        }

        expect($second->table('accounts')->whereNull('deleted_at')->where('control_type', 'ar')->count())->toBe(1);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-12, AC-21: a create under a parent waits while the parent is being turned postable, then is refused parent_not_header', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;

        $parent = financeEngineCreateAccount($sessions['firstName'], ['code' => 'cash-hdr', 'name' => 'Cash', 'type' => 'asset', 'is_postable' => false]);

        // A holds the parent FOR UPDATE and turns it postable, uncommitted.
        $first->beginTransaction();

        try {
            $first->table('accounts')->where('id', $parent)->lockForUpdate()->first();
            $first->table('accounts')->where('id', $parent)->update(['is_postable' => true]);

            financeEngineExpectLockWait(static fn () => financeEngineCreateAccount($sessions['secondName'], ['code' => 'cash-1', 'name' => 'Till', 'type' => 'asset', 'parent_id' => $parent]));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $refusal = financeEngineRefusal(static fn () => financeEngineCreateAccount($sessions['secondName'], ['code' => 'cash-1', 'name' => 'Till', 'type' => 'asset', 'parent_id' => $parent]));

        expect($refusal)->toBe(FinanceRefusal::ParentNotHeader)
            ->and($first->table('accounts')->where('parent_id', $parent)->count())->toBe(0);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-35: a second year create finds the committed year by its locking read, and an overlapping or a gapped start leaves exactly one year', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;

        financeEngineCreateYear($first, $sessions['firstName'], 'FY2031', '2031-01-01');

        foreach (['2031-07-01', '2033-01-01'] as $start) {
            $refusal = financeEngineRefusal(static fn () => financeEngineAs(
                $sessions['secondName'],
                static fn () => app(CreateFiscalYearHandler::class)->handle(new CreateFiscalYear(['name' => 'Other '.$start, 'start_date' => $start], financeEngineId()))
            ));

            expect($refusal)->toBe(FinanceRefusal::FiscalYearNotContiguous);
        }

        expect($first->table('fiscal_years')->count())->toBe(1)
            ->and($first->table('fiscal_periods')->count())->toBe(12);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('R-2: a year name that differs only by an accent is refused name_in_use by the unique(name) backstop, not as a contiguity fault', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;

        financeEngineCreateYear($first, $sessions['firstName'], 'FY Ano', '2031-01-01');

        // The utf8mb4_unicode_ci collation treats 'FY AÃ±o' as equal to 'FY Ano'; FiscalCalendar::nameTaken does not, so
        // the PHP pre-check passes and the unique index fires. The reason must be read off the index, by elimination.
        $refusal = financeEngineRefusal(static fn () => financeEngineAs(
            $sessions['secondName'],
            static fn () => app(CreateFiscalYearHandler::class)->handle(new CreateFiscalYear(['name' => 'FY AÃ±o', 'start_date' => '2032-01-01'], financeEngineId()))
        ));

        expect($refusal)->toBe(FinanceRefusal::NameInUse)
            ->and($first->table('fiscal_years')->count())->toBe(1)
            ->and($first->table('fiscal_periods')->count())->toBe(12);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-44: two closes of one period give one winner and one status_changed', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;
        $calendar = financeEngineCreateYear($first, $sessions['firstName'], 'FY2031', '2031-01-01');
        $period = $calendar['periods'][0];

        $close = static function (string $session) use ($period): void {
            financeEngineTransition($session, $period, 'soft_closed', 'open');
        };

        // Both sessions read the period as open; the first commits its close, the second's compare-and-set finds it changed.
        expect(financeEngineRefusal(static fn () => $close($sessions['firstName'])))->toBeNull()
            ->and(financeEngineRefusal(static fn () => $close($sessions['secondName'])))->toBe(FinanceRefusal::StatusChanged)
            ->and($first->table('fiscal_periods')->where('id', $period)->value('status'))->toBe('soft_closed');
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-50: a close waits on the shared lock the gate holds, then closes, and the next gate is refused period_closed', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;
        $calendar = financeEngineCreateYear($first, $sessions['firstName'], 'FY2031', '2031-01-01');
        $period = $calendar['periods'][0];

        $move = static function (string $session, string $to, string $from) use ($period): void {
            financeEngineTransition($session, $period, $to, $from);
        };

        // A runs the gate inside its own transaction and holds the shared lock on the period.
        $first->beginTransaction();

        try {
            $clearance = financeEngineAs($sessions['firstName'], static fn () => app(PeriodGate::class)->clear('2031-01-15', null));

            expect($clearance->periodId)->toBe($period);

            // B's close needs the period FOR UPDATE and waits.
            financeEngineExpectLockWait(static fn () => $move($sessions['secondName'], 'soft_closed', 'open'));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $move($sessions['secondName'], 'soft_closed', 'open');
        $move($sessions['secondName'], 'closed', 'soft_closed');

        // C's gate, a posting that starts after the close commits, sees it.
        $first->beginTransaction();

        try {
            $refused = null;

            try {
                financeEngineAs($sessions['firstName'], static fn () => app(PeriodGate::class)->clear('2031-01-15', null));
            } catch (PeriodGateRefused $caught) {
                $refused = $caught;
            }

            expect($refused)->toBeInstanceOf(PeriodGateRefused::class)
                ->and($refused->reason)->toBe(PeriodRefusal::PeriodClosed);
        } finally {
            $first->rollBack();
        }
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-57: a delete waits on the shared lock an assignment holds, then is refused in_use once the assignment commits', function () {
    $db = EngineDatabase::engine();
    $tenantName = financeEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = financeEngineTwoSessions();
        ['first' => $first] = $sessions;

        $account = financeEngineCreateAccount($sessions['firstName'], ['code' => 'sales-1', 'name' => 'Sales', 'type' => 'revenue', 'subtype' => 'sales']);
        $delete = static fn () => financeEngineAs($sessions['secondName'], static fn () => app(DeleteAccountHandler::class)->handle(new DeleteAccount($account, financeEngineId())));

        // A assigns the account to a category, inside its transaction, through the real contract, and holds.
        $first->beginTransaction();

        try {
            financeEngineAs($sessions['firstName'], static fn () => app(ChartOfAccounts::class)->assignable('income_account_id', $account, AccountKind::Income));

            $category = financeEngineId();

            $first->table('categories')->insert([
                'id' => $category, 'created_at' => now(), 'updated_at' => now(), 'code' => 'C'.Str::random(6), 'name' => 'Drinks',
                'path' => $category, 'depth' => 0, 'income_account_id' => $account,
            ]);

            financeEngineExpectLockWait($delete);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        expect(financeEngineRefusal($delete))->toBe(FinanceRefusal::InUse)
            ->and($first->table('accounts')->where('id', $account)->whereNull('deleted_at')->count())->toBe(1);
    } finally {
        DB::purge('t032_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

/*
|--------------------------------------------------------------------------
| T-049 step F2 - the financial statements' engine clauses (AC-63, E-1 to E-6).
| NOT VERIFIED while ENGINE_HOLD is set.
|--------------------------------------------------------------------------
|
| The six cases below are written for gate G-1 and have NEVER BEEN RUN against
| an engine: nothing in them is claimed to pass, and no result of them appears in
| any report. Under the hold **nothing connects**: every case ends in the same
| skip as the cases above, and only the first case of this file, the one that
| refuses to reach the engine at all, runs.
|
| Each case is `[ENGINE] T-049 ...`, uses the one database this file already owns
| (`flexipos_t8test_t032_tenant`, created and dropped by its exact name through
| `EngineDatabase`, never by a sweep and never by LIKE), and reaches the four
| reports through their real handlers on the first or the second session, with
| the permission resolver the file binds (allow everything).
|
| - E-1 and E-2 read the plan: `EXPLAIN` of each statement the reports send, as
|   the statement log recorded it, with its bindings written in.
| - E-3 is the isolation clause: an uncommitted two-line posting on one session
|   is wholly out of every figure on the other, wholly in after its commit, and
|   a ledger page and the sums beside it agree with a posting committed between
|   two pages only on the next page.
| - E-4 is the wide-number clause the SQLite stand-in cannot hold (about 15
|   significant digits): `99999999999999.9999` and `0.0001`.
| - E-5 is a **timing harness**, not an assertion: it records four timings
|   against five seconds and one second. A miss opens the projection task
|   (FP-502 or a statements projection, patterns section 5); it does not fail.
| - E-6 is the number-order assumption of AC-28 on the engine's own collation.
*/

/**
 * One chart, one fiscal year and the two accounts the statements' engine cases read, on the first session; the year through
 * the real handler, the accounts raw.
 *
 * @param  array{first: Connection, second: Connection, firstName: string, secondName: string}  $sessions
 * @return array{cash: string, sales: string, period: string, year: string}
 */
function financeEngineStatementsWorld(array $sessions): array
{
    $first = $sessions['first'];
    $year = financeEngineCreateYear($first, $sessions['firstName'], 'FY2026', '2026-01-01');

    $cash = financeEngineId();
    $sales = financeEngineId();

    $first->table('accounts')->insert([
        financeEngineAccountRow('1100', ['id' => $cash, 'name' => 'Cash', 'subtype' => 'cash']),
        financeEngineAccountRow('4100', ['id' => $sales, 'name' => 'Sales', 'type' => 'revenue', 'subtype' => 'sales', 'normal_balance' => 'credit']),
    ]);

    return ['cash' => $cash, 'sales' => $sales, 'period' => $year['periods'][0], 'year' => $year['year']];
}

/**
 * One balanced two-line entry written raw on a session: `$amount` debited to `$debit` and credited to `$credit`.
 */
function financeEngineStatementsEntry(Connection $connection, string $period, string $number, string $date, string $debit, string $credit, string $amount): string
{
    $id = financeEngineId();

    $connection->table('journal_entries')->insert([
        'id' => $id, 'number' => $number, 'entry_date' => $date, 'period_id' => $period, 'branch_id' => null, 'source_type' => 'manual',
        'source_id' => null, 'source_purpose' => null, 'status' => 'posted', 'total_debit' => $amount, 'total_credit' => $amount,
        'description' => null, 'reversal_of_id' => null, 'reversed_by_id' => null, 'payload_fingerprint' => str_repeat('0', 64),
        'posted_at' => now(), 'posted_by' => null, 'is_auto' => true, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $connection->table('journal_lines')->insert([
        ['id' => financeEngineId(), 'entry_id' => $id, 'line_no' => 1, 'account_id' => $debit, 'debit' => $amount, 'credit' => '0.0000', 'created_at' => now()],
        ['id' => financeEngineId(), 'entry_id' => $id, 'line_no' => 2, 'account_id' => $credit, 'debit' => '0.0000', 'credit' => $amount, 'created_at' => now()],
    ]);

    return $id;
}

/**
 * The statements a call sends on one session, with their bindings.
 *
 * @return array{0: list<array{query: string, bindings: list<mixed>}>, 1: mixed}
 */
function financeEngineStatementsLog(Connection $connection, callable $work): array
{
    $recorder = new class
    {
        public bool $active = true;

        /** @var list<array{query: string, bindings: list<mixed>}> */
        public array $log = [];
    };

    $connection->listen(static function ($query) use ($recorder): void {
        if ($recorder->active) {
            $recorder->log[] = ['query' => (string) $query->sql, 'bindings' => array_values($query->bindings)];
        }
    });

    try {
        $result = $work();
    } finally {
        $recorder->active = false;
    }

    return [$recorder->log, $result];
}

/**
 * The `EXPLAIN` rows of one recorded statement, its bindings written in as quoted values.
 *
 * @param  array{query: string, bindings: list<mixed>}  $statement
 * @return list<array<string, mixed>>
 */
function financeEngineStatementsExplain(Connection $connection, array $statement): array
{
    $bindings = $statement['bindings'];
    $sql = (string) preg_replace_callback('/\?/', static fn (): string => $connection->getPdo()->quote((string) array_shift($bindings)), $statement['query']);

    return array_map(static fn (object $row): array => (array) $row, $connection->select('explain '.$sql));
}

it('[ENGINE] T-049 E-1: each of the three reports is one grouped journal statement that reads the entry date index for a bounded range and sorts no line table', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);
        $actor = financeEngineId();

        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000001', '2026-01-10', $world['cash'], $world['sales'], '10.0000');

        $reports = [
            'trial balance as at' => fn () => app(GetTrialBalanceHandler::class)->handle(new GetTrialBalance(['as_at' => '2026-01-31'], $actor)),
            'profit and loss for the year' => fn () => app(GetProfitAndLossHandler::class)->handle(new GetProfitAndLoss(['from' => '2026-01-01', 'to' => '2026-12-31'], $actor)),
            'balance sheet' => fn () => app(GetBalanceSheetHandler::class)->handle(new GetBalanceSheet(['as_at' => '2026-01-31'], $actor)),
        ];

        foreach ($reports as $name => $report) {
            [$log] = financeEngineStatementsLog($sessions['first'], static fn () => financeEngineAs($sessions['firstName'], $report));
            $journal = array_values(array_filter($log, static fn (array $statement): bool => str_contains($statement['query'], 'journal_lines')));

            // One statement reads the journal, grouped by account, and no statement runs per account.
            expect($journal)->toHaveCount(1, $name)
                ->and(strtolower($journal[0]['query']))->toContain('group by');

            foreach (financeEngineStatementsExplain($sessions['first'], $journal[0]) as $row) {
                // The line table is never sorted; the entry table is reached by a key for a bounded date range.
                expect((string) ($row['Extra'] ?? ''))->not->toContain('filesort');

                if (($row['table'] ?? null) === 'e') {
                    expect($row['key'] ?? null)->not->toBeNull();
                }
            }
        }
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('[ENGINE] T-049 E-2: the general ledger reads the account\'s lines through (account_id, entry_id), the page bounded by its limit', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);

        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000001', '2026-01-10', $world['cash'], $world['sales'], '10.0000');

        [$log] = financeEngineStatementsLog($sessions['first'], static fn () => financeEngineAs($sessions['firstName'], static fn () => app(GetGeneralLedgerHandler::class)->handle(
            new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-01-31', 'page_size' => 2], financeEngineId())
        )));
        $journal = array_values(array_filter($log, static fn (array $statement): bool => str_contains($statement['query'], 'journal_lines')));

        expect($journal)->toHaveCount(1)
            ->and(strtolower($journal[0]['query']))->toContain('limit 3');

        $keys = [];

        foreach (financeEngineStatementsExplain($sessions['first'], $journal[0]) as $row) {
            if (($row['table'] ?? null) === 'l') {
                $keys[] = (string) ($row['key'] ?? '');
            }
        }

        expect($keys)->not->toBe([])
            ->and(array_unique($keys))->toBe(['journal_lines_account_id_entry_id_index']);
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('[ENGINE] T-049 E-3: an uncommitted posting is in no figure of any report on the other session, and is in every figure after its commit', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);
        $first = $sessions['first'];
        $actor = financeEngineId();

        financeEngineStatementsEntry($first, $world['period'], 'JE-000001', '2026-01-05', $world['cash'], $world['sales'], '10.0000');

        $balance = static fn (): array => financeEngineAs($sessions['secondName'], static fn (): array => [
            app(GetTrialBalanceHandler::class)->handle(new GetTrialBalance(['as_at' => '2026-01-31'], $actor))->toArray()['total_debit'],
            app(GetBalanceSheetHandler::class)->handle(new GetBalanceSheet(['as_at' => '2026-01-31'], $actor))->toArray()['total_assets'],
            app(GetProfitAndLossHandler::class)->handle(new GetProfitAndLoss(['from' => '2026-01-01', 'to' => '2026-01-31'], $actor))->toArray()['total_revenue']['current'],
            app(GetGeneralLedgerHandler::class)->handle(new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-01-31'], $actor))->toArray()['closing_balance'],
        ]);

        $first->beginTransaction();

        try {
            financeEngineStatementsEntry($first, $world['period'], 'JE-000002', '2026-01-20', $world['cash'], $world['sales'], '25.0000');

            // Held open: no figure of any report on the second session includes either line.
            expect($balance())->toBe(['10.0000', '10.0000', '10.0000', '10.0000']);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // Committed: both lines are in every figure.
        expect($balance())->toBe(['35.0000', '35.0000', '35.0000', '35.0000']);

        // A posting committed between two pages changes the next page only. JE-000003 is dated 2026-01-06, so it sorts
        // between JE-000001 (2026-01-05) and JE-000002 (2026-01-20): page two is that row, and its running balance is
        // 10 + 100, not the closing balance. Page three is JE-000002, whose running balance is the closing balance.
        $page = static fn (array $cursor): array => financeEngineAs($sessions['secondName'], static fn (): array => app(GetGeneralLedgerHandler::class)->handle(
            new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-01-31', 'page_size' => 1] + $cursor, $actor)
        )->toArray());
        $after = static fn (array $previous): array => [
            'after_entry_date' => $previous['next_after_entry_date'],
            'after_number' => $previous['next_after_number'],
            'after_line_no' => $previous['next_after_line_no'],
        ];

        $one = $page([]);

        financeEngineStatementsEntry($first, $world['period'], 'JE-000003', '2026-01-06', $world['cash'], $world['sales'], '100.0000');

        $two = $page($after($one));
        $three = $page($after($two));

        expect($one['closing_balance'])->toBe('35.0000')
            ->and($one['rows'][0]['entry_number'])->toBe('JE-000001')
            ->and($one['rows'][0]['running_balance'])->toBe('10.0000')
            ->and($two['closing_balance'])->toBe('135.0000')
            ->and($two['rows'][0]['entry_number'])->toBe('JE-000003')
            ->and($two['rows'][0]['running_balance'])->toBe('110.0000')
            ->and($three['rows'][0]['entry_number'])->toBe('JE-000002')
            ->and($three['rows'][0]['running_balance'])->toBe('135.0000')
            ->and($three['rows'][0]['running_balance'])->toBe($three['closing_balance']);
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('[ENGINE] T-049 E-4: a sum above 15 significant digits comes back exact and in full through each report', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);
        $actor = financeEngineId();

        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000001', '2026-01-10', $world['cash'], $world['sales'], '99999999999999.9999');
        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000002', '2026-01-11', $world['cash'], $world['sales'], '0.0001');

        $read = static fn (callable $report): mixed => financeEngineAs($sessions['firstName'], $report);

        $trial = $read(static fn (): array => app(GetTrialBalanceHandler::class)->handle(new GetTrialBalance(['as_at' => '2026-01-31'], $actor))->toArray());
        $profit = $read(static fn (): array => app(GetProfitAndLossHandler::class)->handle(new GetProfitAndLoss(['from' => '2026-01-01', 'to' => '2026-01-31'], $actor))->toArray());
        $sheet = $read(static fn (): array => app(GetBalanceSheetHandler::class)->handle(new GetBalanceSheet(['as_at' => '2026-01-31'], $actor))->toArray());
        $ledger = $read(static fn (): array => app(GetGeneralLedgerHandler::class)->handle(new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-01-31'], $actor))->toArray());

        expect($trial['total_debit'])->toBe('100000000000000.0000')
            ->and($trial['total_credit'])->toBe('100000000000000.0000')
            ->and($trial['is_balanced'])->toBeTrue()
            ->and($profit['total_revenue'])->toBe(['current' => '100000000000000.0000'])
            ->and($sheet['total_assets'])->toBe('100000000000000.0000')
            ->and($sheet['is_balanced'])->toBeTrue()
            ->and($ledger['total_debit'])->toBe('100000000000000.0000')
            ->and($ledger['closing_balance'])->toBe('100000000000000.0000');
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('[ENGINE] T-049 E-5: the timing harness for three million lines records the four timings against five seconds and one second; a miss opens the projection task and fails nothing', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);
        $first = $sessions['first'];
        $actor = financeEngineId();

        // Foreign keys are off on both sessions. A set-based insert: a table of 0 to 999, crossed with itself, makes
        // 1,000,000 numbers; 1,500,000 entries of two lines each are 3,000,000 lines.
        $first->statement('create temporary table t049_n (n int not null primary key)');
        $first->statement('insert into t049_n select a.d + 10 * b.d + 100 * c.d from (select 0 d union all select 1 union all select 2 union all select 3 union all select 4 union all select 5 union all select 6 union all select 7 union all select 8 union all select 9) a cross join (select 0 d union all select 1 union all select 2 union all select 3 union all select 4 union all select 5 union all select 6 union all select 7 union all select 8 union all select 9) b cross join (select 0 d union all select 1 union all select 2 union all select 3 union all select 4 union all select 5 union all select 6 union all select 7 union all select 8 union all select 9) c');

        $first->statement(
            "insert into journal_entries (id, number, entry_date, period_id, branch_id, source_type, source_id, source_purpose, status, total_debit, total_credit, description, reversal_of_id, reversed_by_id, payload_fingerprint, posted_at, posted_by, is_auto, created_by, created_at, updated_at)
             select concat('E', lpad(x.k, 25, '0')), concat('JE-', lpad(x.k, 7, '0')), date_add('2026-01-01', interval (x.k mod 360) day), ?, null, 'manual', null, null, 'posted', 1, 1, null, null, null, repeat('0', 64), now(), null, 1, null, now(), now()
             from (select a.n * 1000 + b.n as k from t049_n a cross join t049_n b where a.n < 1500) x",
            [$world['period']],
        );
        $first->statement(
            "insert into journal_lines (id, entry_id, line_no, account_id, debit, credit, created_at)
             select concat('L', lpad(x.k * 2 + s.line_no, 25, '0')), concat('E', lpad(x.k, 25, '0')), s.line_no, if(s.line_no = 1, ?, ?), if(s.line_no = 1, 1, 0), if(s.line_no = 1, 0, 1), now()
             from (select a.n * 1000 + b.n as k from t049_n a cross join t049_n b where a.n < 1500) x cross join (select 1 as line_no union all select 2) s",
            [$world['cash'], $world['sales']],
        );

        $time = static function (callable $report): float {
            $start = microtime(true);
            $report();

            return microtime(true) - $start;
        };

        $timings = [
            'trial balance as at (limit 5 s)' => $time(static fn () => financeEngineAs($sessions['firstName'], static fn () => app(GetTrialBalanceHandler::class)->handle(new GetTrialBalance(['as_at' => '2026-12-31'], $actor)))),
            'balance sheet (limit 5 s)' => $time(static fn () => financeEngineAs($sessions['firstName'], static fn () => app(GetBalanceSheetHandler::class)->handle(new GetBalanceSheet(['as_at' => '2026-12-31'], $actor)))),
            'profit and loss for a year (limit 5 s)' => $time(static fn () => financeEngineAs($sessions['firstName'], static fn () => app(GetProfitAndLossHandler::class)->handle(new GetProfitAndLoss(['from' => '2026-01-01', 'to' => '2026-12-31'], $actor)))),
            'general ledger page (limit 1 s)' => $time(static fn () => financeEngineAs($sessions['firstName'], static fn () => app(GetGeneralLedgerHandler::class)->handle(new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-12-31', 'page_size' => 50], $actor)))),
        ];

        // Recorded, never asserted: a measured miss opens FP-502 or a statements projection, it does not fail this task.
        fwrite(STDERR, "\n[T-049 E-5] ".json_encode($timings)."\n");

        expect(count($timings))->toBe(4);
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('[ENGINE] T-049 E-6: JE-000009 comes before JE-000010 on the engine\'s collation, and a lower-case cursor number is folded to the stored one', function () {
    $db = EngineDatabase::engine();
    $db->recreate(financeEngineTenantName());

    try {
        $sessions = financeEngineTwoSessions();
        $world = financeEngineStatementsWorld($sessions);
        $actor = financeEngineId();

        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000010', '2026-01-10', $world['cash'], $world['sales'], '2.0000');
        financeEngineStatementsEntry($sessions['first'], $world['period'], 'JE-000009', '2026-01-10', $world['cash'], $world['sales'], '1.0000');

        $ledger = static fn (array $extra): array => financeEngineAs($sessions['firstName'], static fn (): array => app(GetGeneralLedgerHandler::class)->handle(
            new GetGeneralLedger(['account_id' => $world['cash'], 'from' => '2026-01-01', 'to' => '2026-01-31'] + $extra, $actor)
        )->toArray());

        $all = $ledger([]);
        $after = $ledger(['after_entry_date' => '2026-01-10', 'after_number' => 'je-000009', 'after_line_no' => 1]);

        expect(array_map(static fn (array $row): string => (string) $row['entry_number'], $all['rows']))->toBe(['JE-000009', 'JE-000010'])
            ->and(array_map(static fn (array $row): string => (string) $row['entry_number'], $after['rows']))->toBe(['JE-000010']);
    } finally {
        DB::purge('t032_second');
        $db->drop(financeEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');
