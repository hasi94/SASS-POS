<?php

use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Journal\LedgerReads;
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
| T-042 step F2 - the cash and bank tables, their keys and their locks, against
| a real MySQL/MariaDB connection. [ENGINE] - NOT VERIFIED while ENGINE_HOLD is
| set.
|--------------------------------------------------------------------------
|
| Only the first case below runs under the hold. Every other case is written for
| gate G-1 and has NEVER BEEN RUN against an engine, exactly as
| JournalSchemaEngineTest was: nothing in this file is claimed to pass, and no
| result of it appears in any report (AC-82). Each is skipped with "ENGINE_HOLD
| (G-1)". Nothing here may reach a real MySQL or MariaDB server before the hold
| is lifted, and the local engine hosts databases that belong to other projects:
| the one database this file touches is created and dropped by its **exact name**
| through EngineDatabase, never by a sweep and never by LIKE.
|
| What each case is, and is not.
|
| - The schema cases (widths, collation, the unique keys, migrating twice) are the
|   [ENGINE] halves of criteria the SQLite stand-in cannot prove: it reports no
|   lengths, folds no collation of its own and stores DECIMAL as a binary number.
| - **The 14-digit sum (AC-35, plan Q-2).** The stand-in rounds
|   99999999999999.9999 on write, before any sum, so the full case can only be
|   proven here: 99999999999999.9999 plus 0.0001 is 100000000000000.0000 exactly.
| - The lock cases are single-process and non-blocking, the shape
|   JournalSchemaEngineTest uses: one session holds a lock, the other, with
|   `innodb_lock_wait_timeout = 1`, times out on it (a lock wait, told apart from
|   a deadlock by its error text), the first commits and the second proceeds. The
|   second session calls the real Rows classes and the real writers, so what is
|   shown is the shipped lock and not a restatement of it.
| - **The snapshot rule** (plan Ruling 9 item 4): under repeatable read a
|   transaction's read view starts at its first plain read, and a locking read
|   does not build one, so a balance read made after the row lock sees a transfer
|   that committed while the lock was awaited. This is engine behaviour no
|   stand-in can show, and AC-57 rests on it.
| - Rows are built with explicit ids and with foreign-key checks off on both
|   sessions, so a movement or a line can be written without its whole parent
|   graph (the locks and keys under test are not the foreign keys).
| - **Not built: the deadlock-and-retry case.** A deadlock needs two statements
|   blocked on each other at one moment, which one process cannot produce. It
|   needs a child process holding one session, and its engine evidence is owed
|   with FP-262, as T-033's was.
| - The two-simultaneous-posts forms (AC-54, AC-66) are shown in their sequential
|   form: the winner's rows are committed or locked, and the loser's statement is
|   the one the handler catches. The unique keys that make the loser lose are
|   shown directly.
*/

function cashEngineTenantName(): string
{
    return 'flexipos_t8test_t042_tenant';
}

