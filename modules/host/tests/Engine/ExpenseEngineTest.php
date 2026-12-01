<?php

use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseWriter;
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
| T-046 step J2 - the expense locks and keys against a real MySQL/MariaDB
| connection. [ENGINE] - NOT VERIFIED while ENGINE_HOLD is set.
|--------------------------------------------------------------------------
|
| Only the first case below runs under the hold. Every other case is written for
| gate G-1 and has NEVER BEEN RUN against an engine, exactly as
| BankTransactionEngineTest was: nothing in this file is claimed to pass, and no
| result of it appears in any report (AC-73). Each is skipped with "ENGINE_HOLD
| (G-1)". Nothing here may reach a real MySQL or MariaDB server before the hold
| is lifted, and the local engine hosts databases that belong to other projects:
| the one database this file touches is created and dropped by its **exact name**
| through EngineDatabase, never by a sweep and never by LIKE.
|
| T-046 adds three tables, but the schema cases of CashSchemaEngineTest's shape
| are folded into the key cases below (the unique keys and the page plan); the
| rest are the lock and key behaviour no stand-in can show, each through the
| shipped Rows and Writer classes, so what is shown is the shipped lock and not a
| restatement.
|
| - The lock cases are single-process and non-blocking, the shape of
|   BankTransactionEngineTest: one session holds a lock, the other, with
|   `innodb_lock_wait_timeout = 1`, times out on it (a lock wait, told apart from
|   a deadlock by its error text), the first commits and the second proceeds.
| - **The snapshot rule** (plan Ruling 11 item 5): under repeatable read a
|   transaction's read view starts at its first plain read, and a locking read
|   builds none, so the payment's second look and the balance made after the
|   financial account's and the expense's locks see a payment and a posting that
|   committed while those locks were awaited.
| - Rows are built with explicit ids and with foreign-key checks off on both
|   sessions, so a row can be written without its whole parent graph (the locks
|   and keys under test are not the foreign keys).
| - **Not built: the deadlock-and-retry case.** A deadlock needs two statements
|   blocked on each other at one moment, which one process cannot produce. It
|   needs a child process holding one session, and its engine evidence is owed
|   with the T-042 and T-043 evidence (FP-465).
| - The two-simultaneous-requests forms are shown in their sequential form: the
|   winner's rows are committed or locked, and the loser's statement is the one
|   the handler catches.
*/

function expEngineTenantName(): string
{
    return 'flexipos_t8test_t046_tenant';
}

