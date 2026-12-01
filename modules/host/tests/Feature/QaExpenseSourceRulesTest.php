<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-046 step J1 - the expense construction rules (AC-64 to AC-66, AC-74, plan
| Ruling 11 construction), written by dev
|--------------------------------------------------------------------------
|
| The shape of QaBankTransactionSourceRulesTest: its own helpers (prefix qaExp,
| nothing is called from another Qa file), code only through
| SourceRules::codeOnly, and a planted-file control for every rule, run over a
| real temporary directory so the scan itself is shown able to fail.
|
| Why these are source rules. The SQLite stand-in compiles `lockForUpdate` and
| `sharedLock` to nothing, so no behavioural test can see a plain read made
| before the expense's lock, a lock taken in the wrong order, or a peek made
| after the transaction opened. A construction test shows the order the
| statements were issued in; this file reads the order they are written in and
| stops a later edit from reopening what the construction tests prove.
|
| **It names what it scans.** Rules (a), (b), (d), (e), (g), (i), (j) and (k)
| read `packages/finance/src/Expenses` and the fifteen slice directories under
| `packages/finance/src/Features/` and nothing else; rule (h) reads the seven
| handlers it names; rules (c) and (g) read the `src` directory of every package
| and module, `modules/host/app` and `modules/host/database`. Never tests.
|
| Anti-vacuity: every list a rule walks is shown to hold the files it is meant
| to hold, so a renamed or moved file fails loudly instead of leaving a rule
| reading nothing.
*/

/** The three tenant tables this task writes, each through its one writer. */
const QA_EXP_TABLES = ['expense_categories', 'expenses', 'expense_payments'];

/** The three migrations that create them, by exact name; the only files outside Finance that may name them. */
const QA_EXP_MIGRATIONS = [
    'modules/host/database/migrations-tenant/2026_11_30_004601_create_expense_categories_table.php',
    'modules/host/database/migrations-tenant/2026_11_30_004602_create_expenses_table.php',
    'modules/host/database/migrations-tenant/2026_11_30_004603_create_expense_payments_table.php',
];

/** The fifteen slice directories under `packages/finance/src/Features/`. */
const QA_EXP_SLICES = [
    'CreateExpenseCategory', 'UpdateExpenseCategory', 'DeactivateExpenseCategory', 'ReactivateExpenseCategory', 'DeleteExpenseCategory',
    'RecordExpense', 'ApproveExpense', 'RejectExpense', 'CancelExpense', 'PayExpense', 'ReverseExpensePayment',
    'GetExpenseCategory', 'ListExpenseCategories', 'GetExpense', 'ListExpenses',
];

/** The one writer of each table, by path under `packages/finance/src`, and its public operations in the order they are written. */
const QA_EXP_WRITERS = [
    'expense_categories' => ['Expenses/ExpenseCategoryWriter.php', ['insert', 'update', 'setActive', 'softDelete']],
    'expenses' => ['Expenses/ExpenseWriter.php', ['insert', 'approve', 'reject', 'cancel', 'markPaid', 'markReversed']],
    'expense_payments' => ['Expenses/ExpensePaymentWriter.php', ['insert', 'markReversed']],
];

/** The three rows classes: each owns the reads of its table. */
const QA_EXP_ROWS = ['Expenses/ExpenseCategoryRows.php', 'Expenses/ExpenseRows.php', 'Expenses/ExpensePaymentRows.php'];

/** The pattern of AC-65: a database, a schema or a tenant named in a query. */
const QA_EXP_DATABASE_PATTERN = '/\bDB\s*::\s*connection\s*\(|\binformation_schema\b|\bschema\s*\(\s*[\'"]|\btable\s*\(\s*[\'"]\w+\.\w+[\'"]|\btenant_id\b|\bTenancy\s*::|\bsetDefaultConnection\s*\(/';

/** A write verb on a builder. */
const QA_EXP_BUILDER_WRITE = '/->\s*(insert|insertGetId|insertOrIgnore|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement)\s*\(/';

/** The tokens of AC-74: a workflow, a document number, a file, a route, a queued job. */
const QA_EXP_FORBIDDEN_NAMES = '/Flexipos\\\\Contracts\\\\Workflow|\bDocumentNumbers\b|\bStorage\s*::|\bUploadedFile\b|\bFilesystem\b|\bRoute\s*::|\bdispatch\s*\(|\bShouldQueue\b/';

function qaExpRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaExpRealPath(string $relative): string
{
    $real = realpath(qaExpRoot().'/'.$relative);

    if ($real === false) {
        throw new RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not widen it.");
    }

    return $real;
}

function qaExpFreshDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_exp_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaExpDeleteDirectory(string $directory): void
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
function qaExpSourceFiles(string $directory, string $prefix = ''): array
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
 * Finance's own files, keyed by path under `packages/finance/src`. Read once per process.
 *
 * @return array<string, string>
 */
function qaExpFinanceFiles(): array
{
    static $files = null;

    return $files ??= qaExpSourceFiles(qaExpRealPath('packages/finance/src'));
}

/**
 * Every production file rules (c) and (g) name. Read once per process.
 *
 * @return array<string, string> repo-relative path => code-only text
 */
function qaExpScannedFiles(): array
{
    static $files = null;

    if ($files !== null) {
        return $files;
    }

    $root = qaExpRoot();
    $files = [];

    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaExpSourceFiles($directory, 'packages/'.basename(dirname($directory)).'/src/');
    }

    foreach (glob($root.'/modules/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaExpSourceFiles($directory, 'modules/'.basename(dirname($directory)).'/src/');
    }

    $files += qaExpSourceFiles(qaExpRealPath('modules/host/app'), 'modules/host/app/');
    $files += qaExpSourceFiles(qaExpRealPath('modules/host/database'), 'modules/host/database/');

    return $files;
}