function cashEngineMigrate(): string
{
    $name = EngineConnection::connectionName(cashEngineTenantName());
    EngineConnection::connection(cashEngineTenantName());

    expect(Artisan::call('migrate', [
        '--database' => $name,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $name;
}

function cashEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * One migrated database seen through two sessions, foreign-key checks off on both.
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function cashEngineTwoSessions(): array
{
    $firstName = cashEngineMigrate();

    config(['database.connections.t042_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t042_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't042_second'];
}

/**
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function cashEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');

    config(['tenancy.connection' => $connectionName]);

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
    }
}

function cashEngineExpectLockWait(callable $work): void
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
function cashEngineAccount(array $overrides = []): array
{
    $id = cashEngineId();

    return array_merge([
        'id' => $id, 'code' => 'FA-'.substr($id, -8), 'name' => 'Account '.substr($id, -8), 'type' => 'cash_drawer', 'account_id' => cashEngineId(),
        'branch_id' => null, 'bank_name' => null, 'branch_name' => null, 'account_no' => null, 'iban' => null, 'swift' => null,
        'is_active' => true, 'allow_negative' => false, 'notes' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cashEngineLeg(string $account, string $type, string $transferId, array $overrides = []): array
{
    return array_merge([
        'id' => cashEngineId(), 'financial_account_id' => $account, 'type' => $type, 'transaction_date' => '2031-01-15',
        'amount' => $type === 'transfer_out' ? '-10.0000' : '10.0000', 'reference' => null, 'contra_financial_account_id' => null, 'description' => null,
        'status' => 'pending', 'journal_entry_id' => null, 'transfer_id' => $transferId, 'reversal_entry_id' => null, 'reversal_date' => null,
        'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cashEngineEntry(string $number, string $amount, array $overrides = []): array
{
    return array_merge([
        'id' => cashEngineId(), 'number' => $number, 'entry_date' => '2031-01-15', 'period_id' => cashEngineId(), 'branch_id' => null,
        'source_type' => 'manual', 'source_id' => null, 'source_purpose' => null, 'status' => 'posted',
        'total_debit' => $amount, 'total_credit' => $amount, 'description' => null, 'reversal_of_id' => null, 'reversed_by_id' => null,
        'payload_fingerprint' => str_repeat('a', 64), 'posted_at' => now(), 'posted_by' => null, 'is_auto' => false,
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cashEngineLine(string $entry, string $account, int $lineNo, string $debit, string $credit, array $overrides = []): array
{
    return array_merge([
        'id' => cashEngineId(), 'entry_id' => $entry, 'line_no' => $lineNo, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit,
        'memo' => null, 'branch_id' => null, 'location_id' => null, 'department_id' => null, 'employee_id' => null, 'customer_id' => null,
        'supplier_id' => null, 'product_id' => null, 'created_at' => now(),
    ], $overrides);
}

/**
 * One balanced entry that debits `$debitAccount` and credits `$creditAccount` for `$amount`.
 */
function cashEngineTransferEntry(Connection $connection, string $number, string $debitAccount, string $creditAccount, string $amount): string
{
    $entry = cashEngineEntry($number, $amount);

    $connection->table('journal_entries')->insert($entry);
    $connection->table('journal_lines')->insert([
        cashEngineLine($entry['id'], $debitAccount, 1, $amount, '0.0000'),
        cashEngineLine($entry['id'], $creditAccount, 2, '0.0000', $amount),
    ]);

    return $entry['id'];
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(cashEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-76: every identifier column is CHAR(26) ascii_bin, the amount DECIMAL(18,4), (transfer_id, type) is unique; migrating twice is a no-op', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        $connection = $sessions['first'];

        $identifiers = [
            'financial_accounts' => ['id', 'account_id', 'branch_id', 'created_by', 'live_account_key'],
            'bank_transactions' => ['id', 'financial_account_id', 'contra_financial_account_id', 'journal_entry_id', 'transfer_id', 'reversal_entry_id', 'reversed_by', 'created_by'],
        ];

        foreach ($identifiers as $table => $columns) {
            foreach ($columns as $column) {
                $row = $connection->selectOne(
                    'select column_type, collation_name from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?',
                    [$tenantName, $table, $column]
                );

                expect($row)->not->toBeNull("Expected [{$table}.{$column}] to exist.")
                    ->and(strtolower((string) $row->column_type))->toBe('char(26)', "[{$table}.{$column}]")
                    ->and(strtolower((string) $row->collation_name))->toBe('ascii_bin', "[{$table}.{$column}]");
            }
        }

        $type = $connection->selectOne(
            'select column_type from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?',
            [$tenantName, 'bank_transactions', 'amount']
        );

        expect(strtolower((string) $type->column_type))->toBe('decimal(18,4)');

        // A transfer id holds at most one movement of each kind; rows with no transfer id are not constrained.
        $transfer = cashEngineId();
        $account = cashEngineAccount();

        $connection->table('financial_accounts')->insert($account);
        $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_out', $transfer));
        $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_in', $transfer));

        expect(fn () => $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_out', $transfer)))->toThrow(UniqueConstraintViolationException::class);

        $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_out', cashEngineId(), ['transfer_id' => null]));
        $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_out', cashEngineId(), ['transfer_id' => null]));

        expect($connection->table('bank_transactions')->whereNull('transfer_id')->count())->toBe(2);

        $before = $connection->select('select table_name from information_schema.tables where table_schema = ?', [$tenantName]);

        expect(Artisan::call('migrate', ['--database' => $sessions['firstName'], '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0)
            ->and($connection->select('select table_name from information_schema.tables where table_schema = ?', [$tenantName]))->toEqual($before);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-31: the code is unique under the engine\'s collation (cash-1 against CASH-1), and one live holder per ledger account, sequentially', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        $connection = $sessions['first'];
        $ledger = cashEngineId();

        $connection->table('financial_accounts')->insert(cashEngineAccount(['code' => 'CASH-1', 'account_id' => $ledger]));

        // The same code in another letter case collides: the column's collation is case-insensitive.
        expect(fn () => $connection->table('financial_accounts')->insert(cashEngineAccount(['code' => 'cash-1'])))->toThrow(UniqueConstraintViolationException::class);

        // A second live holder of the ledger account is refused; once the first is soft-deleted a second is accepted.
        expect(fn () => $connection->table('financial_accounts')->insert(cashEngineAccount(['code' => 'CASH-2', 'account_id' => $ledger])))->toThrow(UniqueConstraintViolationException::class);

        $connection->table('financial_accounts')->where('code', 'CASH-1')->update(['deleted_at' => now()]);
        $connection->table('financial_accounts')->insert(cashEngineAccount(['code' => 'CASH-2', 'account_id' => $ledger]));

        // A soft-deleted holder keeps its code reserved.
        expect(fn () => $connection->table('financial_accounts')->insert(cashEngineAccount(['code' => 'CASH-1'])))->toThrow(UniqueConstraintViolationException::class)
            ->and($connection->table('financial_accounts')->where('account_id', $ledger)->whereNull('deleted_at')->count())->toBe(1);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-35 (plan Q-2): 99999999999999.9999 plus 0.0001 is 100000000000000.0000 exactly, and 0.1 plus 0.2 is 0.3000', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        $connection = $sessions['first'];
        $ledger = cashEngineId();
        $other = cashEngineId();

        cashEngineTransferEntry($connection, 'JE-900001', $ledger, $other, '99999999999999.9999');
        cashEngineTransferEntry($connection, 'JE-900002', $ledger, $other, '0.0001');

        $balance = static fn (string $account): string => cashEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($account));

        // The wide figure: the sum exceeds 14 integer digits and is returned in full, as a string.
        expect($balance($ledger))->toBe('100000000000000.0000')
            ->and($balance($other))->toBe('-100000000000000.0000');

        $small = cashEngineId();
        $smallOther = cashEngineId();

        cashEngineTransferEntry($connection, 'JE-900003', $small, $smallOther, '0.1000');
        cashEngineTransferEntry($connection, 'JE-900004', $small, $smallOther, '0.2000');

        expect($balance($small))->toBe('0.3000');
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-38: the balance read uses the (account_id, entry_id) index over 200 000 lines, and is timed', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        $connection = $sessions['first'];
        $ledger = cashEngineId();
        $other = cashEngineId();

        // 1 000 entries of 100 lines each, all on one ledger account, balanced against another.
        for ($batch = 1; $batch <= 1000; $batch++) {
            $entry = cashEngineEntry(sprintf('JE-%06d', 900000 + $batch), '100.0000');
            $connection->table('journal_entries')->insert($entry);

            $lines = [];

            for ($line = 1; $line <= 50; $line++) {
                $lines[] = cashEngineLine($entry['id'], $ledger, $line, '2.0000', '0.0000');
                $lines[] = cashEngineLine($entry['id'], $other, 50 + $line, '0.0000', '2.0000');
            }

            $connection->table('journal_lines')->insert($lines);
        }

        $plan = $connection->select(
            'explain select coalesce(sum(l.debit), 0), coalesce(sum(l.credit), 0) from journal_lines as l inner join journal_entries as e on e.id = l.entry_id where e.status <> ? and l.account_id = ?',
            ['draft', $ledger]
        );
        $keys = array_map(static fn (object $row): string => strtolower((string) ($row->key ?? $row->Key ?? '')), $plan);

        expect(implode(',', $keys))->toContain('account_id');

        $started = microtime(true);
        $balance = cashEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));
        $elapsed = microtime(true) - $started;

        // 100 000 debit lines of 2.0000 on the ledger account. The ceiling is a first guess to confirm at G-1.
        expect($balance)->toBe('200000.0000')->and($elapsed)->toBeLessThan(1.0);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-54: a movement insert for a transfer id the other session holds waits, and after it commits is refused with the unique violation the loser path catches', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $account = cashEngineAccount();
        $first->table('financial_accounts')->insert($account);
        $transfer = cashEngineId();

        $insert = static fn (Connection $connection) => $connection->table('bank_transactions')->insert(cashEngineLeg($account['id'], 'transfer_out', $transfer));

        $first->beginTransaction();

        try {
            $insert($first);

            cashEngineExpectLockWait(static fn () => $insert($second));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        expect(fn () => $insert($second))->toThrow(UniqueConstraintViolationException::class)
            ->and($first->table('bank_transactions')->where('transfer_id', $transfer)->count())->toBe(1);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-54: a post for the whole balance that lost the race reads a balance that already counts the winner, and finds the winner\'s legs in the same view', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;

        $ledger = cashEngineId();
        $other = cashEngineId();
        $account = cashEngineAccount(['account_id' => $ledger]);
        $contra = cashEngineAccount();
        $first->table('financial_accounts')->insert([$account, $contra]);
        cashEngineTransferEntry($first, 'JE-910001', $ledger, $other, '100.0000');

        $transfer = cashEngineId();

        $balance = static fn (string $session): string => cashEngineAs($session, static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));
        $legs = static fn (string $session): array => cashEngineAs($session, static fn (): array => app(BankTransactionRows::class)->legsOfTransferUnlocked($transfer));

        // The loser (session 1) holds its row lock and has built no read view. The winner (session 2) then commits one
        // entry and both legs under the transfer id, moving the whole 100.0000 out of the ledger account. The loser's
        // amount equals the balance it expected, so the balance it now reads is 0.0000 and the amount is over it: only
        // the winner's legs, read in the same view as that balance, tell the loser that it is a replay, not an overdraft.
        $first->beginTransaction();

        try {
            cashEngineAs($sessions['firstName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

            $second->beginTransaction();

            try {
                $entry = cashEngineTransferEntry($second, 'JE-910002', $other, $ledger, '100.0000');
                $second->table('bank_transactions')->insert([
                    cashEngineLeg($account['id'], 'transfer_out', $transfer, ['amount' => '-100.0000', 'contra_financial_account_id' => $contra['id'], 'journal_entry_id' => $entry]),
                    cashEngineLeg($contra['id'], 'transfer_in', $transfer, ['amount' => '100.0000', 'contra_financial_account_id' => $account['id'], 'journal_entry_id' => $entry]),
                ]);
                $second->commit();
            } finally {
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
            }

            expect($balance($sessions['firstName']))->toBe('0.0000')
                ->and(count($legs($sessions['firstName'])))->toBe(2);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-57: a transfer holding the financial account rows makes the next one wait at the first of them, in ascending id order, and never deadlocks A to B against B to A', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first] = $sessions;

        $a = cashEngineAccount(['id' => '00000000000000000000000AAA']);
        $b = cashEngineAccount(['id' => '00000000000000000000000BBB']);
        $first->table('financial_accounts')->insert([$a, $b]);

        $lock = static fn (string $session, string $id): ?object => cashEngineAs($session, static fn (): ?object => app(FinancialAccountRows::class)->anyForUpdate($id));

        // Session 1 takes both rows in ascending order, the way every transfer does, whichever way the money moves.
        $first->beginTransaction();

        try {
            $lock($sessions['firstName'], $a['id']);
            $lock($sessions['firstName'], $b['id']);

            // Session 2, moving money the other way, still takes A first (ascending), so it waits at A and holds nothing.
            cashEngineExpectLockWait(static fn () => $lock($sessions['secondName'], $a['id']));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $row = $lock($sessions['secondName'], $a['id']);

        expect((string) ($row->id ?? ''))->toBe($a['id']);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] plan Ruling 9 item 4: a balance read made after the row lock sees a transfer that committed while the lock was awaited', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;

        $ledger = cashEngineId();
        $other = cashEngineId();
        $account = cashEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);
        cashEngineTransferEntry($first, 'JE-900001', $ledger, $other, '100.0000');

        $balance = static fn (string $session): string => cashEngineAs($session, static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));

        // Session 1 begins and takes its row lock: a locking read builds no read view. Session 2 then commits a spend of
        // 70.0000 from the ledger account. Session 1's first plain read, made now, must see it (repeatable read starts
        // its snapshot at that read), so a second transfer out cannot overdraw on a stale balance.
        $first->beginTransaction();

        try {
            cashEngineAs($sessions['firstName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

            cashEngineTransferEntry($second, 'JE-900002', $other, $ledger, '70.0000');

            expect($balance($sessions['firstName']))->toBe('30.0000');

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-58: a deactivation in flight makes the next writer wait, and after it commits the next writer sees the account inactive', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first] = $sessions;
        $account = cashEngineAccount();
        $first->table('financial_accounts')->insert($account);

        $lock = static fn (string $session) => cashEngineAs($session, static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

        $first->beginTransaction();

        try {
            $lock($sessions['firstName']);

            cashEngineAs($sessions['firstName'], static fn () => app(FinancialAccountWriter::class)->update($account['id'], ['is_active' => false], now()->format('Y-m-d H:i:s.v')));

            cashEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $row = $lock($sessions['secondName']);

        expect((int) $row->is_active)->toBe(0);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-66: a second reversal waits on the legs the first holds, then finds them cancelled and its compare-and-set changes no row', function () {
    $db = EngineDatabase::engine();
    $tenantName = cashEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = cashEngineTwoSessions();
        ['first' => $first] = $sessions;
        $from = cashEngineAccount();
        $to = cashEngineAccount();
        $transfer = cashEngineId();
        $first->table('financial_accounts')->insert([$from, $to]);
        $first->table('bank_transactions')->insert([
            cashEngineLeg($from['id'], 'transfer_out', $transfer, ['contra_financial_account_id' => $to['id']]),
            cashEngineLeg($to['id'], 'transfer_in', $transfer, ['contra_financial_account_id' => $from['id']]),
        ]);

        $lock = static fn (string $session) => cashEngineAs($session, static fn () => app(BankTransactionRows::class)->legsOfTransferForUpdate($transfer));
        $flip = static fn (string $session): int => cashEngineAs($session, static fn (): int => app(BankTransactionWriter::class)->markTransferReversed(
            $transfer, cashEngineId(), '2031-01-20', 'Mistake', cashEngineId(), now()->format('Y-m-d H:i:s.v'),
        ));

        $first->beginTransaction();

        try {
            expect($lock($sessions['firstName']))->toHaveCount(2);

            cashEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

            expect($flip($sessions['firstName']))->toBe(2);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $legs = $lock($sessions['secondName']);

        expect(array_map(static fn (object $leg): string => (string) $leg->status, $legs))->toBe(['cancelled', 'cancelled'])
            ->and($flip($sessions['secondName']))->toBe(0);
    } finally {
        DB::purge('t042_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