function expEngineMigrate(): string
{
    $name = EngineConnection::connectionName(expEngineTenantName());
    EngineConnection::connection(expEngineTenantName());

    expect(Artisan::call('migrate', [
        '--database' => $name,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $name;
}

function expEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * One migrated database seen through two sessions, foreign-key checks off on both.
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function expEngineTwoSessions(): array
{
    $firstName = expEngineMigrate();

    config(['database.connections.t046_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t046_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't046_second'];
}

/**
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function expEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');

    config(['tenancy.connection' => $connectionName]);

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
    }
}

function expEngineExpectLockWait(callable $work): void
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
function expEngineCategory(array $overrides = []): array
{
    $id = expEngineId();

    return array_merge([
        'id' => $id, 'code' => 'C-'.substr($id, -10), 'name' => 'Category '.substr($id, -8), 'account_id' => expEngineId(), 'is_active' => true,
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function expEngineExpense(string $category, array $overrides = []): array
{
    return array_merge([
        'id' => expEngineId(), 'category_id' => $category, 'branch_id' => expEngineId(), 'expense_date' => '2031-01-15', 'amount' => '25.0000',
        'reference' => null, 'description' => 'A bill', 'status' => 'approved', 'created_by' => expEngineId(), 'approved_by' => null, 'approved_at' => null,
        'rejected_by' => null, 'rejected_at' => null, 'rejected_reason' => null, 'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null,
        'posted_at' => null, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function expEnginePayment(string $expense, string $account, array $overrides = []): array
{
    return array_merge([
        'id' => expEngineId(), 'expense_id' => $expense, 'financial_account_id' => $account, 'payment_date' => '2031-01-15', 'amount' => '25.0000',
        'reference' => null, 'status' => 'paid', 'bank_transaction_id' => null, 'journal_entry_id' => null, 'created_by' => null, 'reversal_entry_id' => null,
        'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function expEngineAccount(array $overrides = []): array
{
    $id = expEngineId();

    return array_merge([
        'id' => $id, 'code' => 'FA-'.substr($id, -8), 'name' => 'Account '.substr($id, -8), 'type' => 'bank', 'account_id' => expEngineId(),
        'branch_id' => null, 'bank_name' => null, 'branch_name' => null, 'account_no' => null, 'iban' => null, 'swift' => null,
        'is_active' => true, 'allow_negative' => false, 'notes' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

/**
 * One balanced entry that debits `$debitAccount` and credits `$creditAccount` for `$amount`.
 */
function expEngineBalancedEntry(Connection $connection, string $number, string $debitAccount, string $creditAccount, string $amount): string
{
    $id = expEngineId();

    $connection->table('journal_entries')->insert([
        'id' => $id, 'number' => $number, 'entry_date' => '2031-01-15', 'period_id' => expEngineId(), 'branch_id' => null, 'source_type' => 'manual',
        'source_id' => null, 'source_purpose' => null, 'status' => 'posted', 'total_debit' => $amount, 'total_credit' => $amount, 'description' => null,
        'reversal_of_id' => null, 'reversed_by_id' => null, 'payload_fingerprint' => str_repeat('a', 64), 'posted_at' => now(), 'posted_by' => null,
        'is_auto' => false, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $connection->table('journal_lines')->insert([
        ['id' => expEngineId(), 'entry_id' => $id, 'line_no' => 1, 'account_id' => $debitAccount, 'debit' => $amount, 'credit' => '0.0000', 'memo' => null, 'branch_id' => null,
            'location_id' => null, 'department_id' => null, 'employee_id' => null, 'customer_id' => null, 'supplier_id' => null, 'product_id' => null, 'created_at' => now()],
        ['id' => expEngineId(), 'entry_id' => $id, 'line_no' => 2, 'account_id' => $creditAccount, 'debit' => '0.0000', 'credit' => $amount, 'memo' => null, 'branch_id' => null,
            'location_id' => null, 'department_id' => null, 'employee_id' => null, 'customer_id' => null, 'supplier_id' => null, 'product_id' => null, 'created_at' => now()],
    ]);

    return $id;
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(expEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-22: two recordings of one id: the second insert waits on the first, and after the commit is refused with the unique violation the loser path catches', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $row = expEngineExpense($category['id'], ['status' => 'submitted']);

        $write = static fn (string $session) => expEngineAs($session, static fn () => app(ExpenseWriter::class)->insert($row));

        $first->beginTransaction();

        try {
            $write($sessions['firstName']);

            expEngineExpectLockWait(static fn () => $write($sessions['secondName']));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $caught = null;

        try {
            $write($sessions['secondName']);
        } catch (UniqueConstraintViolationException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(UniqueConstraintViolationException::class)
            ->and($caught->getBindings())->toBe([])
            ->and($second->table('expenses')->where('id', $row['id'])->count())->toBe(1);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-29: a second decision waits on the expense row the first holds, then finds it decided and its compare-and-set changes no row; a cancellation against a payment is the same', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $row = expEngineExpense($category['id'], ['status' => 'submitted']);
        $first->table('expenses')->insert($row);
        $actor = expEngineId();

        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static fn () => app(ExpenseRows::class)->byIdForUpdate($row['id']));

            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(ExpenseRows::class)->byIdForUpdate($row['id'])));

            expect(expEngineAs($sessions['firstName'], static fn (): int => app(ExpenseWriter::class)->approve($row['id'], $actor, '2031-01-15 10:00:00.000')))->toBe(1);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // The loser now holds the lock, reads the row as approved, and its reject and cancel-from-submitted change nothing.
        $changed = expEngineAs($sessions['secondName'], static function () use ($row, $actor): array {
            $locked = app(ExpenseRows::class)->byIdForUpdate($row['id']);

            return [
                (string) $locked->status,
                app(ExpenseWriter::class)->reject($row['id'], $actor, 'No', '2031-01-15 10:00:01.000'),
                app(ExpenseWriter::class)->cancel($row['id'], ExpenseStatus::Submitted, $actor, 'No', '2031-01-15 10:00:01.000'),
            ];
        });

        expect($changed)->toBe(['approved', 0, 0]);

        // A cancellation against a payment: the payment's flip to paid wins the row, and the cancellation's compare-and-set is 0.
        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static fn () => app(ExpenseRows::class)->byIdForUpdate($row['id']));

            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(ExpenseWriter::class)->cancel($row['id'], ExpenseStatus::Approved, $actor, 'No', '2031-01-15 10:00:02.000')));

            expect(expEngineAs($sessions['firstName'], static fn (): int => app(ExpenseWriter::class)->markPaid($row['id'], '2031-01-15 10:00:02.000')))->toBe(1);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        expect(expEngineAs($sessions['secondName'], static fn (): int => app(ExpenseWriter::class)->cancel($row['id'], ExpenseStatus::Approved, $actor, 'No', '2031-01-15 10:00:03.000')))->toBe(0);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-37: two payments of one expense under two payment ids: the second insert waits, and after the commit is refused by unique (expense_id), one payment row remains', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $expense = expEngineExpense($category['id']);
        $first->table('expenses')->insert($expense);
        $account = expEngineAccount();
        $first->table('financial_accounts')->insert($account);

        $write = static fn (string $session, array $row) => expEngineAs($session, static fn () => app(ExpensePaymentWriter::class)->insert($row));
        $one = expEnginePayment($expense['id'], $account['id']);
        $two = expEnginePayment($expense['id'], $account['id']);

        $first->beginTransaction();

        try {
            $write($sessions['firstName'], $one);

            expEngineExpectLockWait(static fn () => $write($sessions['secondName'], $two));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $caught = null;

        try {
            $write($sessions['secondName'], $two);
        } catch (UniqueConstraintViolationException $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(UniqueConstraintViolationException::class)
            ->and($caught->getBindings())->toBe([])
            ->and($second->table('expense_payments')->where('expense_id', $expense['id'])->count())->toBe(1);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-41 and the snapshot rule (plan Ruling 11 item 5): after the financial account\'s and the expense\'s locks, the payment look-up and the balance read see a payment and a posting that committed while the locks were awaited', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $expense = expEngineExpense($category['id'], ['amount' => '100.0000']);
        $first->table('expenses')->insert($expense);
        $ledger = expEngineId();
        $other = expEngineId();
        $account = expEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);
        expEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '100.0000');
        $payment = expEnginePayment($expense['id'], $account['id'], ['amount' => '100.0000']);

        // Session 1 begins and takes both locks: a locking read builds no read view. Session 2 then commits the whole-balance
        // payment (its row and its posting). Session 1's first plain reads, made now, build the view now and must see both:
        // the look-up finds the winner (so the loser answers it before judging the status or the balance) and the balance is
        // already spent.
        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static function () use ($account, $expense): void {
                app(FinancialAccountRows::class)->anyForUpdate($account['id']);
                app(ExpenseRows::class)->byIdForUpdate($expense['id']);
            });

            $second->table('expense_payments')->insert($payment);
            $second->table('expenses')->where('id', $expense['id'])->update(['status' => 'paid']);
            expEngineBalancedEntry($second, 'JE-900002', $other, $ledger, '100.0000');

            $found = expEngineAs($sessions['firstName'], static fn (): ?object => app(ExpensePaymentRows::class)->byIdUnlocked($payment['id']));
            $balance = expEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));

            Assert::assertNotNull($found, 'the look-up made after the locks must see the winner');
            expect($balance)->toBe('0.0000');

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-44: a payment takes the accounts shared, then the financial account, then the expense: a second payment waits at the financial account row and holds no expense lock', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $first->statement('set session innodb_lock_wait_timeout = 1');
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $expense = expEngineExpense($category['id']);
        $first->table('expenses')->insert($expense);
        $account = expEngineAccount();
        $first->table('financial_accounts')->insert($account);

        $first->beginTransaction();

        try {
            // Session 1 is mid-payment: it holds the financial account row.
            expEngineAs($sessions['firstName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

            // Session 2 waits at the financial account (its shared account locks, taken first, do not block).
            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id'])));

            // Session 2 has not reached the expense row: session 1 takes it at once, with no wait.
            expect(expEngineAs($sessions['firstName'], static fn (): ?object => app(ExpenseRows::class)->byIdForUpdate($expense['id'])))->not->toBeNull();

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-45: two payments, or a payment and a transfer out or a money-out bank transaction, from one account serialise on its row: the second waits at the financial account and then reads the first\'s posting in its balance', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $ledger = expEngineId();
        $other = expEngineId();
        $account = expEngineAccount(['account_id' => $ledger]);
        $first->table('financial_accounts')->insert($account);
        expEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '100.0000');

        // Every money-out writer of the account takes the same row first: the lock the second one waits at is this one.
        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id']));

            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(FinancialAccountRows::class)->anyForUpdate($account['id'])));

            // The first writer spends the whole balance and commits.
            expEngineBalancedEntry($first, 'JE-900002', $other, $ledger, '100.0000');

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // The second now holds the row; its balance, read after the lock, is already spent, so its overdraft rule refuses it.
        $balance = expEngineAs($sessions['secondName'], static function () use ($account, $ledger): string {
            app(FinancialAccountRows::class)->anyForUpdate($account['id']);

            return app(LedgerReads::class)->balanceUnlocked($ledger);
        });

        expect($balance)->toBe('0.0000');
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-53: a second reversal of one payment waits on the payment row the first holds, then finds it cancelled and its compare-and-set changes no row', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $expense = expEngineExpense($category['id'], ['status' => 'paid']);
        $first->table('expenses')->insert($expense);
        $account = expEngineAccount();
        $first->table('financial_accounts')->insert($account);
        $payment = expEnginePayment($expense['id'], $account['id']);
        $first->table('expense_payments')->insert($payment);
        $actor = expEngineId();
        $reversal = expEngineId();

        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static fn () => app(ExpensePaymentRows::class)->byIdForUpdate($payment['id']));

            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(ExpensePaymentRows::class)->byIdForUpdate($payment['id'])));

            expect(expEngineAs($sessions['firstName'], static fn (): int => app(ExpensePaymentWriter::class)->markReversed($payment['id'], $reversal, '2031-01-20', 'Paid twice', $actor, '2031-01-20 10:00:00.000')))->toBe(1);

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $second = expEngineAs($sessions['secondName'], static function () use ($payment, $reversal, $actor): array {
            $locked = app(ExpensePaymentRows::class)->byIdForUpdate($payment['id']);

            return [(string) $locked->status, app(ExpensePaymentWriter::class)->markReversed($payment['id'], $reversal, '2031-01-21', 'Again', $actor, '2031-01-21 10:00:00.000')];
        });

        expect($second)->toBe(['cancelled', 0]);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-67: the unique keys hold: a category code (with a soft-deleted holder), one payment per expense and one payment per movement', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $category = expEngineCategory(['code' => 'RENT', 'deleted_at' => now()]);
        $first->table('expense_categories')->insert($category);

        $duplicate = static function (callable $insert): bool {
            try {
                $insert();
            } catch (UniqueConstraintViolationException) {
                return true;
            }

            return false;
        };

        expect($duplicate(static fn () => $first->table('expense_categories')->insert(expEngineCategory(['code' => 'RENT']))))->toBeTrue();

        $expense = expEngineExpense($category['id']);
        $first->table('expenses')->insert($expense);
        $account = expEngineAccount();
        $first->table('financial_accounts')->insert($account);
        $movement = expEngineId();
        $first->table('expense_payments')->insert(expEnginePayment($expense['id'], $account['id'], ['bank_transaction_id' => $movement]));

        expect($duplicate(static fn () => $first->table('expense_payments')->insert(expEnginePayment($expense['id'], $account['id']))))->toBeTrue();

        $second = expEngineExpense($category['id']);
        $first->table('expenses')->insert($second);

        expect($duplicate(static fn () => $first->table('expense_payments')->insert(expEnginePayment($second['id'], $account['id'], ['bank_transaction_id' => $movement]))))->toBeTrue();

        // Two payments with no movement coexist: a null is not a duplicate.
        $third = expEngineExpense($category['id']);
        $fourth = expEngineExpense($category['id']);
        $first->table('expenses')->insert([$third, $fourth]);
        $first->table('expense_payments')->insert([expEnginePayment($third['id'], $account['id']), expEnginePayment($fourth['id'], $account['id'])]);

        expect($first->table('expense_payments')->whereNull('bank_transaction_id')->count())->toBe(2);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-55: the expense page reads through expense_date, and through (category_id, expense_date) under a category filter', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);

        $rows = [];

        for ($index = 0; $index < 60; $index++) {
            $rows[] = expEngineExpense($category['id'], ['expense_date' => '2031-01-'.str_pad((string) (($index % 28) + 1), 2, '0', STR_PAD_LEFT)]);
        }

        $first->table('expenses')->insert($rows);

        $keys = static function (string $sql) use ($first): string {
            $plan = $first->select('explain '.$sql);

            return strtolower(implode(',', array_map(static fn (object $row): string => (string) ($row->key ?? $row->Key ?? ''), $plan)));
        };

        expect($keys('select * from expenses order by expense_date desc, id desc limit 51'))->toContain('expense_date')
            ->and($keys("select * from expenses where category_id = '{$category['id']}' order by expense_date desc, id desc limit 51"))->toContain('category_id');
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] plan Ruling 5: a category update or delete waits on a recording that holds the category shared, and the count it makes after its lock sees the expense that recording committed', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $row = expEngineExpense($category['id'], ['status' => 'submitted']);

        // Session 1 is a recording: it holds the category shared, then inserts the expense. Session 2 is an update or a delete:
        // it asks for the category for update, and waits.
        $first->beginTransaction();

        try {
            expEngineAs($sessions['firstName'], static fn () => app(ExpenseCategoryRows::class)->byIdSharedLock($category['id']));

            expEngineExpectLockWait(static fn () => expEngineAs($sessions['secondName'], static fn () => app(ExpenseCategoryRows::class)->byIdForUpdate($category['id'])));

            expEngineAs($sessions['firstName'], static fn () => app(ExpenseWriter::class)->insert($row));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // After the recording committed, the update or delete holds the row, and its plain count (the first plain read, made
        // after the lock) sees the expense: the account may not change and the category may not be deleted.
        $count = expEngineAs($sessions['secondName'], static function () use ($category): int {
            app(ExpenseCategoryRows::class)->byIdForUpdate($category['id']);

            return app(ExpenseRows::class)->countOfCategoryUnlocked($category['id']);
        });

        expect($count)->toBe(1);
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-73 (wide number): 99999999999999.9999 plus 0.0001 is 100000000000000.0000 exactly, and an expense of that size is stored whole', function () {
    $db = EngineDatabase::engine();
    $tenantName = expEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = expEngineTwoSessions();
        ['first' => $first] = $sessions;
        $category = expEngineCategory();
        $first->table('expense_categories')->insert($category);
        $ledger = expEngineId();
        $other = expEngineId();

        expEngineBalancedEntry($first, 'JE-900001', $ledger, $other, '99999999999999.9999');
        expEngineBalancedEntry($first, 'JE-900002', $ledger, $other, '0.0001');

        $row = expEngineExpense($category['id'], ['amount' => '99999999999999.9999']);
        $first->table('expenses')->insert($row);

        $balance = expEngineAs($sessions['firstName'], static fn (): string => app(LedgerReads::class)->balanceUnlocked($ledger));
        $stored = expEngineAs($sessions['firstName'], static fn (): ?object => app(ExpenseRows::class)->byIdUnlocked($row['id']));

        Assert::assertNotNull($stored);
        expect($balance)->toBe('100000000000000.0000')
            ->and((string) $stored->amount)->toBe('99999999999999.9999');
    } finally {
        DB::purge('t046_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
