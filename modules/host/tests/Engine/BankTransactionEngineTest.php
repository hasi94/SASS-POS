<?php

use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Journal\JournalWriter;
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
use PHPUnit\Framework\Assert;

/*
|--------------------------------------------------------------------------
| T-043 step F2 - the bank transaction locks and keys against a real
| MySQL/MariaDB connection. [ENGINE] - NOT VERIFIED while ENGINE_HOLD is set.
|--------------------------------------------------------------------------
|
| Only the first case below runs under the hold. Every other case is written for
| gate G-1 and has NEVER BEEN RUN against an engine, exactly as
| CashSchemaEngineTest was: nothing in this file is claimed to pass, and no
| result of it appears in any report (AC-69). Each is skipped with "ENGINE_HOLD
| (G-1)". Nothing here may reach a real MySQL or MariaDB server before the hold
| is lifted, and the local engine hosts databases that belong to other projects:
| the one database this file touches is created and dropped by its **exact name**
| through EngineDatabase, never by a sweep and never by LIKE.
|
| T-043 adds no schema, so there is no schema case: the engine cases are the lock
| and key behaviour no stand-in can show, each through the shipped Rows and
| Writer classes, so what is shown is the shipped lock and not a restatement.
|
| - The lock cases are single-process and non-blocking, the shape of
|   CashSchemaEngineTest: one session holds a lock, the other, with
|   `innodb_lock_wait_timeout = 1`, times out on it (a lock wait, told apart from
|   a deadlock by its error text), the first commits and the second proceeds.
| - **The snapshot rule** (plan Ruling 7 item 4): under repeatable read a
|   transaction's read view starts at its first plain read, and a locking read
|   builds none, so the plain look-up of the movement made after the financial
|   account's lock, and the balance read that follows it, see a movement and a
|   posting that committed while the lock was awaited. That is what makes the
|   same-id race (AC-32), the overdraft rule (AC-36) and the lost-race answer hold,
|   and it is engine behaviour no stand-in can show.
| - Rows are built with explicit ids and with foreign-key checks off on both
|   sessions, so a movement or a line can be written without its whole parent
|   graph (the locks and keys under test are not the foreign keys).
| - **Not built: the deadlock-and-retry case.** A deadlock needs two statements
|   blocked on each other at one moment, which one process cannot produce. It
|   needs a child process holding one session, and its engine evidence is owed
|   with FP-262, as T-042's was.
| - The two-simultaneous-posts forms (AC-32, AC-48) are shown in their sequential
|   form: the winner's rows are committed or locked, and the loser's statement is
|   the one the handler catches.
*/

function btxEngineTenantName(): string
{
    return 'flexipos_t8test_t043_tenant';
}

