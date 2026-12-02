<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-042 step F1 - the cash and bank construction rules (AC-77, AC-78, AC-79
| static half, plan Rulings 9 and 13), written by dev
|--------------------------------------------------------------------------
|
| The same shape as QaJournalSourceRulesTest: its own helpers (prefix qaCash,
| nothing is called from another Qa file), code only through
| SourceRules::codeOnly, and a planted-file control for every rule, run over a
| real temporary directory so the scan itself is shown able to fail.
|
| Why these are source rules. The SQLite stand-in compiles `lockForUpdate` and
| `sharedLock` to nothing and enforces no CHECK, so no behavioural test can see
| a second writer of a table, a delete only an engine would refuse, or a lock
| taken in the wrong order. The register's guarantees are constructions, and this
| file reads the construction.
|
| It names the directories it scans: every `src` directory of every package and
| module, the host's `app` directory and the host's `database` directory. Never
| tests.
|
| Anti-vacuity: a scan that finds nothing proves nothing, so the write scan is
| shown to find each writer's own statements, and every list a rule walks is
| shown non-empty.
*/

/** The two tables, each written by exactly one class. */
const QA_CASH_ACCOUNTS_TABLE = 'financial_accounts';

const QA_CASH_MOVEMENTS_TABLE = 'bank_transactions';

const QA_CASH_ACCOUNTS_WRITER = 'packages/finance/src/Cash/FinancialAccountWriter.php';

const QA_CASH_MOVEMENTS_WRITER = 'packages/finance/src/Cash/BankTransactionWriter.php';

const QA_CASH_ACCOUNTS_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_17_004201_create_financial_accounts_table.php';

const QA_CASH_MOVEMENTS_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_17_004202_create_bank_transactions_table.php';

/** T-046: the payments migration's foreign keys name both tables; the one other file allowed to (D-38). */
const QA_CASH_EXPENSE_PAYMENTS_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_30_004603_create_expense_payments_table.php';

/** The eleven slices of this task. */
const QA_CASH_SLICES = [
    'CreateFinancialAccount', 'UpdateFinancialAccount', 'DeactivateFinancialAccount', 'ReactivateFinancialAccount', 'DeleteFinancialAccount',
    'GetFinancialAccount', 'ListFinancialAccounts', 'PostTransfer', 'ReverseTransfer', 'GetTransfer', 'ListTransfers',
    // T-043 (plan section 8 row 7): the bank transaction slices, each added by the step that creates it, so the float and
    // journal-name rules of the cash slices cover them too.
    'PostBankTransaction', 'ReverseBankTransaction', 'GetBankTransaction', 'ListBankTransactions',
];

/** The write verbs a query-builder chain can end in. */
const QA_CASH_BUILDER_WRITE = '/->\s*(insert|insertGetId|insertOrIgnore|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement)\s*\(/';

const QA_CASH_TERMINAL_READ = '/->\s*(?:first|get|exists|count|value|pluck|find|sole|max|min)\s*\(/';
const QA_CASH_LOCK_CALL = '/->\s*(?:lockForUpdate|sharedLock)\s*\(/';

function qaCashRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaCashRealPath(string $relative): string
{
    $real = realpath(qaCashRoot().'/'.$relative);

    if ($real === false) {
        throw new \RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not widen it.");
    }

    return $real;
}

function qaCashFreshDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_cash_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaCashDeleteDirectory(string $directory): void
{
    foreach ((new Finder)->files()->in($directory) as $file) {
        unlink($file->getRealPath());
    }

    foreach (array_reverse(iterator_to_array((new Finder)->directories()->in($directory), false)) as $nested) {
        rmdir($nested->getRealPath());
    }

    rmdir($directory);
}

/**
 * @return array<string, string> path under $prefix, forward slashes => code-only text
 */
function qaCashSourceFiles(string $directory, string $prefix = ''): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        $code = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
        // `$this->tenant->get()` is the connection accessor, not a terminal read.
        $files[$prefix.str_replace('\\', '/', $file->getRelativePathname())] = (string) preg_replace('/\btenant\s*->\s*get\s*\(\s*\)/', 'tenant', $code);
    }

    return $files;
}

/**
 * Every production file the rules name. Read once per process.
 *
 * @return array<string, string> repo-relative path => code-only text
 */
function qaCashScannedFiles(): array
{
    static $files = null;

    if ($files !== null) {
        return $files;
    }

    $root = qaCashRoot();
    $files = [];

    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaCashSourceFiles($directory, 'packages/'.basename(dirname($directory)).'/src/');
    }

    foreach (glob($root.'/modules/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaCashSourceFiles($directory, 'modules/'.basename(dirname($directory)).'/src/');
    }

    $files += qaCashSourceFiles(qaCashRealPath('modules/host/app'), 'modules/host/app/');
    $files += qaCashSourceFiles(qaCashRealPath('modules/host/database'), 'modules/host/database/');

    return $files;
}

/**
 * Finance's own files, keyed by path under `packages/finance/src`.
 *
 * @return array<string, string>
 */
function qaCashFinanceFiles(): array
{
    static $files = null;

    return $files ??= qaCashSourceFiles(qaCashRealPath('packages/finance/src'));
}

