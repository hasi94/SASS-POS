<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-043 step F1 - the bank transaction construction rules (AC-64, AC-65,
| AC-66 static half, plan Ruling 7 construction), written by dev
|--------------------------------------------------------------------------
|
| The shape of QaCashSourceRulesTest: its own helpers (prefix qaBtx, nothing is
| called from another Qa file), code only through SourceRules::codeOnly, and a
| planted-file control for every rule, run over a real temporary directory so the
| scan itself is shown able to fail.
|
| Why these are source rules. The SQLite stand-in compiles `lockForUpdate` and
| `sharedLock` to nothing, so no behavioural test can see a plain read made
| before the financial account's lock, a lock taken in the wrong order, or a
| peek made after the transaction opened. A construction test shows the order
| the statements were issued in; this file reads the order they are written in
| and stops a later edit from reopening what the construction tests prove.
|
| **It names what it scans.** Rules (a), (b), (e) and (f) read these files and
| nothing else: the four slice directories under
| `packages/finance/src/Features/` (PostBankTransaction, ReverseBankTransaction,
| GetBankTransaction, ListBankTransactions), the new Cash classes of this task
| (every file under `packages/finance/src/Cash/` whose name starts with
| `BankTransaction`, other than `BankTransactionRows`, `BankTransactionWriter` and
| `BankTransactionStatus`, which are the table's one reader, its one writer and
| T-042's status enum, covered by QaCashSourceRulesTest, plus `CounterAccountRule` and `MovementDirection`) and,
| for the guard rule, `packages/finance/src/Features/ReverseJournalEntry`. Rule
| (c) scans the `src` directory of every package and module, `modules/host/app`
| and `modules/host/database`. Never tests.
|
| Anti-vacuity: every list a rule walks is shown to be exactly the files it is
| meant to be, so a renamed or moved file fails loudly instead of leaving a rule
| reading nothing.
*/

/** The one tenant table this task writes, through the one writer. */
const QA_BTX_TABLE = 'bank_transactions';

/** The migration that creates it (T-042); the only file outside Finance that may name it. */
const QA_BTX_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_17_004202_create_bank_transactions_table.php';

/** T-046: the payments migration's foreign key names the table; the one other file allowed to (D-38). */
const QA_BTX_EXPENSE_PAYMENTS_MIGRATION = 'modules/host/database/migrations-tenant/2026_11_30_004603_create_expense_payments_table.php';

/** The four slice directories this task adds, under `packages/finance/src/Features/`. */
const QA_BTX_SLICES = ['PostBankTransaction', 'ReverseBankTransaction', 'GetBankTransaction', 'ListBankTransactions'];

/** The new Cash classes, exactly (the rows and the writer are the table's own and are scanned elsewhere). */
const QA_BTX_CASH_CLASSES = [
    'Cash/BankTransactionDraft.php', 'Cash/BankTransactionHead.php', 'Cash/BankTransactionInput.php', 'Cash/BankTransactionRecord.php',
    'Cash/BankTransactionReversalDraft.php', 'Cash/BankTransactionSummary.php', 'Cash/BankTransactionType.php', 'Cash/BankTransactionView.php',
    'Cash/BankTransactionWriteFailed.php', 'Cash/CounterAccountRule.php', 'Cash/MovementDirection.php',
];

/** The four handlers, whose construction rule (d) and database rule (f) read. */
const QA_BTX_HANDLERS = [
    'Features/PostBankTransaction/PostBankTransactionHandler.php', 'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php',
    'Features/GetBankTransaction/GetBankTransactionHandler.php', 'Features/ListBankTransactions/ListBankTransactionsHandler.php',
];

/** The pattern of AC-79: a database, a schema or a tenant named in a query. */
const QA_BTX_DATABASE_PATTERN = '/\bDB\s*::\s*connection\s*\(|\binformation_schema\b|\bschema\s*\(\s*[\'"]|\btable\s*\(\s*[\'"]\w+\.\w+[\'"]|\btenant_id\b|\bTenancy\s*::|\bsetDefaultConnection\s*\(/';

/** A write verb on a builder. */
const QA_BTX_BUILDER_WRITE = '/->\s*(insert|insertGetId|insertOrIgnore|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement)\s*\(/';

function qaBtxRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaBtxRealPath(string $relative): string
{
    $real = realpath(qaBtxRoot().'/'.$relative);

    if ($real === false) {
        throw new RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not widen it.");
    }

    return $real;
}

function qaBtxFreshDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_btx_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaBtxDeleteDirectory(string $directory): void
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
function qaBtxSourceFiles(string $directory, string $prefix = ''): array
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
function qaBtxFinanceFiles(): array
{
    static $files = null;

    return $files ??= qaBtxSourceFiles(qaBtxRealPath('packages/finance/src'));
}

/**
 * Every production file rule (c) names. Read once per process.
 *
 * @return array<string, string> repo-relative path => code-only text
 */
function qaBtxScannedFiles(): array
{
    static $files = null;

    if ($files !== null) {
        return $files;
    }

    $root = qaBtxRoot();
    $files = [];

    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaBtxSourceFiles($directory, 'packages/'.basename(dirname($directory)).'/src/');
    }

    foreach (glob($root.'/modules/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
        $files += qaBtxSourceFiles($directory, 'modules/'.basename(dirname($directory)).'/src/');
    }

    $files += qaBtxSourceFiles(qaBtxRealPath('modules/host/app'), 'modules/host/app/');
    $files += qaBtxSourceFiles(qaBtxRealPath('modules/host/database'), 'modules/host/database/');

    return $files;
}

/**
 * The files rules (a), (b), (e) and (f) read: the four slices and the new Cash classes of this task.
 *
 * @return array<string, string>
 */
function qaBtxOwnFiles(): array
{
    return array_filter(
        qaBtxFinanceFiles(),
        static function (string $code, string $path): bool {
            foreach (QA_BTX_SLICES as $slice) {
                if (str_starts_with($path, 'Features/'.$slice.'/')) {
                    return true;
                }
            }

            return in_array($path, QA_BTX_CASH_CLASSES, true);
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
function qaBtxTableNamers(array $files, array $tables): array
{
    $pattern = '/\b(?:'.implode('|', array_map(preg_quote(...), $tables)).')\b/';

    return array_keys(array_filter($files, static fn (string $code): bool => preg_match($pattern, $code) === 1));
}

/**
 * Files that call a write verb on a builder.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaBtxBuilderWriters(array $files): array
{
    return array_keys(array_filter($files, static fn (string $code): bool => preg_match(QA_BTX_BUILDER_WRITE, $code) === 1));
}

/**
 * Float arithmetic or a float type in a file, scoped to the tokens the plan lists: a float declaration or cast, a
 * conversion call, a rounding call, `number_format`. String literals are blanked first, so a message may say "float".
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaBtxFloatTokenOffenders(array $files): array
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
 * The code of every method of a class, as `method => code`.
 *
 * @return array<string, string>
 */
function qaBtxMethods(string $code): array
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
 * The construction of one handler, as strings; empty when it is in order (plan Ruling 7, rule (d)):
 *
 * 1. in `handle`, every peek in `$peeks` is called before `->transaction(`;
 * 2. in the transaction method `$method`, the shared lock on the accounts comes before the financial account's lock;
 * 3. in that method no `*Unlocked(` read comes before the last lock call `$lastLock` (the snapshot rule: under repeatable
 *    read a plain read starts the snapshot, so one made before the last lock of the transaction would silently reopen the
 *    same-id race and the overdraft rule);
 * 4. the first `*Unlocked(` read of that method is `$firstPlain`, so the read that follows the lock is the one it is meant
 *    to be (the second look at the movement in the post, the balance in the reversal).
 *
 * @param  list<string>  $peeks
 * @return list<string>
 */
function qaBtxConstructionOffenders(string $path, string $code, array $peeks, string $method, string $lastLock, string $firstPlain): array
{
    $offenders = [];
    $methods = qaBtxMethods($code);

    if (! isset($methods['handle']) || ! isset($methods[$method])) {
        return [$path.' :: missing handle or '.$method];
    }

    $handle = $methods['handle'];
    $transaction = strpos($handle, '->transaction(');

    if ($transaction === false) {
        return [$path.' :: no ->transaction( call in handle'];
    }

    foreach ($peeks as $peek) {
        $at = strpos($handle, '->'.$peek.'(');

        if ($at === false) {
            $offenders[] = $path.' :: handle never calls '.$peek;
        } elseif ($at > $transaction) {
            $offenders[] = $path.' :: '.$peek.' after ->transaction(';
        }
    }

    $body = $methods[$method];
    $shared = strpos($body, '->anySharedLock(');
    $lock = strrpos($body, '->'.$lastLock.'(');

    if ($shared === false || $lock === false) {
        return array_merge($offenders, [$path.' :: '.$method.' lacks anySharedLock or '.$lastLock]);
    }

    $update = strpos($body, '->anyForUpdate(');

    if ($update !== false && $shared > $update) {
        $offenders[] = $path.' :: anyForUpdate before anySharedLock';
    }

    preg_match_all('/->\s*(\w+Unlocked)\s*\(/', $body, $calls, PREG_OFFSET_CAPTURE);

    foreach ($calls[1] as [$name, $offset]) {
        if ($offset < $lock) {
            $offenders[] = $path.' :: '.$name.' before '.$lastLock;
        }
    }

    if (($calls[1][0][0] ?? $firstPlain) !== $firstPlain) {
        $offenders[] = $path.' :: first plain read is '.$calls[1][0][0].', not '.$firstPlain;
    }

    if (! in_array($firstPlain, array_column($calls[1], 0), true)) {
        $offenders[] = $path.' :: '.$method.' never reads '.$firstPlain;
    }

    return $offenders;
}

/**
 * The paren-balanced argument text of the first `parent::__construct(` call, or null when there is none.
 */
function qaBtxParentConstructArguments(string $code): ?string
{
    $at = strpos($code, 'parent::__construct(');

    if ($at === false) {
        return null;
    }

    $start = $at + strlen('parent::__construct(');
    $depth = 1;

    for ($index = $start; $index < strlen($code); $index++) {
        $depth += match ($code[$index]) {
            '(' => 1,
            ')' => -1,
            default => 0,
        };

        if ($depth === 0) {
            return substr($code, $start, $index - $start);
        }
    }

    return null;
}

/**
 * Whether the failure class could carry a previous exception or the framework's own text: a parent constructor call with
 * more than one top-level argument, or any read of a message, statement, bindings or previous exception.
 *
 * @return list<string>
 */
function qaBtxFailureClassOffenders(string $code): array
{
    $offenders = [];
    $arguments = qaBtxParentConstructArguments($code);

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

// ------------------------------------------------------------------ scope, anti-vacuity

it('every scanned directory exists and holds exactly the files the rules name', function () {
    $own = array_keys(qaBtxOwnFiles());
    $finance = array_keys(qaBtxFinanceFiles());

    foreach (QA_BTX_CASH_CLASSES as $path) {
        expect($finance)->toContain($path);
    }

    foreach (QA_BTX_HANDLERS as $path) {
        expect($finance)->toContain($path);
    }

    // The slices hold their command, their handler and, for the list, its result: nothing else.
    $slices = array_values(array_filter($own, static fn (string $path): bool => str_starts_with($path, 'Features/')));
    sort($slices);

    expect($slices)->toBe([
        'Features/GetBankTransaction/GetBankTransaction.php',
        'Features/GetBankTransaction/GetBankTransactionHandler.php',
        'Features/ListBankTransactions/ListBankTransactions.php',
        'Features/ListBankTransactions/ListBankTransactionsHandler.php',
        'Features/ListBankTransactions/ListBankTransactionsResult.php',
        'Features/PostBankTransaction/PostBankTransaction.php',
        'Features/PostBankTransaction/PostBankTransactionHandler.php',
        'Features/ReverseBankTransaction/ReverseBankTransaction.php',
        'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php',
    ])->and(count($own))->toBe(count($slices) + count(QA_BTX_CASH_CLASSES));

    // The Cash classes are every `BankTransaction*` file but the rows, the writer and T-042's status enum, plus the two rule
    // classes: a new one
    // must be added to the list here, so it is scanned.
    $cash = array_values(array_filter(
        $finance,
        static fn (string $path): bool => preg_match('#\ACash/(?:BankTransaction(?!Rows\.php|Writer\.php|Status\.php)\w*|CounterAccountRule|MovementDirection)\.php\z#', $path) === 1,
    ));
    sort($cash);
    $expected = QA_BTX_CASH_CLASSES;
    sort($expected);

    expect($cash)->toBe($expected);
});

// ------------------------------------------------------------------ (a) no journal write, no table write

it('(a): no handler or new Cash class of this task names journal_entries, journal_lines or number_sequences, or writes a table through a builder', function () {
    $own = qaBtxOwnFiles();

    expect(qaBtxTableNamers($own, ['journal_entries', 'journal_lines', 'number_sequences']))->toBe([])
        ->and(qaBtxBuilderWriters($own))->toBe([])
        ->and(count($own))->toBeGreaterThan(18);

    // The guard's own directory names no journal table either: the journal is read through JournalRows.
    $guard = qaBtxSourceFiles(qaBtxRealPath('packages/finance/src/Features/ReverseJournalEntry'), 'Features/ReverseJournalEntry/');

    expect(array_keys($guard))->toBe(['Features/ReverseJournalEntry/ReverseJournalEntry.php', 'Features/ReverseJournalEntry/ReverseJournalEntryHandler.php'])
        ->and(qaBtxTableNamers($guard, ['journal_entries', 'journal_lines', 'number_sequences']))->toBe([])
        ->and(qaBtxBuilderWriters($guard))->toBe([]);
});

it('(a) control: a planted journal table, a planted builder write and a column name that contains one are reported or not as they should be', function () {
    $directory = qaBtxFreshDirectory();

    try {
        file_put_contents($directory.'/A.php', "<?php\n\$c->table('journal_lines')->count();\n");
        file_put_contents($directory.'/B.php', "<?php\n\$c->table('number_sequences')->increment('next_number');\n");
        file_put_contents($directory.'/C.php', "<?php\n\$leg['journal_entry_id'] = \$id;\n\$this->writer->insertTransaction(\$row);\n");
        file_put_contents($directory.'/D.php', "<?php\n\$c->table('x')->where('id', 1)->delete();\n");

        $files = qaBtxSourceFiles($directory);

        expect(qaBtxTableNamers($files, ['journal_entries', 'journal_lines', 'number_sequences']))->toBe(['A.php', 'B.php'])
            ->and(qaBtxBuilderWriters($files))->toBe(['B.php', 'D.php']);
    } finally {
        qaBtxDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (b) no float

it('(b): no float, floatval, round, floor, ceil, number_format or float cast in a handler or new Cash class of this task (scoped to these tokens)', function () {
    expect(qaBtxFloatTokenOffenders(qaBtxOwnFiles()))->toBe([]);

    // The guard's handler is scanned for the same tokens: it touches no money.
    expect(qaBtxFloatTokenOffenders(qaBtxSourceFiles(qaBtxRealPath('packages/finance/src/Features/ReverseJournalEntry'))))->toBe([]);
});

it('(b) control: each planted token is reported, a message that says float and an is_float guard are not', function () {
    $directory = qaBtxFreshDirectory();

    try {
        $planted = [
            '$a = (float) $x;', '$a = floatval($x);', '$a = round($x, 2);', '$a = floor($x);', '$a = ceil($x);',
            '$a = number_format($x, 4);', 'function f(float $x): float { return $x; }', '$a = (double) $x;',
        ];

        foreach ($planted as $index => $statement) {
            file_put_contents($directory.'/P'.$index.'.php', "<?php\n".$statement."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\nthrow new E('a float is never accepted');\n\$ok = is_float(\$x);\n// round(\$x)\n");

        $offenders = qaBtxFloatTokenOffenders(qaBtxSourceFiles($directory));

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Clean.php');
    } finally {
        qaBtxDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (c) no other package names the table

it('(c): outside packages/finance/src, the T-042 migration and the T-046 payments migration, no production file names bank_transactions', function () {
    $outside = array_filter(
        qaBtxScannedFiles(),
        static fn (string $code, string $path): bool => ! str_starts_with($path, 'packages/finance/src/')
            && $path !== QA_BTX_MIGRATION
            && $path !== QA_BTX_EXPENSE_PAYMENTS_MIGRATION,
        ARRAY_FILTER_USE_BOTH,
    );

    // Anti-vacuity: the same scan finds the namers inside the allowed area, and the area outside it is large.
    $inside = qaBtxTableNamers(array_diff_key(qaBtxScannedFiles(), $outside), [QA_BTX_TABLE]);

    expect(count($outside))->toBeGreaterThan(400)
        ->and($inside)->toContain(QA_BTX_MIGRATION)
        ->and($inside)->toContain(QA_BTX_EXPENSE_PAYMENTS_MIGRATION)
        ->and($inside)->toContain('packages/finance/src/Cash/BankTransactionWriter.php')
        ->and($inside)->toContain('packages/finance/src/Cash/BankTransactionRows.php')
        ->and(qaBtxTableNamers($outside, [QA_BTX_TABLE]))->toBe([]);
});

it('(c) control: a planted table name under another package is reported, a prose mention and a longer table name are not', function () {
    $directory = qaBtxFreshDirectory();

    try {
        mkdir($directory.'/organization/src', 0777, true);
        file_put_contents($directory.'/organization/src/Planted.php', "<?php\n\$c->table('bank_transactions')->count();\n");
        file_put_contents($directory.'/organization/src/Prose.php', "<?php\n/** bank_transactions is Finance's */\n\$c->table('accounts')->count();\n");
        file_put_contents($directory.'/organization/src/Longer.php', "<?php\n\$c->table('bank_transactions_archive')->count();\n");

        $files = qaBtxSourceFiles($directory.'/organization/src', 'packages/organization/src/');

        expect(qaBtxTableNamers($files, [QA_BTX_TABLE]))->toBe(['packages/organization/src/Planted.php']);
    } finally {
        qaBtxDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (d) lock construction

it('(d): the post looks up and peeks before the transaction, locks the accounts before the financial account, and makes no plain read before that lock; its first plain read is the second look at the movement', function () {
    $files = qaBtxFinanceFiles();
    $post = 'Features/PostBankTransaction/PostBankTransactionHandler.php';

    expect(qaBtxConstructionOffenders($post, $files[$post], ['byIdUnlocked', 'ledgerAccountsUnlocked'], 'post', 'anyForUpdate', 'byIdUnlocked'))->toBe([]);

    // Anti-vacuity: the method really takes both locks and makes the second look and the balance read.
    $body = qaBtxMethods($files[$post])['post'];

    expect($body)->toContain('->anySharedLock(')->toContain('->anyForUpdate(')->toContain('->byIdUnlocked(')->toContain('->balanceUnlocked(');
});

it('(d): the reversal looks up and peeks before the transaction, locks the accounts, the financial account, the movement and the entry in that order, and makes no plain read before the last of them; its first plain read is the balance', function () {
    $files = qaBtxFinanceFiles();
    $reverse = 'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php';

    // The entry's lock (W-1) is the last lock: the "already reversed" decision is made on the entry as locked, and no plain
    // read, which would build the read view, comes before it.
    expect(qaBtxConstructionOffenders($reverse, $files[$reverse], ['byIdUnlocked', 'ledgerAccountsUnlocked', 'entryByIdUnlocked', 'linesOfEntryUnlocked'], 'reverse', 'entryForUpdate', 'balanceUnlocked'))->toBe([]);

    $body = qaBtxMethods($files[$reverse])['reverse'];

    expect($body)->toContain('->entryForUpdate(')->toContain('->byIdForUpdate(')
        ->and(strpos($body, '->anySharedLock('))->toBeLessThan((int) strpos($body, '->anyForUpdate('))
        ->and(strpos($body, '->anyForUpdate('))->toBeLessThan((int) strpos($body, '->byIdForUpdate('))
        ->and(strpos($body, '->byIdForUpdate('))->toBeLessThan((int) strpos($body, '->entryForUpdate('))
        ->and(strpos($body, '->entryForUpdate('))->toBeLessThan((int) strpos($body, '->balanceUnlocked('));
});

it('(d) control: a plain read planted before the lock, a peek planted after the transaction, a lock out of order and a missing read are each reported; a clean handler is not', function () {
    $good = <<<'PHP'
<?php
class H {
    public function handle() {
        $a = $this->rows->byIdUnlocked($id);
        $b = $this->rows->ledgerAccountsUnlocked([$id]);
        return $this->tenant->transaction(fn () => $this->post(), 2);
    }
    private function post() {
        $this->l->anySharedLock($x);
        $this->r->anyForUpdate($y);
        $w = $this->rows->byIdUnlocked($id);
        $n = $this->ledger->numbersUnlocked([$e]);
    }
}
PHP;

    $plainBeforeLock = str_replace("\$this->l->anySharedLock(\$x);\n", "\$p = \$this->ledger->balanceUnlocked(\$a);\n        \$this->l->anySharedLock(\$x);\n", $good);
    $peekAfter = str_replace("        \$b = \$this->rows->ledgerAccountsUnlocked([\$id]);\n        return", '        return', str_replace('        $n = $this->ledger', "        \$b = \$this->rows->ledgerAccountsUnlocked([\$id]);\n        \$n = \$this->ledger", $good));
    $reordered = str_replace(["\$this->l->anySharedLock(\$x);\n        \$this->r->anyForUpdate(\$y);", '__'], ["\$this->r->anyForUpdate(\$y);\n        \$this->l->anySharedLock(\$x);", '__'], $good);
    $wrongFirst = str_replace("        \$w = \$this->rows->byIdUnlocked(\$id);\n", "        \$n0 = \$this->ledger->numbersUnlocked([\$e]);\n        \$w = \$this->rows->byIdUnlocked(\$id);\n", $good);
    $peeks = ['byIdUnlocked', 'ledgerAccountsUnlocked'];

    expect(qaBtxConstructionOffenders('G.php', $good, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toBe([])
        ->and(qaBtxConstructionOffenders('B.php', $plainBeforeLock, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toContain('B.php :: balanceUnlocked before anyForUpdate')
        ->and(qaBtxConstructionOffenders('A.php', $peekAfter, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toContain('A.php :: handle never calls ledgerAccountsUnlocked')
        ->and(qaBtxConstructionOffenders('R.php', $reordered, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toBe(['R.php :: anyForUpdate before anySharedLock'])
        ->and(qaBtxConstructionOffenders('F.php', $wrongFirst, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toBe(['F.php :: first plain read is numbersUnlocked, not byIdUnlocked'])
        ->and(qaBtxConstructionOffenders('M.php', $good, $peeks, 'post', 'anyForUpdate', 'balanceUnlocked'))->toContain('M.php :: post never reads balanceUnlocked')
        ->and(qaBtxConstructionOffenders('X.php', "<?php\nclass H {\npublic function handle() { return 1; }\n}\n", $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toBe(['X.php :: missing handle or post']);

    // A peek after the transaction opens is reported by its position, not only by absence.
    $late = str_replace("        \$b = \$this->rows->ledgerAccountsUnlocked([\$id]);\n        return \$this->tenant->transaction(fn () => \$this->post(), 2);", '        return $this->tenant->transaction(fn () => $this->rows->ledgerAccountsUnlocked([$id]), 2);', $good);

    expect(qaBtxConstructionOffenders('L.php', $late, $peeks, 'post', 'anyForUpdate', 'byIdUnlocked'))->toContain('L.php :: ledgerAccountsUnlocked after ->transaction(');

    // The reversal's shape (W-1): the entry is the last lock. The balance read planted before it, or no entry lock at all, is reported.
    $reversal = "<?php\nclass H {\npublic function handle() {\n\$a = \$this->rows->byIdUnlocked(\$id);\nreturn \$this->tenant->transaction(fn () => \$this->reverse(), 2);\n}\n"
        ."private function reverse() {\n\$this->l->anySharedLock(\$x);\n\$this->r->anyForUpdate(\$y);\n\$this->m->byIdForUpdate(\$id);\n\$this->e->entryForUpdate(\$e);\n\$b = \$this->ledger->balanceUnlocked(\$a);\n}\n}\n";
    $balanceFirst = str_replace("\$this->e->entryForUpdate(\$e);\n\$b = \$this->ledger->balanceUnlocked(\$a);\n", "\$b = \$this->ledger->balanceUnlocked(\$a);\n\$this->e->entryForUpdate(\$e);\n", $reversal);
    $noEntryLock = str_replace("\$this->e->entryForUpdate(\$e);\n", '', $reversal);

    expect(qaBtxConstructionOffenders('V.php', $reversal, ['byIdUnlocked'], 'reverse', 'entryForUpdate', 'balanceUnlocked'))->toBe([])
        ->and(qaBtxConstructionOffenders('W.php', $balanceFirst, ['byIdUnlocked'], 'reverse', 'entryForUpdate', 'balanceUnlocked'))->toBe(['W.php :: balanceUnlocked before entryForUpdate'])
        ->and(qaBtxConstructionOffenders('N.php', $noEntryLock, ['byIdUnlocked'], 'reverse', 'entryForUpdate', 'balanceUnlocked'))->toBe(['N.php :: reverse lacks anySharedLock or entryForUpdate']);
});

// ------------------------------------------------------------------ (e) the write failure carries no message of the failure

it('(e): BankTransactionWriteFailed takes no previous exception and never reads the failure\'s message, statement or bindings', function () {
    $code = qaBtxFinanceFiles()['Cash/BankTransactionWriteFailed.php'];

    expect(qaBtxFailureClassOffenders($code))->toBe([])
        ->and(qaBtxParentConstructArguments($code))->not->toBeNull();
});

it('(e) control: a second constructor argument, a message read, a bindings read and a missing constructor are each reported; the shipped shape is not', function () {
    $clean = "<?php\nfinal class F extends PDOException {\nprivate function __construct(\$m, \$p) { parent::__construct(\$p === null ? \$m : \$m.' '.\$p); }\n}\n";
    $previous = "<?php\nfinal class F extends PDOException {\nprivate function __construct(\$m, \$e) { parent::__construct(\$m, 0, \$e); }\n}\n";
    $message = "<?php\nfinal class F extends PDOException {\nprivate function __construct(\$e) { parent::__construct('x'.\$e->getMessage()); }\n}\n";
    $bindings = "<?php\nfinal class F extends PDOException {\nprivate function __construct(\$e) { parent::__construct('x'); \$b = \$e->getBindings(); }\n}\n";
    $none = "<?php\nfinal class F extends PDOException {\n}\n";

    expect(qaBtxFailureClassOffenders($clean))->toBe([])
        ->and(qaBtxFailureClassOffenders($previous))->toBe(['parent::__construct takes more than one argument (a code or a previous exception)'])
        ->and(qaBtxFailureClassOffenders($message))->toBe(['reads getMessage()'])
        ->and(qaBtxFailureClassOffenders($bindings))->toBe(['reads getBindings()'])
        ->and(qaBtxFailureClassOffenders($none))->toBe(['no parent::__construct call']);
});

// ------------------------------------------------------------------ (f) the database is the boundary

it('(f): no handler of this task names a database, a schema or a tenant', function () {
    $files = qaBtxFinanceFiles();
    $offenders = [];

    foreach (QA_BTX_HANDLERS as $path) {
        if (preg_match(QA_BTX_DATABASE_PATTERN, $files[$path]) === 1) {
            $offenders[] = $path;
        }
    }

    foreach (qaBtxOwnFiles() as $path => $code) {
        if (preg_match(QA_BTX_DATABASE_PATTERN, $code) === 1) {
            $offenders[] = $path;
        }
    }

    expect(array_values(array_unique($offenders)))->toBe([]);
});

it('(f) control: each planted way of naming a database or a tenant is reported', function () {
    $directory = qaBtxFreshDirectory();

    try {
        $planted = [
            "\$c = DB::connection('flexipos_tenant');",
            "\$c->table('other_db.bank_transactions')->count();",
            "\$c->statement('select * from information_schema.tables');",
            "\$c->table('x')->where('tenant_id', 1)->count();",
            'Tenancy::enter($t);',
        ];

        foreach ($planted as $index => $statement) {
            file_put_contents($directory.'/P'.$index.'.php', "<?php\n".$statement."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n\$c = \$this->tenant->get();\n\$c->table('bank_transactions')->count();\n");

        $offenders = [];

        foreach (qaBtxSourceFiles($directory) as $path => $code) {
            if (preg_match(QA_BTX_DATABASE_PATTERN, $code) === 1) {
                $offenders[] = $path;
            }
        }

        expect($offenders)->toHaveCount(count($planted))->and($offenders)->not->toContain('Clean.php');
    } finally {
        qaBtxDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ the journal-reversal guard keys on the source type alone

it('the manual journal reversal refuses on source_type alone and never on a purpose, so every present and future purpose is covered (AC-49)', function () {
    $code = qaBtxFinanceFiles()['Features/ReverseJournalEntry/ReverseJournalEntryHandler.php'];

    expect($code)->toContain('->source_type !== JournalSourceType::BankTransaction->value')
        ->and($code)->toContain('FinanceRefusal::ReversalOwnedBySource')
        ->and($code)->not->toContain('source_purpose');
});

it('the posting contract still says it refuses nothing on the ground that a document owns the entry, and its guard stays in the handler (AC-50)', function () {
    $contract = (string) file_get_contents(qaBtxRealPath('packages/contracts/src/Finance/PostingService.php'));

    expect($contract)->toContain('function reverse(')
        ->and($contract)->toContain('This contract does not know who owns an entry')
        ->and($contract)->toContain('refuses nothing on that ground')
        ->and($contract)->not->toContain('reversal_owned_by_source(\'');
});