function btxEngineMigrate(): string
{
    $name = EngineConnection::connectionName(btxEngineTenantName());
    EngineConnection::connection(btxEngineTenantName());

    expect(Artisan::call('migrate', [
        '--database' => $name,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $name;
}

function btxEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * One migrated database seen through two sessions, foreign-key checks off on both.
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function btxEngineTwoSessions(): array
{
    $firstName = btxEngineMigrate();

    config(['database.connections.t043_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t043_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't043_second'];
}

/**
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function btxEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');

    config(['tenancy.connection' => $connectionName]);

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
    }
}

function btxEngineExpectLockWait(callable $work): void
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
function btxEngineAccount(array $overrides = []): array
{
    $id = btxEngineId();

    return array_merge([
        'id' => $id, 'code' => 'FA-'.substr($id, -8), 'name' => 'Account '.substr($id, -8), 'type' => 'bank', 'account_id' => btxEngineId(),
        'branch_id' => null, 'bank_name' => null, 'branch_name' => null, 'account_no' => null, 'iban' => null, 'swift' => null,
        'is_active' => true, 'allow_negative' => false, 'notes' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

/**
 * A bank transaction row, a deposit by default, signed.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function btxEngineMovement(string $account, array $overrides = []): array
{
    return array_merge([
        'id' => btxEngineId(), 'financial_account_id' => $account, 'type' => 'deposit', 'transaction_date' => '2031-01-15', 'amount' => '10.0000',
        'reference' => null, 'contra_financial_account_id' => null, 'description' => null, 'status' => 'pending', 'journal_entry_id' => null,
        'transfer_id' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null,
        'reversed_by' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function btxEngineEntry(string $number, string $amount, array $overrides = []): array
{
    return array_merge([
        'id' => btxEngineId(), 'number' => $number, 'entry_date' => '2031-01-15', 'period_id' => btxEngineId(), 'branch_id' => null,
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
function btxEngineLine(string $entry, string $account, int $lineNo, string $debit, string $credit, array $overrides = []): array
{
    return array_merge([
        'id' => btxEngineId(), 'entry_id' => $entry, 'line_no' => $lineNo, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit,
        'memo' => null, 'branch_id' => null, 'location_id' => null, 'department_id' => null, 'employee_id' => null, 'customer_id' => null,
        'supplier_id' => null, 'product_id' => null, 'created_at' => now(),
    ], $overrides);
}

/**
 * One balanced entry that debits `$debitAccount` and credits `$creditAccount` for `$amount`.
 */
function btxEngineBalancedEntry(Connection $connection, string $number, string $debitAccount, string $creditAccount, string $amount): string
{
    $entry = btxEngineEntry($number, $amount);

    $connection->table('journal_entries')->insert($entry);
    $connection->table('journal_lines')->insert([
        btxEngineLine($entry['id'], $debitAccount, 1, $amount, '0.0000'),
        btxEngineLine($entry['id'], $creditAccount, 2, '0.0000', $amount),
    ]);

    return $entry['id'];
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(btxEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-32: a movement insert for an id the other session holds waits, and after it commits is refused with the unique violation the loser path catches, whichever account and type it names', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $bank = btxEngineAccount();
        $till = btxEngineAccount(['type' => 'cash_drawer']);
        $first->table('financial_accounts')->insert([$bank, $till]);
        $id = btxEngineId();

        // The winner: a deposit on the bank account. The loser: the same id as a cash in on the till (a different journal key,
        // so its entry would have posted; the primary key is what stops it).
        $winner = static fn (string $session) => btxEngineAs($session, static fn () => app(BankTransactionWriter::class)->insertTransaction(btxEngineMovement($bank['id'], ['id' => $id])));
        $loser = static fn (string $session) => btxEngineAs($session, static fn () => app(BankTransactionWriter::class)->insertTransaction(btxEngineMovement($till['id'], ['id' => $id, 'type' => 'cash_in'])));

        $first->beginTransaction();

        try {
            $winner($sessions['firstName']);

            btxEngineExpectLockWait(static fn () => $loser($sessions['secondName']));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // After the commit the loser's insert is a duplicate key: the writer hands back a unique violation with no bindings,
        // which the handler turns into the winner's answer.
        $caught = null;

        try {
            $loser($sessions['secondName']);
        } catch (UniqueConstraintViolationException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(UniqueConstraintViolationException::class)
            ->and($caught->getBindings())->toBe([])
            ->and($second->table('bank_transactions')->where('id', $id)->count())->toBe(1)
            ->and((string) $second->table('bank_transactions')->where('id', $id)->value('type'))->toBe('deposit');
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-32 and the snapshot rule (plan Ruling 7 item 4): after the financial account lock, the plain look-up and the balance read see a movement and a posting that committed while the lock was awaited', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;

        $ledger = btxEngineId();
        $other = btxEngineId();
        $account = btxEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);
        btxEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '100.0000');
        $id = btxEngineId();

        // Session 1 begins and takes its row lock: a locking read builds no read view. Session 2 then commits a whole-balance
        // withdrawal under the id (its movement and its posting). Session 1's first plain reads, made now, build the view
        // now and must see both: the look-up finds the winner (so the loser answers it before judging the balance) and the
        // balance is already spent.
        $first->beginTransaction();

        try {
            btxEngineAs($sessions['firstName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

            $second->table('bank_transactions')->insert(btxEngineMovement($account['id'], ['id' => $id, 'type' => 'withdrawal', 'amount' => '-100.0000']));
            btxEngineBalancedEntry($second, 'JE-900002', $other, $ledger, '100.0000');

            $found = btxEngineAs($sessions['firstName'], static fn (): ?object => app(BankTransactionRows::class)->byIdUnlocked($id));
            $balance = btxEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));

            Assert::assertNotNull($found, 'the look-up made after the lock must see the winner');
            expect($balance)->toBe('0.0000');

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-36: two money-out transactions, or a money-out and a transfer out, from one account serialise on its row: the second waits at the financial account', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first] = $sessions;
        $account = btxEngineAccount();
        $first->table('financial_accounts')->insert($account);

        // Every writer that moves money out of the account takes this one lock first: a bank transaction post or reversal and
        // a transfer post or reversal alike (they share `FinancialAccountRows::anyForUpdate`).
        $lock = static fn (string $session): ?object => btxEngineAs($session, static fn (): ?object => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

        $first->beginTransaction();

        try {
            $lock($sessions['firstName']);

            btxEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $row = $lock($sessions['secondName']);

        expect((string) ($row->id ?? ''))->toBe($account['id']);
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-38: a deactivation and a flag change in flight make the next writer wait, and after the commit it sees the new state', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first] = $sessions;
        $account = btxEngineAccount();
        $first->table('financial_accounts')->insert($account);

        $lock = static fn (string $session) => btxEngineAs($session, static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));
        $stamp = now()->format('Y-m-d H:i:s.v');

        foreach ([['is_active', false], ['allow_negative', true]] as [$column, $value]) {
            $first->beginTransaction();

            try {
                $lock($sessions['firstName']);

                btxEngineAs($sessions['firstName'], static fn () => app(FinancialAccountWriter::class)->update($account['id'], [$column => $value], $stamp));

                btxEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

                $first->commit();
            } finally {
                if ($first->transactionLevel() > 0) {
                    $first->rollBack();
                }
            }

            $row = $lock($sessions['secondName']);

            expect((int) $row->{$column})->toBe($value ? 1 : 0);
        }
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-48: a second reversal waits on the movement the first holds, then finds it cancelled and its compare-and-set changes no row', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first] = $sessions;
        $account = btxEngineAccount();
        $first->table('financial_accounts')->insert($account);
        $movement = btxEngineMovement($account['id']);
        $first->table('bank_transactions')->insert($movement);

        $lock = static fn (string $session): ?object => btxEngineAs($session, static fn (): ?object => app(BankTransactionRows::class)->byIdForUpdate($movement['id']));
        $flip = static fn (string $session): int => btxEngineAs($session, static fn (): int => app(BankTransactionWriter::class)->markTransactionReversed(
            $movement['id'], btxEngineId(), '2031-01-20', 'Mistake', btxEngineId(), now()->format('Y-m-d H:i:s.v'),
        ));

        $first->beginTransaction();

        try {
            Assert::assertNotNull($lock($sessions['firstName']));

            btxEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

            expect($flip($sessions['firstName']))->toBe(1);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $locked = $lock($sessions['secondName']);

        Assert::assertNotNull($locked);
        expect((string) $locked->status)->toBe('cancelled')
            ->and($flip($sessions['secondName']))->toBe(0);
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-47 and the snapshot rule (T-043 review W-1): after the movement lock, the entry\'s locking read waits for a session that is reversing it through the contract, then sees it reversed, and the balance read made after it sees the reversal\'s posting', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;

        $ledger = btxEngineId();
        $other = btxEngineId();
        $account = btxEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);
        $original = btxEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '100.0000');

        $lock = static fn (string $session): ?object => btxEngineAs($session, static fn (): ?object => app(JournalRows::class)->entryForUpdate($original));

        // Session 2 is the reversal handler: its transaction is open, its locks so far taken, and it has made no plain read.
        // Session 1 is a reversal through the posting contract, which holds the entry's lock and has not committed: the
        // handler's locking read of the entry waits for it. The contract's reversal then commits (the entry `reversed`, its
        // reversal posted), and the same locking read, repeated, answers the committed state, not an earlier one.
        $second->beginTransaction();
        $first->beginTransaction();

        try {
            Assert::assertNotNull($lock($sessions['firstName']));

            btxEngineExpectLockWait(static fn () => $lock($sessions['secondName']));

            $reversal = btxEngineBalancedEntry($first, 'JE-900002', $other, $ledger, '100.0000');

            Assert::assertSame(1, btxEngineAs($sessions['firstName'], static fn (): int => app(JournalWriter::class)->markReversed($original, $reversal, now()->format('Y-m-d H:i:s.v'))));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        try {
            $locked = $lock($sessions['secondName']);

            Assert::assertNotNull($locked);
            expect((string) $locked->status)->toBe('reversed');

            // The locking read built no read view: the first plain read of session 2 is this one, made now, and it sees the
            // reversal's posting, so an overdraft check that did run would judge the balance as the contract left it.
            $balance = btxEngineAs($sessions['secondName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));

            expect($balance)->toBe('0.0000');

            $second->commit();
        } finally {
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
        }
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-53: the movement page reads through the (financial_account_id, transaction_date) index', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first] = $sessions;
        $account = btxEngineAccount();
        $first->table('financial_accounts')->insert($account);
        $first->table('bank_transactions')->insert(array_map(
            static fn (int $day): array => btxEngineMovement($account['id'], ['transaction_date' => sprintf('2031-01-%02d', $day)]),
            range(1, 20),
        ));

        $plan = $first->select(
            'explain select * from bank_transactions where financial_account_id = ? order by transaction_date desc, id desc limit 51',
            [$account['id']],
        );
        $keys = array_map(static fn (object $row): string => strtolower((string) ($row->key ?? $row->Key ?? '')), $plan);

        expect(implode(',', $keys))->toContain('financial_account_id');
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-69 (wide number): 99999999999999.9999 plus 0.0001 is 100000000000000.0000 exactly, and a signed movement of that size is stored whole', function () {
    $db = EngineDatabase::engine();
    $tenantName = btxEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = btxEngineTwoSessions();
        ['first' => $first] = $sessions;
        $ledger = btxEngineId();
        $other = btxEngineId();
        $account = btxEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);

        btxEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '99999999999999.9999');
        btxEngineBalancedEntry($first, 'JE-900002', $ledger, $other, '0.0001');

        $first->table('bank_transactions')->insert(btxEngineMovement($account['id'], ['type' => 'withdrawal', 'amount' => '-99999999999999.9999']));

        $balance = btxEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));
        $stored = btxEngineAs($sessions['firstName'], static fn (): ?object => app(BankTransactionRows::class)->movementsPageUnlocked($account['id'], [], 10, null, null)[0] ?? null);

        Assert::assertNotNull($stored);
        expect($balance)->toBe('100000000000000.0000')
            ->and((string) $stored->amount)->toBe('-99999999999999.9999');
    } finally {
        DB::purge('t043_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