/**
 * The files this task's own code lives in: everything under Cash, the journal's balance reads, and the eleven slices.
 *
 * @return array<string, string>
 */
function qaCashOwnFiles(): array
{
    return array_filter(
        qaCashFinanceFiles(),
        static function (string $code, string $path): bool {
            if (str_starts_with($path, 'Cash/') || $path === 'Journal/LedgerReads.php') {
                return true;
            }

            foreach (QA_CASH_SLICES as $slice) {
                if (str_starts_with($path, 'Features/'.$slice.'/')) {
                    return true;
                }
            }

            return false;
        },
        ARRAY_FILTER_USE_BOTH,
    );
}

/**
 * Every write to a table that a file contains, as `path :: verb`: a builder chain on `table`, `from` or `into` naming it
 * and ending in a write verb, or a raw `insert into` / `update` / `delete from` / `truncate` / `replace into`. A file
 * that names the table in quotes and also calls a write verb on a variable is reported as `path :: split-chain`, so the
 * table cannot be parked in a variable to get past the statement scan.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaCashWrites(array $files, string $table): array
{
    $found = [];

    foreach ($files as $path => $code) {
        foreach (explode(';', $code) as $statement) {
            if (preg_match('/\b(?:table|from|into)\s*\(\s*[\'"]'.$table.'[\'"]/', $statement) === 1
                && preg_match_all(QA_CASH_BUILDER_WRITE, $statement, $verbs) > 0) {
                foreach ($verbs[1] as $verb) {
                    $found[] = $path.' :: '.$verb;
                }
            }

            if (preg_match('/\b(insert\s+(?:ignore\s+)?into|update|delete\s+from|truncate(?:\s+table)?|replace\s+into)\s+`?'.$table.'\b/i', $statement, $raw) === 1) {
                $found[] = $path.' :: raw '.strtolower((string) preg_replace('/\s+/', ' ', $raw[1]));
            }
        }

        if (preg_match('/\$\w+\s*=\s*[^;=]*?\b(?:table|from)\s*\(\s*[\'"]'.$table.'[\'"]/', $code) === 1
            && preg_match('/\$\w+\s*->\s*(?:insert|insertGetId|insertOrIgnore|update|upsert|delete|truncate|increment|decrement)\s*\(/', $code) === 1
            && ! preg_grep('/\A'.preg_quote($path, '/').' :: /', $found)) {
            $found[] = $path.' :: split-chain';
        }
    }

    return $found;
}

/**
 * The writes of a path other than the ones allowed to make them.
 *
 * @param  list<string>  $writes
 * @param  list<string>  $allowedPaths
 * @return list<string>
 */
function qaCashForeignWrites(array $writes, array $allowedPaths): array
{
    return array_values(array_filter($writes, static function (string $write) use ($allowedPaths): bool {
        foreach ($allowedPaths as $path) {
            if (str_starts_with($write, $path.' :: ')) {
                return false;
            }
        }

        return true;
    }));
}

/**
 * The column lists of every `->update([...])` in a file, one list per call.
 *
 * @return list<list<string>>
 */
function qaCashUpdateKeys(string $code): array
{
    preg_match_all('/->\s*update\s*\(\s*\[(.*?)\]\s*\)/s', $code, $calls);

    $lists = [];

    foreach ($calls[1] as $body) {
        preg_match_all('/[\'"](\w+)[\'"]\s*=>/', $body, $keys);
        $lists[] = $keys[1];
    }

    return $lists;
}

/**
 * Whether one method's update statement carries a guard: the guard must stand in that method's own body, before its
 * `->update(`, so the same text elsewhere in the file (another method, or after the update) does not count (S-4).
 *
 * @return list<string> `file::method` with the reason, empty when the guard is there
 */
function qaCashUpdateGuardOffenders(string $path, string $code, string $method, string $guard): array
{
    $body = qaCashMethods($code)[$method] ?? null;

    if ($body === null) {
        return [$path.'::'.$method.' (missing)'];
    }

    $update = strpos($body, '->update(');

    if ($update === false) {
        return [$path.'::'.$method.' (no update)'];
    }

    return str_contains(substr($body, 0, $update), $guard) ? [] : [$path.'::'.$method.' lacks '.$guard];
}

/**
 * The code of every method of a class, as `method => code`.
 *
 * @return array<string, string>
 */