/**
 * The files this task's rules read: `Expenses/` and the fifteen slice directories.
 *
 * @param  array<string, string>  $files  keyed by path under `packages/finance/src`
 * @return array<string, string>
 */
function qaExpOwnFiles(array $files): array
{
    return array_filter(
        $files,
        static function (string $code, string $path): bool {
            if (str_starts_with($path, 'Expenses/')) {
                return true;
            }

            foreach (QA_EXP_SLICES as $slice) {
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
 * Files that name a table in code, by a word match.
 *
 * @param  array<string, string>  $files
 * @param  list<string>  $tables
 * @return list<string>
 */
function qaExpTableNamers(array $files, array $tables): array
{
    $pattern = '/\b(?:'.implode('|', array_map(preg_quote(...), $tables)).')\b/';

    return array_keys(array_filter($files, static fn (string $code): bool => preg_match($pattern, $code) === 1));
}

/**
 * The code of every method of a class, as `method => code`, in the order they are written.
 *
 * @return array<string, string>
 */
function qaExpMethods(string $code): array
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
 * One method with every call to another method of the same class expanded in place (lesson 9): a private helper that makes a
 * read or takes a lock is part of the method that calls it, so the order the construction rule reads is the order the
 * statements run in. Expanded to a fixed depth, once per call site.
 *
 * @param  array<string, string>  $methods
 */
function qaExpExpanded(array $methods, string $name, int $depth = 3): string
{
    $body = $methods[$name] ?? '';

    for ($round = 0; $round < $depth; $round++) {
        $before = $body;

        $body = (string) preg_replace_callback('/\$this\s*->\s*(\w+)\s*\(/', static function (array $match) use ($methods, $name): string {
            $called = $match[1];

            if ($called === $name || ! isset($methods[$called])) {
                return $match[0];
            }

            return '/* expanded '.$called.' */ '.$methods[$called].' /* end '.$called.' */ $this->'.$called.'(';
        }, $body);

        if ($body === $before) {
            break;
        }
    }

    return $body;
}

/**
 * The offset of the first occurrence of `$needle` in `$haystack`, or null.
 */
function qaExpFirst(string $haystack, string $needle): ?int
{
    $at = strpos($haystack, $needle);

    return $at === false ? null : $at;
}

/**
 * The position of each needle in a body, in the order given, as strings; empty when each is present and each comes after the
 * one before it. A positive assertion: every needle must be found.
 *
 * @param  list<string>  $needles
 * @return list<string>
 */
function qaExpOrderOffenders(string $path, string $label, string $body, array $needles): array
{
    $offenders = [];
    $previous = -1;
    $previousNeedle = null;

    foreach ($needles as $needle) {
        $at = qaExpFirst($body, $needle);

        if ($at === null) {
            $offenders[] = $path.' :: '.$label.' never calls '.$needle;

            continue;
        }

        if ($at < $previous) {
            $offenders[] = $path.' :: '.$label.' calls '.$needle.' before '.$previousNeedle;
        }

        $previous = max($previous, $at);
        $previousNeedle = $needle;
    }

    return $offenders;
}

/**
 * The `*Unlocked(` reads of a body, as `[name, offset]`, in order.
 *
 * @return list<array{0: string, 1: int}>
 */
function qaExpPlainReads(string $body): array
{
    preg_match_all('/->\s*(\w+Unlocked)\s*\(/', $body, $calls, PREG_OFFSET_CAPTURE);

    return array_map(static fn (array $call): array => [(string) $call[0], (int) $call[1]], $calls[1]);
}

/**
 * The construction of one handler's transaction method, as strings; empty when it is in order (plan Ruling 11, rule (h)):
 * the locks come in the order given, each found by an exact call; no plain read (`*Unlocked(`) comes before the last lock; and
 * the first plain read is the one named (an exact call, receiver included when `$firstPlain` carries one; null when the
 * method's first plain read is not one call, as when a replay answer may come first).
 *
 * @param  list<string>  $locks  the lock calls in order, the last one the one no plain read may precede
 * @return list<string>
 */
function qaExpTransactionOffenders(string $path, string $code, string $method, array $locks, ?string $firstPlain): array
{
    $methods = qaExpMethods($code);

    if (! isset($methods[$method])) {
        return [$path.' :: missing '.$method];
    }

    $body = qaExpExpanded($methods, $method);
    $offenders = qaExpOrderOffenders($path, $method, $body, $locks);
    $last = qaExpFirst($body, $locks[array_key_last($locks)]);

    if ($last === null) {
        return $offenders;
    }

    foreach (qaExpPlainReads($body) as [$name, $offset]) {
        if ($offset < $last) {
            $offenders[] = $path.' :: '.$name.' before '.$locks[array_key_last($locks)];
        }
    }

    if ($firstPlain === null) {
        return $offenders;
    }

    $first = qaExpFirst($body, $firstPlain);
    $reads = qaExpPlainReads($body);

    if ($first === null) {
        $offenders[] = $path.' :: '.$method.' never calls '.$firstPlain;
    } elseif ($reads !== [] && $reads[0][1] < $first) {
        $offenders[] = $path.' :: the first plain read of '.$method.' is '.$reads[0][0].', not '.$firstPlain;
    } elseif ($first < $last) {
        $offenders[] = $path.' :: '.$firstPlain.' before '.$locks[array_key_last($locks)];
    }

    return $offenders;
}

/**
 * Whether a handler's `handle` calls every peek before the first `->transaction(`, in the order given.
 *
 * @param  list<string>  $peeks
 * @return list<string>
 */
function qaExpPeekOffenders(string $path, string $code, array $peeks): array
{
    $methods = qaExpMethods($code);

    if (! isset($methods['handle'])) {
        return [$path.' :: missing handle'];
    }

    $handle = $methods['handle'];
    $transaction = strpos($handle, '->transaction(');

    if ($transaction === false) {
        return [$path.' :: no ->transaction( call in handle'];
    }

    $offenders = [];
    $previous = -1;

    foreach ($peeks as $peek) {
        $at = qaExpFirst($handle, '->'.$peek.'(');

        if ($at === null) {
            $offenders[] = $path.' :: handle never calls '.$peek;

            continue;
        }

        if ($at > $transaction) {
            $offenders[] = $path.' :: '.$peek.' after ->transaction(';
        }

        if ($at < $previous) {
            $offenders[] = $path.' :: '.$peek.' out of order';
        }

        $previous = max($previous, $at);
    }

    return $offenders;
}

/**
 * Float arithmetic or a float type in a file, scoped to the tokens the plan lists. String literals are blanked first, so a
 * message may say "float".
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaExpFloatTokenOffenders(array $files): array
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
 * Files that write one of the tables through a builder or a raw statement: a file that names a table in code and calls a write
 * verb, or a raw write statement on a table (the migrations only create).
 *
 * @param  array<string, string>  $files
 * @return array<string, list<string>> table => the paths that write it
 */
function qaExpWriters(array $files): array
{
    $writers = array_fill_keys(QA_EXP_TABLES, []);

    foreach ($files as $path => $code) {
        foreach (QA_EXP_TABLES as $table) {
            // Named by a string literal: `$this->expenses` is a rows property, not the table.
            $named = preg_match('/[\'"]'.$table.'[\'"]/', $code) === 1;
            $raw = preg_match('/\b(?:insert\s+into|update|delete\s+from|replace\s+into|truncate(?:\s+table)?)\s+[`"\']?'.$table.'\b/i', $code) === 1;
            $builder = $named && preg_match(QA_EXP_BUILDER_WRITE, $code) === 1;

            if ($raw || $builder) {
                $writers[$table][] = $path;
            }
        }
    }

    return $writers;
}

/**
 * The offenders of one writer class: its public operations (names, in order), each update's keys and its guard, **located by
 * method** and not by file, so a guard that sits in another method does not satisfy a method that lacks it (lesson 9).
 *
 * @param  list<string>  $operations
 * @param  array<string, array{keys: list<string>, guards: list<string>}>  $rules  per method
 * @return list<string>
 */
function qaExpWriterOffenders(string $path, string $code, array $operations, array $rules): array
{
    $methods = qaExpMethods($code);
    $offenders = [];

    $public = [];

    preg_match_all('/public\s+function\s+(\w+)\s*\(/', $code, $found);

    foreach ($found[1] as $name) {
        if ($name !== '__construct') {
            $public[] = $name;
        }
    }

    if ($public !== $operations) {
        $offenders[] = $path.' :: public operations are ['.implode(', ', $public).'], expected ['.implode(', ', $operations).']';
    }

    foreach ($rules as $method => $rule) {
        $body = $methods[$method] ?? null;

        if ($body === null) {
            $offenders[] = $path.' :: no method '.$method;

            continue;
        }

        foreach ($rule['guards'] as $guard) {
            if (! str_contains($body, $guard)) {
                $offenders[] = $path.' :: '.$method.' lacks its guard '.$guard;
            }
        }

        if ($rule['keys'] !== []) {
            preg_match('/->\s*update\s*\(\s*\[(.*?)\]\s*\)/s', $body, $update);
            preg_match_all('/[\'"](\w+)[\'"]\s*=>/', $update[1] ?? '', $keys);

            $set = $keys[1];
            sort($set);
            $allowed = $rule['keys'];
            sort($allowed);

            if ($set !== $allowed) {
                $offenders[] = $path.' :: '.$method.' sets ['.implode(', ', $set).'], expected ['.implode(', ', $allowed).']';
            }
        }
    }

    return $offenders;
}

/**
 * The per-method rules of the three writers: the keys an update sets and the guard it carries in the same statement.
 *
 * @return array<string, array<string, array{keys: list<string>, guards: list<string>}>> writer path => method => rule
 */
function qaExpWriterRules(): array
{
    return [
        'Expenses/ExpenseCategoryWriter.php' => [
            'update' => ['keys' => [], 'guards' => ["->whereNull('deleted_at')", 'UPDATABLE']],
            'setActive' => ['keys' => ['is_active', 'updated_at'], 'guards' => ["->whereNull('deleted_at')", "->where('is_active', ! \$active)"]],
            'softDelete' => ['keys' => ['deleted_at', 'updated_at'], 'guards' => ["->whereNull('deleted_at')"]],
        ],
        'Expenses/ExpenseWriter.php' => [
            'approve' => ['keys' => ['status', 'approved_by', 'approved_at', 'updated_at'], 'guards' => ["->where('status', ExpenseStatus::Submitted->value)"]],
            'reject' => ['keys' => ['status', 'rejected_by', 'rejected_at', 'rejected_reason', 'updated_at'], 'guards' => ["->where('status', ExpenseStatus::Submitted->value)"]],
            'cancel' => ['keys' => ['status', 'cancelled_by', 'cancelled_at', 'cancel_reason', 'updated_at'], 'guards' => ["->where('status', \$from->value)", 'canBecome(ExpenseStatus::Cancelled)']],
            'markPaid' => ['keys' => ['status', 'posted_at', 'updated_at'], 'guards' => ["->where('status', ExpenseStatus::Approved->value)"]],
            'markReversed' => ['keys' => ['status', 'updated_at'], 'guards' => ["->where('status', ExpenseStatus::Paid->value)"]],
        ],
        'Expenses/ExpensePaymentWriter.php' => [
            'markReversed' => ['keys' => ['status', 'reversal_entry_id', 'reversal_date', 'reversal_reason', 'reversed_at', 'reversed_by', 'updated_at'], 'guards' => ["->where('status', ExpensePaymentStatus::Paid->value)"]],
        ],
    ];
}

/**
 * Files that delete from, truncate or force-delete one of the three tables.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaExpDeleters(array $files): array
{
    $found = [];

    foreach ($files as $path => $code) {
        $named = preg_match('/[\'"](?:'.implode('|', QA_EXP_TABLES).')[\'"]/', $code) === 1;
        $verb = preg_match('/->\s*(delete|truncate|forceDelete|forceDestroy)\s*\(/', $code) === 1;
        $raw = preg_match('/\b(?:delete\s+from|truncate(?:\s+table)?)\s+[`"\']?(?:'.implode('|', QA_EXP_TABLES).')\b/i', $code) === 1;

        if ($raw || ($named && $verb)) {
            $found[] = $path;
        }
    }

    return $found;
}

/**
 * The terminal reads of a rows class that sit in a method not named `*Unlocked` and chain no lock.
 *
 * @return list<string>
 */
function qaExpUnlockedReadOffenders(string $path, string $code): array
{
    $offenders = [];

    foreach (qaExpMethods($code) as $name => $body) {
        if (str_ends_with($name, 'Unlocked') || $name === '__construct') {
            continue;
        }

        $reads = preg_match('/->\s*(first|get|count|value|pluck|exists|sum|max|min|find|sole)\s*\(/', $body) === 1;
        $locks = preg_match('/->\s*(lockForUpdate|sharedLock)\s*\(\s*\)/', $body) === 1;

        if ($reads && ! $locks) {
            $offenders[] = $path.' :: '.$name.' reads without a lock';
        }
    }

    return $offenders;
}

/**
 * Whether the failure class could carry a previous exception or the framework's own text: a parent constructor call with
 * more than one top-level argument, or any read of a message, statement, bindings or previous exception.
 *
 * @return list<string>
 */
function qaExpFailureClassOffenders(string $code): array
{
    $offenders = [];
    $at = strpos($code, 'parent::__construct(');
    $arguments = null;

    if ($at !== false) {
        $start = $at + strlen('parent::__construct(');
        $depth = 1;

        for ($index = $start; $index < strlen($code); $index++) {
            $depth += match ($code[$index]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($depth === 0) {
                $arguments = substr($code, $start, $index - $start);

                break;
            }
        }
    }

    if ($arguments === null) {
        $offenders[] = 'no parent::__construct call';
    } else {
        $depth = 0;
        $commas = 0;

        foreach (str_split($arguments) as $character) {
            $depth += match ($character) {
                '(', '[' => 1,
                ')', ']' => -1,
                default => 0,
            };

            if ($character === ',' && $depth === 0) {
                $commas++;
            }
        }

        if ($commas > 0) {
            $offenders[] = 'parent::__construct takes more than one argument (a code or a previous exception)';
        }
    }

    foreach (['getMessage', 'getSql', 'getBindings', 'getPrevious', 'getTraceAsString'] as $reader) {
        if (preg_match('/->\s*'.$reader.'\s*\(/', $code) === 1) {
            $offenders[] = 'reads '.$reader.'()';
        }
    }

    return $offenders;
}

/**
 * The parameter lists of the public static methods of a class, as `method => list<parameter name>`.
 *
 * @return array<string, list<string>>
 */
function qaExpTextParameters(string $code): array
{
    preg_match_all('/public\s+static\s+function\s+(\w+)\s*\(([^)]*)\)/', $code, $matches, PREG_SET_ORDER);

    $found = [];

    foreach ($matches as $match) {
        preg_match_all('/\$(\w+)/', $match[2], $names);
        $found[$match[1]] = $names[1];
    }

    return $found;
}

// ------------------------------------------------------------------ scope, anti-vacuity

it('every scanned directory exists and holds exactly the files the rules name', function () {
    $files = qaExpFinanceFiles();
    $own = qaExpOwnFiles($files);

    foreach (QA_EXP_SLICES as $slice) {
        expect($own)->toHaveKey('Features/'.$slice.'/'.$slice.'.php')
            ->and($own)->toHaveKey('Features/'.$slice.'/'.$slice.'Handler.php');
    }

    foreach (QA_EXP_WRITERS as [$path]) {
        expect($own)->toHaveKey($path);
    }

    foreach (QA_EXP_ROWS as $path) {
        expect($own)->toHaveKey($path);
    }

    foreach (['Expenses/ExpenseWriteFailed.php', 'Expenses/ExpenseText.php', 'Expenses/ExpenseReads.php', 'Expenses/ExpenseRecord.php'] as $path) {
        expect($own)->toHaveKey($path);
    }

    $slices = array_values(array_filter(array_keys($files), static fn (string $path): bool => preg_match('#\AFeatures/[^/]*Expense[^/]*/#', $path) === 1));
    $directories = array_values(array_unique(array_map(static fn (string $path): string => explode('/', $path)[1], $slices)));
    sort($directories);
    $named = QA_EXP_SLICES;
    sort($named);

    // Every slice directory with "Expense" in its name is one of the fifteen: a sixteenth is not scanned silently.
    expect($directories)->toBe($named)
        ->and(count($own))->toBeGreaterThan(40);

    $scanned = qaExpScannedFiles();

    expect($scanned)->toHaveKey('packages/finance/src/Expenses/ExpenseWriter.php')
        ->and(count($scanned))->toBeGreaterThan(200);

    foreach (QA_EXP_MIGRATIONS as $migration) {
        expect($scanned)->toHaveKey($migration);
    }
});

// ------------------------------------------------------------------ (a) one writer per table

it('(a): only ExpenseCategoryWriter writes expense_categories, only ExpenseWriter writes expenses and only ExpensePaymentWriter writes expense_payments, by builder verb or raw statement', function () {
    $files = qaExpFinanceFiles();
    $writers = qaExpWriters($files);
    $migrations = array_intersect_key(qaExpScannedFiles(), array_flip(QA_EXP_MIGRATIONS));

    foreach (QA_EXP_WRITERS as $table => [$path, $operations]) {
        expect($writers[$table])->toBe([$path], $table);

        // Anti-vacuity: the writer's own statements, in method order.
        $methods = array_keys(qaExpMethods($files[$path]));
        $positions = array_map(static fn (string $operation): int|false => array_search($operation, $methods, true), $operations);

        expect($positions)->not->toContain(false)
            ->and($positions)->toBe(array_values(array_unique($positions)));

        $sorted = $positions;
        sort($sorted);

        expect($positions)->toBe($sorted, $table.' writer methods are in the documented order');
    }

    // The three migrations only create: they write no row.
    expect(qaExpWriters($migrations))->toBe(['expense_categories' => [], 'expenses' => [], 'expense_payments' => []]);
});

it('(a) control: a planted builder write and a planted raw write outside the writer are reported, a read and a prose mention are not', function () {
    $directory = qaExpFreshDirectory();

    try {
        mkdir($directory.'/Features', 0777, true);
        file_put_contents($directory.'/Features/BuilderWrite.php', "<?php\n\$db->table('expenses')->update(['status' => 'x']);\n");
        file_put_contents($directory.'/Features/RawWrite.php', "<?php\n\$db->statement('update expense_payments set status = 1');\n");
        file_put_contents($directory.'/Features/RawInsert.php', "<?php\n\$db->insert('INSERT INTO `expense_categories` (id) values (1)');\n");
        file_put_contents($directory.'/Features/Read.php', "<?php\n\$db->table('expenses')->where('id', 1)->first();\n");
        file_put_contents($directory.'/Features/Prose.php', "<?php\n// writes expenses with ->insert( here\n\$x = 1;\n");

        $writers = qaExpWriters(qaExpSourceFiles($directory));

        expect($writers['expenses'])->toBe(['Features/BuilderWrite.php'])
            ->and($writers['expense_payments'])->toBe(['Features/RawWrite.php'])
            ->and($writers['expense_categories'])->toBe(['Features/RawInsert.php']);
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (b) each update sets only its keys and carries its guard in its own method

it('(b): each writer update sets only its allowed keys and carries its status guard inside the method that needs it, and no delete, truncate or force delete touches the three tables', function () {
    $files = qaExpFinanceFiles();

    foreach (QA_EXP_WRITERS as [$path, $operations]) {
        expect(qaExpWriterOffenders($path, $files[$path], $operations, qaExpWriterRules()[$path]))->toBe([], $path);
    }

    expect(qaExpDeleters(qaExpScannedFiles()))->toBe([]);
});

it('(b) control: a guard placed only in another method, an extra key, a missing operation, a planted delete and a raw delete are each reported; the shipped shape is not', function () {
    $good = <<<'PHP'
<?php
class W
{
    public function approve(string $id): int
    {
        return $this->t()->where('id', $id)->where('status', ExpenseStatus::Submitted->value)->update(['status' => 'a', 'approved_by' => $id, 'approved_at' => 1, 'updated_at' => 1]);
    }

    public function other(string $id): int
    {
        return $this->t()->where('id', $id)->update(['status' => 'b']);
    }
}
PHP;
    $rules = ['approve' => ['keys' => ['status', 'approved_by', 'approved_at', 'updated_at'], 'guards' => ["->where('status', ExpenseStatus::Submitted->value)"]]];
    $code = SourceRules::codeOnly($good);

    expect(qaExpWriterOffenders('W.php', $code, ['approve', 'other'], $rules))->toBe([]);

    // The guard sits in `other`, not in `approve`: a file-level search would pass it.
    $moved = SourceRules::codeOnly(str_replace(
        "->where('id', \$id)->where('status', ExpenseStatus::Submitted->value)->update(['status' => 'a'",
        "->where('id', \$id)->update(['status' => 'a'",
        str_replace("->where('id', \$id)->update(['status' => 'b']", "->where('id', \$id)->where('status', ExpenseStatus::Submitted->value)->update(['status' => 'b']", $good),
    ));

    expect(qaExpWriterOffenders('W.php', $moved, ['approve', 'other'], $rules))->toBe(['W.php :: approve lacks its guard ->where(\'status\', ExpenseStatus::Submitted->value)']);

    $extra = SourceRules::codeOnly(str_replace("'approved_at' => 1,", "'approved_at' => 1, 'description' => 'x',", $good));

    expect(qaExpWriterOffenders('W.php', $extra, ['approve', 'other'], $rules))->not->toBe([])
        ->and(qaExpWriterOffenders('W.php', $code, ['approve', 'other', 'delete'], $rules))->not->toBe([]);

    $directory = qaExpFreshDirectory();

    try {
        file_put_contents($directory.'/Deleter.php', "<?php\n\$db->table('expenses')->delete();\n");
        file_put_contents($directory.'/RawDeleter.php', "<?php\n\$db->statement('delete from expense_payments');\n");
        file_put_contents($directory.'/Clean.php', "<?php\n\$db->table('accounts')->delete();\n");

        expect(qaExpDeleters(qaExpSourceFiles($directory)))->toBe(['Deleter.php', 'RawDeleter.php']);
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (c) no other package names a table

it('(c): outside packages/finance/src and the three migrations, no production file names expense_categories, expenses or expense_payments', function () {
    $outside = array_filter(
        qaExpScannedFiles(),
        static fn (string $code, string $path): bool => ! str_starts_with($path, 'packages/finance/src/') && ! in_array($path, QA_EXP_MIGRATIONS, true),
        ARRAY_FILTER_USE_BOTH,
    );

    expect(qaExpTableNamers($outside, QA_EXP_TABLES))->toBe([]);

    // Anti-vacuity: the scan does read the three migrations, which do name them.
    $inside = array_intersect_key(qaExpScannedFiles(), array_flip(QA_EXP_MIGRATIONS));

    expect(array_keys($inside))->toEqualCanonicalizing(QA_EXP_MIGRATIONS)
        ->and(qaExpTableNamers($inside, QA_EXP_TABLES))->toEqualCanonicalizing(QA_EXP_MIGRATIONS);
});

it('(c) control: a planted table name under another package is reported, a prose mention and a longer table name are not', function () {
    $directory = qaExpFreshDirectory();

    try {
        mkdir($directory.'/Other', 0777, true);
        file_put_contents($directory.'/Other/Planted.php', "<?php\n\$db->table('expense_payments')->first();\n");
        file_put_contents($directory.'/Other/Prose.php', "<?php\n// reads expenses from the table\n\$x = 1;\n");
        file_put_contents($directory.'/Other/Longer.php', "<?php\n\$db->table('expenses_budget')->first();\n");
        file_put_contents($directory.'/Other/Clean.php', "<?php\n\$db->table('accounts')->first();\n");

        expect(qaExpTableNamers(qaExpSourceFiles($directory), QA_EXP_TABLES))->toBe(['Other/Planted.php']);
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (d) no journal write

it('(d): no file of this task names journal_entries, journal_lines or number_sequences', function () {
    $own = qaExpOwnFiles(qaExpFinanceFiles());

    expect(count($own))->toBeGreaterThan(40)
        ->and(qaExpTableNamers($own, ['journal_entries', 'journal_lines', 'number_sequences']))->toBe([]);
});

it('(d) control: a planted journal table is reported, a column name that contains one is not', function () {
    $directory = qaExpFreshDirectory();

    try {
        file_put_contents($directory.'/Planted.php', "<?php\n\$db->table('journal_lines')->insert([]);\n");
        file_put_contents($directory.'/Column.php', "<?php\n\$row->journal_entry_id;\n");

        expect(qaExpTableNamers(qaExpSourceFiles($directory), ['journal_entries', 'journal_lines', 'number_sequences']))->toBe(['Planted.php']);
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (e) no float

it('(e): no float, floatval, round, floor, ceil, number_format or float cast in a file of this task (scoped to these tokens)', function () {
    $own = qaExpOwnFiles(qaExpFinanceFiles());

    expect(count($own))->toBeGreaterThan(40)
        ->and(qaExpFloatTokenOffenders($own))->toBe([]);
});

it('(e) control: each planted token is reported, a message that says float and an is_float guard are not', function () {
    $directory = qaExpFreshDirectory();

    try {
        foreach (['round($x, 2)', 'floor($x)', 'ceil($x)', 'number_format($x)', '(float) $x', 'floatval($x)', 'fdiv($x, 2)'] as $index => $token) {
            file_put_contents($directory."/Planted{$index}.php", "<?php\n\$y = {$token};\n");
        }

        file_put_contents($directory.'/Message.php', "<?php\nthrow new Exception('A float amount is refused');\n");
        file_put_contents($directory.'/Guard.php', "<?php\nif (is_float(\$x)) { return; }\n");

        $offenders = qaExpFloatTokenOffenders(qaExpSourceFiles($directory));

        expect($offenders)->toHaveCount(7)->and($offenders)->not->toContain('Message.php')->and($offenders)->not->toContain('Guard.php');
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (f) the database is the boundary

it('(f): no file of this task names a database, a schema or a tenant', function () {
    $offenders = [];

    foreach (qaExpOwnFiles(qaExpFinanceFiles()) as $path => $code) {
        if (preg_match(QA_EXP_DATABASE_PATTERN, $code) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('(f) control: each planted way of naming a database or a tenant is reported', function () {
    $directory = qaExpFreshDirectory();

    try {
        $planted = [
            'DB::connection(\'x\')->table(\'expenses\')',
            '$db->select("select * from information_schema.tables")',
            '$db->table(\'other.expenses\')',
            '$row->tenant_id',
            'Tenancy::initialize($tenant)',
            '$db->setDefaultConnection(\'x\')',
        ];

        foreach ($planted as $index => $line) {
            file_put_contents($directory."/Planted{$index}.php", "<?php\n{$line};\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n\$db->table('expenses')->first();\n");

        $offenders = [];

        foreach (qaExpSourceFiles($directory) as $path => $code) {
            if (preg_match(QA_EXP_DATABASE_PATTERN, $code) === 1) {
                $offenders[] = $path;
            }
        }

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Clean.php');
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (g) no workflow, number, file, route or queue

it('(g): no file of this task names a workflow, a document number, a file store, an upload, a route or a queued job (AC-74)', function () {
    $offenders = [];

    foreach (qaExpOwnFiles(qaExpFinanceFiles()) as $path => $code) {
        if (preg_match(QA_EXP_FORBIDDEN_NAMES, $code) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('(g) control: each planted name is reported, a prose mention is not', function () {
    $directory = qaExpFreshDirectory();

    try {
        $planted = ['use Flexipos\\Contracts\\Workflow\\Engine', '$n = DocumentNumbers::next()', 'Storage::put($a, $b)', '$f = new UploadedFile', 'new Filesystem', 'Route::get($a)', 'dispatch($job)', 'class J implements ShouldQueue'];

        foreach ($planted as $index => $line) {
            file_put_contents($directory."/Planted{$index}.php", "<?php\n{$line};\n");
        }

        file_put_contents($directory.'/Prose.php', "<?php\n// no Route:: here, no dispatch( either\n\$x = 1;\n");

        $offenders = [];

        foreach (qaExpSourceFiles($directory) as $path => $code) {
            if (preg_match(QA_EXP_FORBIDDEN_NAMES, $code) === 1) {
                $offenders[] = $path;
            }
        }

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Prose.php');
    } finally {
        qaExpDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (h) lock construction

it('(h): the pay looks the payment up and peeks the financial account and the expense before the transaction; inside it the two accounts are locked shared, then the financial account, then the expense, and no plain read comes before the last lock, so the first plain read is the second look at the payment', function () {
    $path = 'Features/PayExpense/PayExpenseHandler.php';
    $code = qaExpFinanceFiles()[$path];

    expect(qaExpPeekOffenders($path, $code, ['byIdUnlocked', 'ledgerAccountsUnlocked', 'payPeekUnlocked']))->toBe([])
        ->and(qaExpTransactionOffenders($path, $code, 'pay', ['->anySharedLock(', '->anyForUpdate(', '->expenses->byIdForUpdate('], '->payments->byIdUnlocked('))->toBe([]);

    // Positive: the balance follows the second look, and the posting contract follows the balance.
    $body = qaExpExpanded(qaExpMethods($code), 'pay');

    expect(qaExpOrderOffenders($path, 'pay', $body, ['->payments->byIdUnlocked(', 'balanceUnlocked(', '->posting->post(', '->insertTransaction(', '->paymentWriter->insert(', '->markPaid(']))->toBe([]);
});

it('(h): the reversal looks the payment up and peeks the entry\'s lines and the ledger account before the transaction; inside it the accounts are locked shared, then the financial account, then the expense, the payment, the movement and the entry for update, with no plain read before the last', function () {
    $path = 'Features/ReverseExpensePayment/ReverseExpensePaymentHandler.php';
    $code = qaExpFinanceFiles()[$path];

    expect(qaExpPeekOffenders($path, $code, ['byIdUnlocked', 'linesOfEntryUnlocked', 'ledgerAccountsUnlocked']))->toBe([])
        ->and(qaExpTransactionOffenders(
            $path,
            $code,
            'reverse',
            ['->anySharedLock(', '->anyForUpdate(', '->expenses->byIdForUpdate(', '->payments->byIdForUpdate(', '->movements->byIdForUpdate(', '->entries->entryForUpdate('],
            null,
        ))->toBe([]);

    $body = qaExpExpanded(qaExpMethods($code), 'reverse');

    expect(qaExpOrderOffenders($path, 'reverse', $body, ['->entries->entryForUpdate(', '->posting->reverse(', '->markTransactionReversed(', '->paymentWriter->markReversed(', '->expenseWriter->markReversed(']))->toBe([]);
});

it('(h): the recording locks its category shared before its first plain read, and the category update, reactivation and deletion lock the category for update before they count or read the chart', function () {
    $files = qaExpFinanceFiles();

    $record = 'Features/RecordExpense/RecordExpenseHandler.php';

    expect(qaExpTransactionOffenders($record, $files[$record], 'record', ['->categories->byIdSharedLock('], '->expenses->byIdUnlocked('))->toBe([]);

    $update = 'Features/UpdateExpenseCategory/UpdateExpenseCategoryHandler.php';
    $delete = 'Features/DeleteExpenseCategory/DeleteExpenseCategoryHandler.php';
    $reactivate = 'Features/ReactivateExpenseCategory/ReactivateExpenseCategoryHandler.php';

    expect(qaExpOrderOffenders($update, 'update', qaExpExpanded(qaExpMethods($files[$update]), 'update'), ['->anySharedLock(', '->rows->byIdForUpdate(', '->expenses->countOfCategoryUnlocked(']))->toBe([])
        ->and(qaExpOrderOffenders($delete, 'delete', qaExpExpanded(qaExpMethods($files[$delete]), 'delete'), ['->rows->byIdForUpdate(', '->expenses->countOfCategoryUnlocked(']))->toBe([])
        ->and(qaExpOrderOffenders($reactivate, 'reactivate', qaExpExpanded(qaExpMethods($files[$reactivate]), 'reactivate'), ['->anySharedLock(', '->rows->byIdForUpdate(', 'LedgerAccountCheck::postable(']))->toBe([]);
});

it('(h) control: a plain read planted before the last lock, a peek planted after the transaction, a lock out of order, a missing lock and a plain read hidden in a private helper are each reported; a clean handler is not', function () {
    $clean = <<<'PHP'
<?php
class H
{
    public function handle(): mixed
    {
        $a = $this->payments->byIdUnlocked('p');
        $b = $this->accounts->ledgerAccountsUnlocked(['x']);

        return $this->tenant->transaction(fn () => $this->pay(), 2);
    }

    private function pay(): mixed
    {
        $this->ledgerAccounts->anySharedLock('a');
        $this->accounts->anyForUpdate('f');
        $this->expenses->byIdForUpdate('e');

        return $this->payments->byIdUnlocked('p');
    }
}
PHP;
    $locks = ['->anySharedLock(', '->anyForUpdate(', '->expenses->byIdForUpdate('];
    $offenders = static fn (string $code): array => qaExpTransactionOffenders('H.php', SourceRules::codeOnly($code), 'pay', $locks, '->payments->byIdUnlocked(');

    expect($offenders($clean))->toBe([])
        ->and(qaExpPeekOffenders('H.php', SourceRules::codeOnly($clean), ['byIdUnlocked', 'ledgerAccountsUnlocked']))->toBe([]);

    // A plain read before the expense lock.
    $plain = str_replace("        \$this->expenses->byIdForUpdate('e');", "        \$this->expenses->byIdUnlocked('e');\n        \$this->expenses->byIdForUpdate('e');", $clean);

    expect($offenders($plain))->not->toBe([]);

    // A plain read made by a private helper the transaction method calls before the last lock.
    $hidden = str_replace(
        "        \$this->ledgerAccounts->anySharedLock('a');",
        "        \$this->peekAgain();\n        \$this->ledgerAccounts->anySharedLock('a');",
        $clean,
    );
    $hidden = str_replace('    private function pay(): mixed', "    private function peekAgain(): void\n    {\n        \$this->expenses->byIdUnlocked('e');\n    }\n\n    private function pay(): mixed", $hidden);

    expect($offenders($hidden))->not->toBe([]);

    // The locks out of order, and a lock missing altogether.
    $swapped = str_replace(
        "        \$this->accounts->anyForUpdate('f');\n        \$this->expenses->byIdForUpdate('e');",
        "        \$this->expenses->byIdForUpdate('e');\n        \$this->accounts->anyForUpdate('f');",
        $clean,
    );
    $missing = str_replace("        \$this->expenses->byIdForUpdate('e');\n", '', $clean);

    expect($offenders($swapped))->not->toBe([])
        ->and($offenders($missing))->not->toBe([]);

    // A peek planted after the transaction opened.
    $late = str_replace("        \$b = \$this->accounts->ledgerAccountsUnlocked(['x']);\n\n        return \$this->tenant->transaction(fn () => \$this->pay(), 2);", "\n        \$r = \$this->tenant->transaction(fn () => \$this->pay(), 2);\n        \$b = \$this->accounts->ledgerAccountsUnlocked(['x']);\n\n        return \$r;", $clean);

    expect(qaExpPeekOffenders('H.php', SourceRules::codeOnly($late), ['byIdUnlocked', 'ledgerAccountsUnlocked']))->not->toBe([]);
});

// ------------------------------------------------------------------ (i) every terminal read of a rows class outside an *Unlocked method chains a lock

it('(i): every terminal read in the three rows classes outside a method named *Unlocked chains a lock', function () {
    $files = qaExpFinanceFiles();
    $offenders = [];

    foreach (QA_EXP_ROWS as $path) {
        $offenders = array_merge($offenders, qaExpUnlockedReadOffenders($path, $files[$path]));

        // Anti-vacuity: each class has locking reads, and its plain reads are named so.
        expect(count(qaExpMethods($files[$path])))->toBeGreaterThan(2)
            ->and(preg_match('/->\s*(lockForUpdate|sharedLock)\s*\(\s*\)/', $files[$path]))->toBe(1);
    }

    expect($offenders)->toBe([]);
});

it('(i) control: an unlocked terminal read in a method that is not named *Unlocked is reported; a locked one and a plain read named so are not', function () {
    $code = SourceRules::codeOnly(<<<'PHP'
<?php
class R
{
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    public function byIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }
}
PHP);

    expect(qaExpUnlockedReadOffenders('R.php', $code))->toBe(['R.php :: byIdShared reads without a lock']);
});

// ------------------------------------------------------------------ (j) the failure carries no message of the failure

it('(j): ExpenseWriteFailed takes no previous exception and never reads the failure\'s message, statement or bindings', function () {
    $code = qaExpFinanceFiles()['Expenses/ExpenseWriteFailed.php'];

    expect($code)->toContain('parent::__construct(')
        ->and(qaExpFailureClassOffenders($code))->toBe([]);
});

it('(j) control: a second constructor argument, a message read, a bindings read and a missing constructor are each reported; the shipped shape is not', function () {
    $shape = static fn (string $body): string => SourceRules::codeOnly("<?php\nfinal class F extends PDOException\n{\n{$body}\n}\n");

    expect(qaExpFailureClassOffenders($shape('private function __construct(string $m) { parent::__construct($m); }')))->toBe([])
        ->and(qaExpFailureClassOffenders($shape('private function __construct(string $m, $p) { parent::__construct($m, 0, $p); }')))->not->toBe([])
        ->and(qaExpFailureClassOffenders($shape('private function __construct($f) { parent::__construct($f->getMessage()); }')))->not->toBe([])
        ->and(qaExpFailureClassOffenders($shape("private function __construct(\$f) { parent::__construct('x'); \$b = \$f->getBindings(); }")))->not->toBe([])
        ->and(qaExpFailureClassOffenders($shape('private function x() {}')))->toBe(['no parent::__construct call']);
});

// ------------------------------------------------------------------ (k) the entry texts

it('(k): ExpenseText builds both entry texts from fixed words and the category code only: each method takes the code and nothing else', function () {
    $code = qaExpFinanceFiles()['Expenses/ExpenseText.php'];

    expect(qaExpTextParameters($code))->toBe(['paymentEntry' => ['categoryCode'], 'paymentReversal' => ['categoryCode']]);

    // The body concatenates a fixed string and that one parameter, and reads nothing else.
    foreach (qaExpMethods($code) as $name => $body) {
        if ($name === '__construct') {
            continue;
        }

        preg_match_all('/\$(\w+)/', $body, $variables);

        expect(array_values(array_unique($variables[1])))->toBe(['categoryCode'], $name);
    }
});

it('(k) control: a text method with a second parameter or a variable of its own is reported', function () {
    expect(qaExpTextParameters(SourceRules::codeOnly("<?php\nfinal class T\n{\n    public static function a(string \$categoryCode, string \$reason): string\n    {\n        return \$categoryCode.\$reason;\n    }\n}\n")))
        ->toBe(['a' => ['categoryCode', 'reason']]);
});