function qaCashMethods(string $code): array
{
    preg_match_all('/function\s+(\w+)\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE);

    $methods = [];

    foreach ($matches[1] as $index => [$name, $offset]) {
        $end = $matches[0][$index + 1][1] ?? strlen($code);
        $methods[$name] = substr($code, $offset, $end - $offset);
    }

    return $methods;
}

/**
 * Terminal reads, in methods not named `*Unlocked`, whose statement chains neither `lockForUpdate()` nor `sharedLock()`.
 *
 * @param  array<string, string>  $files
 * @return list<string> `file::method`
 */
function qaCashUnlockedTerminalOffenders(array $files): array
{
    $found = [];

    foreach ($files as $path => $code) {
        foreach (qaCashMethods($code) as $method => $body) {
            if (str_ends_with($method, 'Unlocked')) {
                continue;
            }

            foreach (explode(';', $body) as $statement) {
                if (preg_match(QA_CASH_TERMINAL_READ, $statement) === 1 && preg_match(QA_CASH_LOCK_CALL, $statement) !== 1) {
                    $found[] = $path.'::'.$method;

                    break;
                }
            }
        }
    }

    return $found;
}

/**
 * Files that name a table in code, by a word match.
 *
 * @param  array<string, string>  $files
 * @param  list<string>  $tables
 * @return list<string>
 */
function qaCashTableNamers(array $files, array $tables): array
{
    $pattern = '/\b(?:'.implode('|', array_map(preg_quote(...), $tables)).')\b/';

    return array_keys(array_filter($files, static fn (string $code): bool => preg_match($pattern, $code) === 1));
}

/**
 * Float arithmetic or a float type in a file, scoped to the tokens the plan lists: a float declaration or cast, a
 * conversion call, a rounding call, `number_format`. String literals are blanked first, so a message may say "float".
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaCashFloatTokenOffenders(array $files): array
{
    $found = [];

    foreach ($files as $path => $code) {
        $code = (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', "''", $code);

        if (preg_match('/\b(?:float|double)\b|\b(?:floatval|doubleval)\s*\(|\b(?:round|floor|ceil|fdiv|number_format)\s*\(|\(\s*(?:float|double|real)\s*\)/', $code) === 1) {
            $found[] = $path;
        }
    }

    return $found;
}

/**
 * The position of a needle in a code string, or null.
 */
function qaCashPosition(string $code, string $needle): ?int
{
    $at = strpos($code, $needle);

    return $at === false ? null : $at;
}

/**
 * The ways a handler can take its locks out of order, as strings; empty when it is in order. A handler lists the
 * pre-transaction peeks it must make (`peeks`), and the rule is that each is called before `->transaction(` in source
 * order and that, inside the file, a shared lock on an account is taken before the financial account is locked for update.
 *
 * @param  list<string>  $peeks
 * @return list<string>
 */
function qaCashLockOrderOffenders(string $path, string $code, array $peeks): array
{
    $offenders = [];
    $transaction = qaCashPosition($code, '->transaction(');

    if ($transaction === null) {
        return [$path.' :: no ->transaction( call'];
    }

    foreach ($peeks as $peek) {
        $at = qaCashPosition($code, '->'.$peek.'(');

        if ($at === null) {
            $offenders[] = $path.' :: never calls '.$peek;
        } elseif ($at > $transaction) {
            $offenders[] = $path.' :: '.$peek.' after ->transaction(';
        }
    }

    $shared = qaCashPosition($code, '->anySharedLock(');
    $forUpdate = qaCashPosition($code, '->anyForUpdate(');

    if ($shared === null || $forUpdate === null) {
        $offenders[] = $path.' :: lacks anySharedLock or anyForUpdate';
    } elseif ($shared > $forUpdate) {
        $offenders[] = $path.' :: anyForUpdate before anySharedLock';
    }

    return $offenders;
}

/**
 * Methods that run inside a transaction and make a plain `*Unlocked` read before the balance: the snapshot rule of plan
 * Ruling 9 item 4 (under repeatable read a snapshot starts at the first plain read, so a plain read before the balance
 * silently reopens AC-57). In each named method the first `*Unlocked` call must be `balanceUnlocked`.
 *
 * @param  list<string>  $methodNames
 * @return list<string> `file::method`
 */
function qaCashSnapshotOffenders(string $path, string $code, array $methodNames): array
{
    $found = [];
    $methods = qaCashMethods($code);

    foreach ($methodNames as $name) {
        if (! isset($methods[$name])) {
            $found[] = $path.'::'.$name.' (missing)';

            continue;
        }

        preg_match_all('/->\s*(\w+Unlocked)\s*\(/', $methods[$name], $calls);

        if (($calls[1][0] ?? 'balanceUnlocked') !== 'balanceUnlocked') {
            $found[] = $path.'::'.$name;
        }
    }

    return $found;
}

// ------------------------------------------------------------------ scope

it('every scanned directory exists and holds the files the rules name', function () {
    $paths = array_keys(qaCashScannedFiles());
    $finance = array_keys(qaCashFinanceFiles());
    $own = array_keys(qaCashOwnFiles());

    expect(count($paths))->toBeGreaterThan(500)
        ->and($paths)->toContain(QA_CASH_ACCOUNTS_WRITER)
        ->and($paths)->toContain(QA_CASH_MOVEMENTS_WRITER)
        ->and($paths)->toContain(QA_CASH_ACCOUNTS_MIGRATION)
        ->and($paths)->toContain(QA_CASH_MOVEMENTS_MIGRATION)
        ->and($finance)->toContain('Cash/FinancialAccountRows.php')
        ->and($finance)->toContain('Cash/BankTransactionRows.php')
        ->and($finance)->toContain('Journal/LedgerReads.php')
        ->and(count($own))->toBeGreaterThan(40);

    foreach (QA_CASH_SLICES as $slice) {
        expect($finance)->toContain('Features/'.$slice.'/'.$slice.'Handler.php');
    }
});

// ------------------------------------------------------------------ AC-78 a: one writer of each table

it('AC-78 a anti-vacuity: the write scan finds each writer\'s own statements', function () {
    $files = qaCashScannedFiles();

    expect(qaCashWrites([QA_CASH_ACCOUNTS_WRITER => $files[QA_CASH_ACCOUNTS_WRITER]], QA_CASH_ACCOUNTS_TABLE))->toBe([
        QA_CASH_ACCOUNTS_WRITER.' :: insert',
        QA_CASH_ACCOUNTS_WRITER.' :: update',
        QA_CASH_ACCOUNTS_WRITER.' :: update',
    ])->and(qaCashWrites([QA_CASH_MOVEMENTS_WRITER => $files[QA_CASH_MOVEMENTS_WRITER]], QA_CASH_MOVEMENTS_TABLE))->toBe([
        // The two transfer statements (insertLegs, markTransferReversed), then T-043's two (insertTransaction,
        // markTransactionReversed), in the writer's method order.
        QA_CASH_MOVEMENTS_WRITER.' :: insert',
        QA_CASH_MOVEMENTS_WRITER.' :: update',
        QA_CASH_MOVEMENTS_WRITER.' :: insert',
        QA_CASH_MOVEMENTS_WRITER.' :: update',
    ]);
});

it('AC-78 a, AC-77: only FinancialAccountWriter writes financial_accounts, and only BankTransactionWriter writes bank_transactions', function () {
    $files = qaCashScannedFiles();

    expect(qaCashForeignWrites(qaCashWrites($files, QA_CASH_ACCOUNTS_TABLE), [QA_CASH_ACCOUNTS_WRITER, QA_CASH_ACCOUNTS_MIGRATION]))->toBe([])
        ->and(qaCashForeignWrites(qaCashWrites($files, QA_CASH_MOVEMENTS_TABLE), [QA_CASH_MOVEMENTS_WRITER, QA_CASH_MOVEMENTS_MIGRATION]))->toBe([]);
});

it('AC-78 a control: a planted write on each verb, raw statement and split chain is reported; a read, a prose mention and another table are not', function (string $table) {
    $directory = qaCashFreshDirectory();

    try {
        $planted = [
            "\$c->table('{$table}')->update(['x' => 1]);",
            "\$c->table(\"{$table}\")->where('id', 1)->increment('amount');",
            "\$c->table('{$table}')->upsert([], ['id']);",
            "\$c->statement('insert into {$table} (id) values (1)');",
            "\$c->statement('UPDATE `{$table}` set status = 1');",
            "\$q = \$c->table('{$table}');\n\$q->delete();",
        ];

        foreach ($planted as $index => $statement) {
            file_put_contents($directory.'/P'.$index.'.php', "<?php\n".$statement."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n/** table('{$table}')->update([]) is the writer's */\n\$c->table('{$table}')->sharedLock()->exists();\n\$c->table('products')->update([]);\n\$c->statement('select * from {$table}');\n");

        $offenders = qaCashForeignWrites(qaCashWrites(qaCashSourceFiles($directory), $table), ['none']);

        expect($offenders)->toHaveCount(count($planted));

        foreach (array_keys($planted) as $index) {
            expect(implode("\n", $offenders))->toContain('P'.$index.'.php');
        }

        expect(implode("\n", $offenders))->not->toContain('Clean.php');
    } finally {
        qaCashDeleteDirectory($directory);
    }
})->with([QA_CASH_ACCOUNTS_TABLE, QA_CASH_MOVEMENTS_TABLE]);

it('AC-78 a control: a scratch write to bank_transactions under another package is reported by path', function () {
    $directory = qaCashFreshDirectory();

    try {
        mkdir($directory.'/organization/src', 0777, true);
        file_put_contents($directory.'/organization/src/Scratch.php', "<?php\n\$c->table('bank_transactions')->update(['status' => 'cancelled']);\n");

        $writes = qaCashWrites(qaCashSourceFiles($directory.'/organization/src', 'packages/organization/src/'), QA_CASH_MOVEMENTS_TABLE);

        expect(qaCashForeignWrites($writes, [QA_CASH_MOVEMENTS_WRITER, QA_CASH_MOVEMENTS_MIGRATION]))->toBe(['packages/organization/src/Scratch.php :: update']);
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ AC-77: the one update, no delete

it('AC-77: the two updates in BankTransactionWriter each set exactly the reversal record and are guarded on the status', function () {
    $code = qaCashScannedFiles()[QA_CASH_MOVEMENTS_WRITER];
    $lists = qaCashUpdateKeys($code);

    // T-043 adds a second update of the same shape, keyed on one movement's id and guarded against a transfer leg.
    expect($lists)->toHaveCount(2);

    foreach ($lists as $keys) {
        sort($keys);

        expect($keys)->toBe(['reversal_date', 'reversal_entry_id', 'reversal_reason', 'reversed_at', 'reversed_by', 'status', 'updated_at']);
    }

    expect(preg_match_all('/->\s*update\s*\(/', $code))->toBe(2)
        ->and(substr_count($code, "->where('status', '<>', BankTransactionStatus::Cancelled->value)"))->toBe(2)
        ->and(substr_count($code, "->where('status', '<>', BankTransactionStatus::Reconciled->value)"))->toBe(2)
        // The non-transfer guard is in the body of the movement flip itself, before its update (S-4), not anywhere in the writer.
        ->and(qaCashUpdateGuardOffenders(QA_CASH_MOVEMENTS_WRITER, $code, 'markTransactionReversed', "->whereNull('transfer_id')"))->toBe([]);
});

it('AC-77 control: a transfer guard present only in another method, or only after the update, is reported; one before the update is not', function () {
    $guard = "->whereNull('transfer_id')";
    $good = "<?php\nclass W {\npublic function markTransferReversed() { return \$c->where('transfer_id', \$t)->update([]); }\n"
        ."public function markTransactionReversed() { return \$c->where('id', \$i)->whereNull('transfer_id')->update([]); }\n}\n";
    $elsewhere = str_replace("->where('id', \$i)->whereNull('transfer_id')->update([])", "->where('id', \$i)->update([])", $good)
        ."class V {\npublic function insertTransaction() { \$c->whereNull('transfer_id')->count(); }\n}\n";
    $inAnotherMethodOnly = str_replace(
        ["->where('transfer_id', \$t)->update([])", "->where('id', \$i)->whereNull('transfer_id')->update([])"],
        ["->where('transfer_id', \$t)->whereNull('transfer_id')->update([])", "->where('id', \$i)->update([])"],
        $good,
    );
    $afterUpdate = str_replace("->where('id', \$i)->whereNull('transfer_id')->update([])", "->where('id', \$i)->update([]) && \$c->whereNull('transfer_id')", $good);
    $noUpdate = str_replace("->update([]); }\n}\n", "->first(); }\n}\n", $good);

    expect($elsewhere)->toContain($guard)
        ->and($inAnotherMethodOnly)->toContain($guard)
        ->and(qaCashUpdateGuardOffenders('G.php', $good, 'markTransactionReversed', $guard))->toBe([])
        ->and(qaCashUpdateGuardOffenders('E.php', $elsewhere, 'markTransactionReversed', $guard))->toBe(['E.php::markTransactionReversed lacks '.$guard])
        ->and(qaCashUpdateGuardOffenders('A.php', $inAnotherMethodOnly, 'markTransactionReversed', $guard))->toBe(['A.php::markTransactionReversed lacks '.$guard])
        ->and(qaCashUpdateGuardOffenders('U.php', $afterUpdate, 'markTransactionReversed', $guard))->toBe(['U.php::markTransactionReversed lacks '.$guard])
        ->and(qaCashUpdateGuardOffenders('N.php', $noUpdate, 'markTransactionReversed', $guard))->toBe(['N.php::markTransactionReversed (no update)'])
        ->and(qaCashUpdateGuardOffenders('M.php', $good, 'markTransactionGone', $guard))->toBe(['M.php::markTransactionGone (missing)']);
});

it('AC-77 control: a planted extra update key, a second update and a missing key are each reported', function () {
    $keys = "'status' => 'cancelled', 'reversal_entry_id' => \$e, 'reversal_date' => \$d, 'reversal_reason' => \$r, 'reversed_at' => \$n, 'reversed_by' => \$a, 'updated_at' => \$n";
    $expected = [1, ['reversal_date', 'reversal_entry_id', 'reversal_reason', 'reversed_at', 'reversed_by', 'status', 'updated_at']];
    $good = "<?php\n\$c->table('bank_transactions')->update([{$keys}]);\n";

    $sorted = static function (string $code): array {
        $lists = qaCashUpdateKeys($code);
        $found = $lists[0] ?? [];
        sort($found);

        return [count($lists), $found];
    };

    expect($sorted($good))->toBe($expected)
        ->and($sorted(str_replace("'updated_at'", "'amount' => 0, 'updated_at'", $good)))->not->toBe($expected)
        ->and($sorted($good."\$c->table('bank_transactions')->update(['memo' => 'x']);\n")[0])->toBe(2)
        ->and($sorted(str_replace("'reversed_by' => \$a, ", '', $good)))->not->toBe($expected);
});

it('AC-77: no code deletes or truncates a bank_transactions row, and nothing in Finance names both bank_transactions and deleted_at', function () {
    $files = qaCashScannedFiles();
    $deletes = array_values(array_filter(
        qaCashWrites($files, QA_CASH_MOVEMENTS_TABLE),
        static fn (string $write): bool => preg_match('/ :: (?:raw )?(?:delete|truncate|replace)/', $write) === 1,
    ));
    $softDeleters = array_keys(array_filter(
        $files,
        static fn (string $code): bool => preg_match('/\b'.QA_CASH_MOVEMENTS_TABLE.'\b/', $code) === 1 && preg_match('/\bdeleted_at\b|\bSoftDeletes\b|->\s*softDelete\s*\(/', $code) === 1,
    ));

    expect($deletes)->toBe([])->and($softDeleters)->toBe([]);
});

it('AC-77 control: a planted delete, truncate, raw delete and soft delete of a movement are each reported', function () {
    $directory = qaCashFreshDirectory();

    try {
        file_put_contents($directory.'/A.php', "<?php\n\$c->table('bank_transactions')->where('id', 1)->delete();\n");
        file_put_contents($directory.'/B.php', "<?php\n\$c->table('bank_transactions')->truncate();\n");
        file_put_contents($directory.'/C.php', "<?php\n\$c->statement('delete from bank_transactions where 1');\n");
        file_put_contents($directory.'/D.php', "<?php\n\$c->table('bank_transactions')->insert([]);\n");
        file_put_contents($directory.'/E.php', "<?php\n\$c->table('bank_transactions')->where('id', 1)->whereNull('deleted_at')->count();\n");

        $files = qaCashSourceFiles($directory);
        $deletes = array_values(array_filter(qaCashWrites($files, QA_CASH_MOVEMENTS_TABLE), static fn (string $write): bool => preg_match('/ :: (?:raw )?(?:delete|truncate|replace)/', $write) === 1));
        $softDeleters = array_keys(array_filter($files, static fn (string $code): bool => preg_match('/\bbank_transactions\b/', $code) === 1 && preg_match('/\bdeleted_at\b/', $code) === 1));

        expect($deletes)->toHaveCount(3)->and(implode("\n", $deletes))->not->toContain('D.php')
            ->and($softDeleters)->toBe(['E.php']);
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

it('AC-77: FinancialAccountWriter\'s update allow-list names none of code, type, account_id, branch_id or live_account_key', function () {
    $code = qaCashScannedFiles()[QA_CASH_ACCOUNTS_WRITER];

    preg_match('/const\s+UPDATABLE\s*=\s*\[(.*?)\]\s*;/s', $code, $list);
    preg_match_all('/[\'"](\w+)[\'"]/', $list[1] ?? '', $names);

    expect($names[1])->not->toBe([])
        ->and(array_intersect($names[1], ['code', 'type', 'account_id', 'branch_id', 'live_account_key', 'id', 'created_at', 'created_by', 'deleted_at']))->toBe([]);
});

it('AC-77 control: a planted allow-list that names an immutable column is reported', function () {
    $offending = static function (string $code): array {
        preg_match('/const\s+UPDATABLE\s*=\s*\[(.*?)\]\s*;/s', $code, $list);
        preg_match_all('/[\'"](\w+)[\'"]/', $list[1] ?? '', $names);

        return array_values(array_intersect($names[1], ['code', 'type', 'account_id', 'branch_id', 'live_account_key']));
    };

    expect($offending("<?php\nconst UPDATABLE = ['name', 'notes'];"))->toBe([])
        ->and($offending("<?php\nconst UPDATABLE = ['name', 'account_id', 'type'];"))->toBe(['account_id', 'type']);
});

// ------------------------------------------------------------------ AC-78 b: no journal write, no number

it('AC-78 b: nothing under Cash, LedgerReads or the eleven slices names journal_entries, journal_lines or number_sequences, except LedgerReads\' own reads', function () {
    $own = qaCashOwnFiles();
    $namers = qaCashTableNamers($own, ['journal_entries', 'journal_lines', 'number_sequences']);

    // LedgerReads is the one class here that reads the journal's tables (T-033 AC-63 puts every journal read in Journal/);
    // it never writes them.
    expect(array_diff($namers, ['Journal/LedgerReads.php']))->toBe([])
        ->and($namers)->toContain('Journal/LedgerReads.php')
        ->and(qaCashWrites($own, 'journal_entries'))->toBe([])
        ->and(qaCashWrites($own, 'journal_lines'))->toBe([])
        ->and(qaCashWrites($own, 'number_sequences'))->toBe([]);
});

it('AC-78 b control: a planted journal table or sequence name is reported, a column name that contains one is not', function () {
    $directory = qaCashFreshDirectory();

    try {
        file_put_contents($directory.'/A.php', "<?php\n\$c->table('journal_lines')->count();\n");
        file_put_contents($directory.'/B.php', "<?php\n\$c->table('number_sequences')->increment('next_number');\n");
        file_put_contents($directory.'/C.php', "<?php\n\$leg['journal_entry_id'] = \$id;\n");

        expect(qaCashTableNamers(qaCashSourceFiles($directory), ['journal_entries', 'journal_lines', 'number_sequences']))->toBe(['A.php', 'B.php']);
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ AC-78 c: no float

it('AC-78 c: no float, floatval, round, floor, ceil, number_format or float cast in Cash, LedgerReads or the eleven slices (scoped to these tokens)', function () {
    $own = qaCashOwnFiles();

    expect(count($own))->toBeGreaterThan(40)->and(qaCashFloatTokenOffenders($own))->toBe([]);
});

it('AC-78 c control: each planted token is reported, a message that says float and an is_float guard are not', function () {
    $directory = qaCashFreshDirectory();

    try {
        $planted = [
            '$a = (float) $x;', '$a = floatval($x);', '$a = round($x, 2);', '$a = floor($x);', '$a = ceil($x);',
            '$a = number_format($x, 4);', 'function f(float $x): float { return $x; }', '$a = (double) $x;',
        ];

        foreach ($planted as $index => $statement) {
            file_put_contents($directory.'/P'.$index.'.php', "<?php\n".$statement."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\nthrow new E('a float is never accepted');\n\$ok = is_float(\$x);\n// round(\$x)\n");

        $offenders = qaCashFloatTokenOffenders(qaCashSourceFiles($directory));

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Clean.php');
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ AC-78 d: no other package names the tables

it('AC-78 d: outside packages/finance/src, the two T-042 migrations and the T-046 payments migration, no production file names financial_accounts or bank_transactions', function () {
    $outside = array_filter(
        qaCashScannedFiles(),
        static fn (string $code, string $path): bool => ! str_starts_with($path, 'packages/finance/src/')
            && $path !== QA_CASH_ACCOUNTS_MIGRATION
            && $path !== QA_CASH_MOVEMENTS_MIGRATION
            && $path !== QA_CASH_EXPENSE_PAYMENTS_MIGRATION,
        ARRAY_FILTER_USE_BOTH,
    );

    // Anti-vacuity: the same scan finds the namers inside the allowed area.
    $inside = qaCashTableNamers(array_diff_key(qaCashScannedFiles(), $outside), [QA_CASH_ACCOUNTS_TABLE, QA_CASH_MOVEMENTS_TABLE]);

    expect(count($outside))->toBeGreaterThan(400)
        ->and($inside)->toContain(QA_CASH_ACCOUNTS_MIGRATION)
        ->and($inside)->toContain(QA_CASH_EXPENSE_PAYMENTS_MIGRATION)
        ->and($inside)->toContain(QA_CASH_ACCOUNTS_WRITER)
        ->and(qaCashTableNamers($outside, [QA_CASH_ACCOUNTS_TABLE, QA_CASH_MOVEMENTS_TABLE]))->toBe([]);
});

it('AC-78 d control: a planted table name in another package is reported, a prose mention is not', function () {
    $directory = qaCashFreshDirectory();

    try {
        file_put_contents($directory.'/Planted.php', "<?php\n\$c->table('financial_accounts')->count();\n");
        file_put_contents($directory.'/Prose.php', "<?php\n/** financial_accounts is Finance's */\n\$c->table('accounts')->count();\n");

        expect(qaCashTableNamers(qaCashSourceFiles($directory), [QA_CASH_ACCOUNTS_TABLE, QA_CASH_MOVEMENTS_TABLE]))->toBe(['Planted.php']);
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ Ruling 13: locks

it('Ruling 13: every terminal read in FinancialAccountRows and BankTransactionRows outside a method named *Unlocked chains a lock', function () {
    $files = qaCashFinanceFiles();
    $rows = [
        'Cash/FinancialAccountRows.php' => $files['Cash/FinancialAccountRows.php'],
        'Cash/BankTransactionRows.php' => $files['Cash/BankTransactionRows.php'],
    ];

    expect(qaCashUnlockedTerminalOffenders($rows))->toBe([]);

    // Anti-vacuity: the locking methods really contain terminal reads that carry a lock.
    foreach ($rows as $code) {
        expect(preg_match(QA_CASH_LOCK_CALL, $code))->toBe(1);
    }
});

it('Ruling 13 control: a planted unlocked terminal read is reported by method, a locked one and an *Unlocked one are not', function () {
    $directory = qaCashFreshDirectory();

    try {
        file_put_contents($directory.'/Rows.php', <<<'PHP'
<?php
class Rows {
    public function forUpdate($id) { return $this->q()->where('id', $id)->lockForUpdate()->first(); }
    public function plain($id) { return $this->q()->where('id', $id)->first(); }
    public function byIdUnlocked($id) { return $this->q()->where('id', $id)->first(); }
    public function counted($id) { return $this->q()->where('id', $id)->count(); }
}
PHP);

        expect(qaCashUnlockedTerminalOffenders(qaCashSourceFiles($directory)))->toBe(['Rows.php::plain', 'Rows.php::counted']);
    } finally {
        qaCashDeleteDirectory($directory);
    }
});

it('Ruling 9: the transfer handlers and ReactivateFinancialAccount look up and peek before the transaction, and lock the ledger accounts before the financial accounts', function () {
    $files = qaCashFinanceFiles();

    $expected = [
        'Features/PostTransfer/PostTransferHandler.php' => ['legsOfTransferUnlocked', 'ledgerAccountsUnlocked'],
        'Features/ReverseTransfer/ReverseTransferHandler.php' => ['legsOfTransferUnlocked', 'ledgerAccountsUnlocked'],
        'Features/ReactivateFinancialAccount/ReactivateFinancialAccountHandler.php' => ['ledgerAccountsUnlocked'],
        // T-043 (plan section 8 row 8): the look-up and the ledger peek before the transaction; the ledger accounts, then the account.
        'Features/PostBankTransaction/PostBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked'],
        'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked', 'entryByIdUnlocked'],
    ];

    foreach ($expected as $path => $peeks) {
        expect(qaCashLockOrderOffenders($path, $files[$path], $peeks))->toBe([], $path);
    }
});

it('Ruling 9 control: a planted peek after the transaction, a shared lock after the update lock and a missing peek are each reported', function () {
    $good = "<?php\n\$a = \$this->rows->legsOfTransferUnlocked(\$id);\n\$b = \$this->rows->ledgerAccountsUnlocked([\$id]);\n\$this->tenant->get()->transaction(function () {\n\$this->l->anySharedLock(\$x);\n\$this->r->anyForUpdate(\$y);\n});\n";

    $late = "<?php\n\$this->tenant->get()->transaction(function () {\n\$c = \$this->rows->ledgerAccountsUnlocked([\$id]);\n\$this->l->anySharedLock(\$x);\n\$this->r->anyForUpdate(\$y);\n});\n";
    $reordered = "<?php\n\$a = \$this->rows->ledgerAccountsUnlocked(\$id);\n\$this->tenant->get()->transaction(function () {\n\$this->r->anyForUpdate(\$y);\n\$this->l->anySharedLock(\$x);\n});\n";
    $missing = "<?php\n\$this->tenant->get()->transaction(function () {\n\$this->l->anySharedLock(\$x);\n\$this->r->anyForUpdate(\$y);\n});\n";

    expect(qaCashLockOrderOffenders('G.php', $good, ['legsOfTransferUnlocked', 'ledgerAccountsUnlocked']))->toBe([])
        ->and(qaCashLockOrderOffenders('L.php', $late, ['ledgerAccountsUnlocked']))->toBe(['L.php :: ledgerAccountsUnlocked after ->transaction('])
        ->and(qaCashLockOrderOffenders('R.php', $reordered, ['ledgerAccountsUnlocked']))->toBe(['R.php :: anyForUpdate before anySharedLock'])
        ->and(qaCashLockOrderOffenders('M.php', $missing, ['legsOfTransferUnlocked']))->toBe(['M.php :: never calls legsOfTransferUnlocked']);
});

it('Ruling 9 item 4: in the two methods that run inside a transfer transaction, the first plain read is the balance', function () {
    $files = qaCashFinanceFiles();

    expect(qaCashSnapshotOffenders('Features/PostTransfer/PostTransferHandler.php', $files['Features/PostTransfer/PostTransferHandler.php'], ['post']))->toBe([])
        ->and(qaCashSnapshotOffenders('Features/ReverseTransfer/ReverseTransferHandler.php', $files['Features/ReverseTransfer/ReverseTransferHandler.php'], ['reverse']))->toBe([])
        // T-043 (plan section 8 row 9): the bank transaction reversal's first plain read is the balance too. The post's rule is
        // QaBankTransactionSourceRulesTest (d): its first plain read is the second look at the movement, not the balance.
        ->and(qaCashSnapshotOffenders('Features/ReverseBankTransaction/ReverseBankTransactionHandler.php', $files['Features/ReverseBankTransaction/ReverseBankTransactionHandler.php'], ['reverse']))->toBe([]);

    // Anti-vacuity: the methods really make the balance read.
    expect($files['Features/PostTransfer/PostTransferHandler.php'])->toContain('->balanceUnlocked(')
        ->and($files['Features/ReverseTransfer/ReverseTransferHandler.php'])->toContain('->balanceUnlocked(')
        ->and($files['Features/ReverseBankTransaction/ReverseBankTransactionHandler.php'])->toContain('->balanceUnlocked(');
});

it('Ruling 9 item 4 control: a plain read planted before the balance is reported, one after it is not', function () {
    $before = "<?php\nclass H {\npublic function post() {\n\$x = \$this->legs->legsOfTransferUnlocked(\$id);\n\$b = \$this->ledger->balanceUnlocked(\$a);\n}\n}\n";
    $after = "<?php\nclass H {\npublic function post() {\n\$b = \$this->ledger->balanceUnlocked(\$a);\n\$n = \$this->ledger->numbersUnlocked([\$e]);\n}\n}\n";

    expect(qaCashSnapshotOffenders('B.php', $before, ['post']))->toBe(['B.php::post'])
        ->and(qaCashSnapshotOffenders('A.php', $after, ['post']))->toBe([])
        ->and(qaCashSnapshotOffenders('M.php', $after, ['reverse']))->toBe(['M.php::reverse (missing)']);
});

// ------------------------------------------------------------------ AC-79: the database is the boundary

it('AC-79: no Finance query names a database, a schema or a tenant', function () {
    $offenders = [];

    foreach (qaCashFinanceFiles() as $path => $code) {
        if (preg_match('/\bDB\s*::\s*connection\s*\(|\binformation_schema\b|\bschema\s*\(\s*[\'"]|\btable\s*\(\s*[\'"]\w+\.\w+[\'"]|\btenant_id\b|\bTenancy\s*::|\bsetDefaultConnection\s*\(/', $code) === 1) {
            $offenders[] = $path;
        }
    }

    expect(count(qaCashFinanceFiles()))->toBeGreaterThan(100)->and($offenders)->toBe([]);
});

it('AC-79 control: each planted way of naming a database or a tenant is reported', function () {
    $directory = qaCashFreshDirectory();

    try {
        $planted = [
            "\$c = DB::connection('flexipos_tenant');",
            "\$c->table('other_db.financial_accounts')->count();",
            "\$c->statement('select * from information_schema.tables');",
            "\$c->table('x')->where('tenant_id', 1)->count();",
            'Tenancy::enter($t);',
        ];

        foreach ($planted as $index => $statement) {
            file_put_contents($directory.'/P'.$index.'.php', "<?php\n".$statement."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n\$c = \$this->tenant->get();\n\$c->table('financial_accounts')->count();\n");

        $offenders = [];

        foreach (qaCashSourceFiles($directory) as $path => $code) {
            if (preg_match('/\bDB\s*::\s*connection\s*\(|\binformation_schema\b|\bschema\s*\(\s*[\'"]|\btable\s*\(\s*[\'"]\w+\.\w+[\'"]|\btenant_id\b|\bTenancy\s*::|\bsetDefaultConnection\s*\(/', $code) === 1) {
                $offenders[] = $path;
            }
        }

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Clean.php');
    } finally {
        qaCashDeleteDirectory($directory);
    }
});
