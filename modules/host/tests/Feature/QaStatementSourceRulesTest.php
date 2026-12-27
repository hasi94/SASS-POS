<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-049 step F1 - the financial statements' construction rules (AC-5, AC-55,
| AC-57 to AC-60), written by dev
|--------------------------------------------------------------------------
|
| The shape of QaExpenseSourceRulesTest: its own helpers (prefix qaStm, nothing
| is called from another Qa file), code only through SourceRules::codeOnly, and
| a planted-file control for every rule, run over a real temporary directory so
| the scan itself is shown able to fail.
|
| **It names what it scans.** The task's files are every file under
| `packages/finance/src/Statements`, the four slice directories under
| `packages/finance/src/Features` (GetTrialBalance, GetGeneralLedger,
| GetProfitAndLoss, GetBalanceSheet), `packages/finance/src/Journal/
| StatementReads.php`, and the three methods this task added to `AccountRows` and
| `PeriodRows`, located by name. Rules (d) and (e) also read the `src` directory
| of every package and module and `modules/host/app`. Never tests.
|
| Anti-vacuity: every set a rule walks is shown to hold the files it is meant to
| hold, so a renamed or moved file fails loudly instead of leaving a rule
| reading nothing.
|
| Rule (c) in words. A figure is never touched by a machine operator: no float, no
| rounding or integer-division call, no array_sum, and no arithmetic operator
| written directly on a variable or a property named like a figure. The
| arithmetic is a method call on an exact decimal; the scan reads the code with
| its string literals blanked, so a prose or SQL string never reports.
|
| AC-57 (no migration, no new index) is not a scan: the hand-back records that the
| diff of the database and environment files is empty.
*/

/** The four statement slices under `packages/finance/src/Features/`. */
const QA_STM_SLICES = ['GetTrialBalance', 'GetGeneralLedger', 'GetProfitAndLoss', 'GetBalanceSheet'];

/** The three reads this task added to the rows classes: file => methods. */
const QA_STM_ROWS_METHODS = [
    'Accounts/AccountRows.php' => ['everyAccountUnlocked'],
    'Periods/PeriodRows.php' => ['periodsTouchingUnlocked', 'yearCoveringUnlocked'],
];

/** The pattern of AC-60: a database, a schema or a tenant named in a query. */
const QA_STM_DATABASE_PATTERN = '/\bDB\s*::\s*connection\s*\(|\binformation_schema\b|\bschema\s*\(\s*[\'"]|\btable\s*\(\s*[\'"]\w+\.\w+[\'"]|\btenant_id\b|\bTenancy\s*::|\bsetDefaultConnection\s*\(/';

/** A builder call that names a table by a string literal (rule (b), and its control). */
const QA_STM_TABLE_CALL = '/\b(?:table|from|join|leftJoin|rightJoin|fromSub|joinSub|leftJoinSub)\s*\(\s*[\'"]/';

/** A write verb on a builder, a raw write statement, a lock clause or a transaction (rule (a)). */
const QA_STM_WRITE_OR_LOCK = '/->\s*(?:insert|insertGetId|insertOrIgnore|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement|lockForUpdate|sharedLock|transaction|beginTransaction)\s*\(|\binsert\s+into\b|\bupdate\s+\w+\s+set\b|\bdelete\s+from\b|\bfor\s+update\b|\block\s+in\s+share\s+mode\b|\btruncate\s+table\b/i';

/** A float, a rounding call, an integer division or an array sum (rule (c), first half). */
const QA_STM_FLOAT = '/\bfloat\b|\(\s*(?:float|double|real)\s*\)|\bfloatval\s*\(|\bdoubleval\s*\(|\b(?:round|floor|ceil|number_format|intdiv|fdiv|array_sum)\s*\(/i';

/** A name that reads as a figure. */
const QA_STM_FIGURE_NAME = '(?:debit|credit|balance|total|net|opening|closing|movement|result|difference|change|figure)';

/** Generation time, a clock or a random value (rule (f)): a statement's answer carries none. */
const QA_STM_NONDETERMINISM = '/\bCache\s*::|(?<![\w:>$])(?<!function )(?:now|date|time|microtime|uniqid|mt_rand|rand)\s*\(|\bRunnerClock\b|\bCarbon\b|\brandom_\w+\s*\(|\bStr\s*::\s*(?:ulid|uuid|random)\b/';

function qaStmRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaStmRealPath(string $relative): string
{
    $real = realpath(qaStmRoot().'/'.$relative);

    if ($real === false) {
        throw new RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not widen it.");
    }

    return $real;
}

function qaStmFreshDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_stm_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaStmDeleteDirectory(string $directory): void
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
function qaStmSourceFiles(string $directory, string $prefix = ''): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        $files[$prefix.str_replace('\\', '/', $file->getRelativePathname())] = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
    }

    return $files;
}

/**
 * Finance's own files, keyed by path under `packages/finance/src`. Read once per process.
 *
 * @return array<string, string>
 */
function qaStmFinanceFiles(): array
{
    static $files = null;

    return $files ??= qaStmSourceFiles(qaStmRealPath('packages/finance/src'));
}

/**
 * Every production file rules (d) and (e) name. Read once per process.
 *
 * @return array<string, string> repo-relative path => code-only text
 */
function qaStmScannedFiles(): array
{
    static $files = null;

    if ($files !== null) {
        return $files;
    }

    $files = [];

    foreach (glob(qaStmRoot().'/packages/*', GLOB_ONLYDIR) ?: [] as $package) {
        $files += qaStmSourceFiles($package.'/src', 'packages/'.basename($package).'/src/');
    }

    foreach (glob(qaStmRoot().'/modules/*', GLOB_ONLYDIR) ?: [] as $module) {
        $files += qaStmSourceFiles($module.'/src', 'modules/'.basename($module).'/src/');
    }

    $files += qaStmSourceFiles(qaStmRealPath('modules/host/app'), 'modules/host/app/');

    return $files;
}

/**
 * The code of one method, from its `function` keyword to the brace that closes it, or null when it is not there.
 */
function qaStmMethodBody(string $code, string $method): ?string
{
    if (preg_match('/function\s+'.preg_quote($method, '/').'\s*\(/', $code, $found, PREG_OFFSET_CAPTURE) !== 1) {
        return null;
    }

    $start = (int) $found[0][1];
    $open = strpos($code, '{', $start);

    if ($open === false) {
        return null;
    }

    $depth = 0;

    for ($at = $open, $length = strlen($code); $at < $length; $at++) {
        if ($code[$at] === '{') {
            $depth++;
        } elseif ($code[$at] === '}') {
            $depth--;

            if ($depth === 0) {
                return substr($code, $start, $at - $start + 1);
            }
        }
    }

    return null;
}

/**
 * The files this task's rules read, as `label => code`: `Statements/`, the four slices, `Journal/StatementReads.php`, and the
 * three added methods of the rows classes, each under its own label.
 *
 * @param  array<string, string>  $files  keyed by path under `packages/finance/src`
 * @return array<string, string>
 */
function qaStmOwnFiles(array $files): array
{
    $own = array_filter(
        $files,
        static function (string $code, string $path): bool {
            if (str_starts_with($path, 'Statements/') || $path === 'Journal/StatementReads.php') {
                return true;
            }

            foreach (QA_STM_SLICES as $slice) {
                if (str_starts_with($path, 'Features/'.$slice.'/')) {
                    return true;
                }
            }

            return false;
        },
        ARRAY_FILTER_USE_BOTH,
    );

    foreach (QA_STM_ROWS_METHODS as $file => $methods) {
        foreach ($methods as $method) {
            $body = qaStmMethodBody($files[$file] ?? '', $method);

            if ($body !== null) {
                $own[$file.'::'.$method] = $body;
            }
        }
    }

    return $own;
}

/**
 * The text with every string literal blanked, so a SQL or prose string never reports as code.
 */
function qaStmBlankStrings(string $code): string
{
    $blanked = preg_replace_callback(
        '/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/s',
        static fn (array $match): string => $match[0][0].str_repeat(' ', strlen($match[0]) - 2).$match[0][0],
        $code,
    );

    return (string) $blanked;
}

/**
 * Files whose code matches a pattern.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaStmMatching(array $files, string $pattern, bool $blank = false): array
{
    $found = [];

    foreach ($files as $path => $code) {
        if (preg_match($pattern, $blank ? qaStmBlankStrings($code) : $code) === 1) {
            $found[] = $path;
        }
    }

    return $found;
}

/**
 * Files that put an arithmetic operator directly on a variable or a property named like a figure, strings blanked.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaStmArithmeticOnFigures(array $files): array
{
    $name = '(?:\$\w*'.QA_STM_FIGURE_NAME.'\w*|->\s*\w*'.QA_STM_FIGURE_NAME.'\w*)(?:\s*\[[^\]]*\])*';
    $after = '/'.$name.'\s*(?:\+\+|--|[-+*\/%]=|(?<![-+*\/%])[-+*\/%](?![-+*\/%>=]))/i';
    $before = '/(?<![-+*\/%>])[-+*\/%](?![-+*\/%>=])\s*'.$name.'/i';

    $found = [];

    foreach ($files as $path => $code) {
        $blank = qaStmBlankStrings($code);

        if (preg_match($after, $blank) === 1 || preg_match($before, $blank) === 1) {
            $found[] = $path;
        }
    }

    return $found;
}

// ------------------------------------------------------------------ anti-vacuity

it('scans the files the task owns and finds each named one', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());
    $paths = array_keys($own);

    expect(count($own))->toBeGreaterThan(20)
        ->and($paths)->toContain('Statements/StatementInput.php')
        ->and($paths)->toContain('Statements/ChartTree.php')
        ->and($paths)->toContain('Statements/Figures.php')
        ->and($paths)->toContain('Journal/StatementReads.php')
        ->and($paths)->toContain('Features/GetTrialBalance/GetTrialBalanceHandler.php')
        ->and($paths)->toContain('Features/GetGeneralLedger/GetGeneralLedgerHandler.php')
        ->and($paths)->toContain('Features/GetProfitAndLoss/GetProfitAndLossHandler.php')
        ->and($paths)->toContain('Features/GetBalanceSheet/GetBalanceSheetHandler.php')
        ->and($paths)->toContain('Accounts/AccountRows.php::everyAccountUnlocked')
        ->and($paths)->toContain('Periods/PeriodRows.php::periodsTouchingUnlocked')
        ->and($paths)->toContain('Periods/PeriodRows.php::yearCoveringUnlocked');
});

it('reads a real scan set for the package-wide rules', function () {
    $files = qaStmScannedFiles();

    expect(count($files))->toBeGreaterThan(300)
        ->and(array_key_exists('packages/finance/src/Statements/ChartTree.php', $files))->toBeTrue()
        ->and(array_key_exists('packages/access/src/Registry/PermissionRegistry.php', $files))->toBeTrue()
        ->and(count(array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, 'modules/host/app/'))))->toBeGreaterThan(5);
});

// ------------------------------------------------------------------ (a) a pure read

it('(a) no code of this task writes, locks or opens a transaction', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, QA_STM_WRITE_OR_LOCK))->toBe([]);
});

it('(a) control: each planted write verb, raw write, lock clause and transaction is reported, a read is not', function () {
    $directory = qaStmFreshDirectory();

    try {
        $planted = [
            'Insert' => '$c->table("x")->insert(["a" => 1]);',
            'Update' => '$c->table("x")->update(["a" => 1]);',
            'Delete' => '$c->table("x")->delete();',
            'Upsert' => '$c->table("x")->upsert([], []);',
            'Increment' => '$c->table("x")->increment("a");',
            'Lock' => '$c->table("x")->lockForUpdate()->first();',
            'Shared' => '$c->table("x")->sharedLock()->first();',
            'Transaction' => '$c->transaction(fn () => 1);',
            'Begin' => '$c->beginTransaction();',
            'RawInsert' => '$c->statement("insert into x values (1)");',
            'RawUpdate' => '$c->statement("update x set a = 1");',
            'RawDelete' => '$c->statement("delete from x");',
            'RawLock' => '$c->select("select * from x for update");',
            'RawShare' => '$c->select("select * from x lock in share mode");',
        ];

        foreach ($planted as $name => $code) {
            file_put_contents($directory.'/'.$name.'.php', "<?php\n".$code."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n// an update of the plan is prose\n\$c->table('x')->where('a', 1)->get();\n\$c->table('x')->orderBy('a')->first();\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), QA_STM_WRITE_OR_LOCK);
        sort($found);

        $expected = array_map(static fn (string $name): string => $name.'.php', array_keys($planted));
        sort($expected);

        expect($found)->toBe($expected);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (b) who names which table

it('(b) only Journal/StatementReads.php names a journal table, and the statements and slices name no table at all', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    $journal = qaStmMatching($own, '/\bjournal_(?:entries|lines)\b/');
    $tables = qaStmMatching(
        array_filter($own, static fn (string $code, string $path): bool => $path !== 'Journal/StatementReads.php' && ! str_contains($path, '::'), ARRAY_FILTER_USE_BOTH),
        QA_STM_TABLE_CALL,
    );

    expect($journal)->toBe(['Journal/StatementReads.php'])
        ->and($tables)->toBe([]);
});

it('(b) StatementReads names no accounts or calendar table and calls no chart method', function () {
    $code = qaStmFinanceFiles()['Journal/StatementReads.php'];

    expect(preg_match('/\b(?:accounts|fiscal_years|fiscal_periods)\b/', $code))->toBe(0)
        ->and(preg_match('/->\s*accounts\s*->/', $code))->toBe(0);
});

it('(b) the three added reads name only their own tables', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, '/\bjournal_(?:entries|lines)\b/'))->not->toContain('Accounts/AccountRows.php::everyAccountUnlocked')
        ->and(preg_match('/\bfiscal_/', $own['Accounts/AccountRows.php::everyAccountUnlocked']))->toBe(0)
        ->and(preg_match('/\baccounts\b/', $own['Periods/PeriodRows.php::periodsTouchingUnlocked']))->toBe(0)
        ->and(preg_match('/\baccounts\b/', $own['Periods/PeriodRows.php::yearCoveringUnlocked']))->toBe(0);
});

it('(b) control: a journal table in Statements/, a table in a slice and a chart table in StatementReads are each reported', function () {
    $directory = qaStmFreshDirectory();

    try {
        file_put_contents($directory.'/Planted.php', "<?php\n\$c->table('journal_lines')->count();\n");
        file_put_contents($directory.'/Slice.php', "<?php\n\$c->table('x')->get();\n\$c->from('y');\n");
        file_put_contents($directory.'/Reads.php', "<?php\n\$c->table('accounts')->get();\n");
        file_put_contents($directory.'/Prose.php', "<?php\n/** journal_lines is the journal's */\n\$ok = 1;\n");

        $files = qaStmSourceFiles($directory);

        expect(qaStmMatching($files, '/\bjournal_(?:entries|lines)\b/'))->toBe(['Planted.php'])
            ->and(qaStmMatching($files, QA_STM_TABLE_CALL))->toEqualCanonicalizing(['Planted.php', 'Slice.php', 'Reads.php'])
            ->and(qaStmMatching($files, '/\b(?:accounts|fiscal_years|fiscal_periods)\b/'))->toBe(['Reads.php']);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (c) no machine arithmetic on a figure

it('(c) no float, no rounding call and no array sum, and no arithmetic operator on a figure, in this task', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, QA_STM_FLOAT, true))->toBe([])
        ->and(qaStmArithmeticOnFigures($own))->toBe([]);
});

it('(c) control: each planted spelling is reported, a method call on a decimal, prose and a string are not', function () {
    $directory = qaStmFreshDirectory();

    try {
        $planted = [
            'Round' => '$x = round($a, 2);',
            'Floor' => '$x = floor($a);',
            'Ceil' => '$x = ceil($a);',
            'Format' => '$x = number_format($a, 2);',
            'Intdiv' => '$x = intdiv($a, 2);',
            'Fdiv' => '$x = fdiv($a, 2);',
            'Sum' => '$x = array_sum($a);',
            'Cast' => '$x = (float) $a;',
            'Value' => '$x = floatval($a);',
            'Type' => 'function f(float $a) {}',
        ];

        foreach ($planted as $name => $code) {
            file_put_contents($directory.'/'.$name.'.php', "<?php\n".$code."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n/** a float goes through its string form; round() is not used */\n\$ok = is_int(\$a);\n\$s = 'round(float) and debit - credit';\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), QA_STM_FLOAT, true);
        sort($found);

        $expected = array_map(static fn (string $name): string => $name.'.php', array_keys($planted));
        sort($expected);

        expect($found)->toBe($expected);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

it('(c) control: an operator directly on a figure is reported, a method call and a count are not', function () {
    $directory = qaStmFreshDirectory();

    try {
        $planted = [
            'Minus' => '$x = $a->debit - $b->debit;',
            'Plus' => '$x = $total + $other;',
            'Times' => '$x = $closing * 2;',
            'Compound' => '$balance += $row;',
            'Before' => '$x = 1 + $net;',
            'Element' => '$x = $totals[$name] - $y;',
            'Increment' => '$difference++;',
        ];

        foreach ($planted as $name => $code) {
            file_put_contents($directory.'/'.$name.'.php', "<?php\n".$code."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n\$x = \$total->plus(\$y);\n\$x = \$a->debit->minus(\$b);\n\$n = count(\$rows) - 1;\n\$s = 'debit - credit';\n\$d = \$net->isZero() ? 1 : 2;\n\$k = \$a->closing;\n");

        $found = qaStmArithmeticOnFigures(qaStmSourceFiles($directory));
        sort($found);

        $expected = array_map(static fn (string $name): string => $name.'.php', array_keys($planted));
        sort($expected);

        expect($found)->toBe($expected);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (d) no other package's table, no audit

it('(d) this task names no other package\'s table and no audit trail', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, '/\b(?:branches|employees|customers|suppliers|audit_logs)\b|\bAuditTrail\b/'))->toBe([]);
});

it('(d) control: each planted table of another package, and the audit trail, is reported', function () {
    $directory = qaStmFreshDirectory();

    try {
        file_put_contents($directory.'/Branch.php', "<?php\n\$c->table('branches')->get();\n");
        file_put_contents($directory.'/Employee.php', "<?php\n\$c->table('employees')->get();\n");
        file_put_contents($directory.'/Audit.php', "<?php\nuse Flexipos\\Contracts\\Audit\\AuditTrail;\n");
        file_put_contents($directory.'/Clean.php', "<?php\n\$c->table('journal_lines')->get();\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), '/\b(?:branches|employees|customers|suppliers|audit_logs)\b|\bAuditTrail\b/');
        sort($found);

        expect($found)->toBe(['Audit.php', 'Branch.php', 'Employee.php']);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (e) nothing outside Finance reaches in

it('(e) no file outside packages/finance/src names the statements, their reads or a report slice', function () {
    $outside = array_filter(
        qaStmScannedFiles(),
        static fn (string $code, string $path): bool => ! str_starts_with($path, 'packages/finance/src/'),
        ARRAY_FILTER_USE_BOTH,
    );

    expect(count($outside))->toBeGreaterThan(200)
        ->and(qaStmMatching($outside, '/Flexipos\\\\Finance\\\\Statements\b|\bStatementReads\b|\bGet(?:TrialBalance|GeneralLedger|ProfitAndLoss|BalanceSheet)\b/'))->toBe([]);
});

it('(e) control: a planted reference to the statements from another package is reported', function () {
    $directory = qaStmFreshDirectory();

    try {
        file_put_contents($directory.'/Namespace.php', "<?php\nuse Flexipos\\Finance\\Statements\\Figures;\n");
        file_put_contents($directory.'/Reads.php', "<?php\n\$r = new StatementReads(\$t);\n");
        file_put_contents($directory.'/Slice.php', "<?php\nuse Flexipos\\Finance\\Features\\GetTrialBalance\\GetTrialBalance;\n");
        file_put_contents($directory.'/Clean.php', "<?php\nuse Flexipos\\Finance\\Features\\GetAccount\\GetAccount;\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), '/Flexipos\\\\Finance\\\\Statements\b|\bStatementReads\b|\bGet(?:TrialBalance|GeneralLedger|ProfitAndLoss|BalanceSheet)\b/');
        sort($found);

        expect($found)->toBe(['Namespace.php', 'Reads.php', 'Slice.php']);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (f) no generation time, no random value

it('(f) this task reads no clock, no cache and no random value, so a statement carries no generation time', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, QA_STM_NONDETERMINISM, true))->toBe([]);
});

it('(f) control: each planted clock, cache or random value is reported, a static date parser, a method named date and prose are not', function () {
    $directory = qaStmFreshDirectory();

    try {
        $planted = [
            'Now' => '$x = now();',
            'Date' => '$x = date("Y-m-d");',
            'Time' => '$x = time();',
            'Micro' => '$x = microtime(true);',
            'Carbon' => '$x = Carbon::now();',
            'Cache' => 'Cache::get("x");',
            'Random' => '$x = random_int(1, 2);',
            'Ulid' => '$x = Str::ulid();',
            'Uniq' => '$x = uniqid();',
            'Clock' => '$x = app(RunnerClock::class);',
        ];

        foreach ($planted as $name => $code) {
            file_put_contents($directory.'/'.$name.'.php', "<?php\n".$code."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n// now() and time() are prose here\n\$x = StatementInput::date(\$v, 'from');\n\$y = Input::date(\$v, 'to');\n\$z = \$this->date(\$q);\npublic static function date(mixed \$v) {}\n\$s = 'now() date()';\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), QA_STM_NONDETERMINISM, true);
        sort($found);

        $expected = array_map(static fn (string $name): string => $name.'.php', array_keys($planted));
        sort($expected);

        expect($found)->toBe($expected);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (g) no database, schema or tenant named

it('(g) this task names no database, schema or tenant (AC-60)', function () {
    $own = qaStmOwnFiles(qaStmFinanceFiles());

    expect(qaStmMatching($own, QA_STM_DATABASE_PATTERN))->toBe([]);
});

it('(g) control: each planted way of naming a database, a schema or a tenant is reported', function () {
    $directory = qaStmFreshDirectory();

    try {
        $planted = [
            'Connection' => 'DB::connection("other")->table("x");',
            'Info' => '$c->select("select * from information_schema.tables");',
            'Schema' => '$c->schema("other");',
            'Qualified' => '$c->table("other_db.journal_lines");',
            'TenantId' => '$c->where("tenant_id", 1);',
            'Tenancy' => 'Tenancy::switchTo(1);',
            'Default' => '$c->setDefaultConnection("x");',
        ];

        foreach ($planted as $name => $code) {
            file_put_contents($directory.'/'.$name.'.php', "<?php\n".$code."\n");
        }

        file_put_contents($directory.'/Clean.php', "<?php\n\$c->table('journal_lines')->get();\n");

        $found = qaStmMatching(qaStmSourceFiles($directory), QA_STM_DATABASE_PATTERN);
        sort($found);

        $expected = array_map(static fn (string $name): string => $name.'.php', array_keys($planted));
        sort($expected);

        expect($found)->toBe($expected);
    } finally {
        qaStmDeleteDirectory($directory);
    }
});

// ------------------------------------------------------------------ (h) the key comes first

/**
 * The offenders of rule (h) in one handler's code: `handle` must open with the key check, before any read of the body and
 * before the first parser call. Empty when it does. A positive order assertion by offset, never a negated multi-needle contains.
 *
 * @return list<string>
 */
function qaStmKeyFirstOffenders(string $path, string $code): array
{
    $body = qaStmMethodBody($code, 'handle');

    if ($body === null) {
        return [$path.' has no handle method'];
    }

    $open = strpos($body, '{');
    $statement = ltrim((string) substr($body, (int) $open + 1));
    $require = strpos($body, '->authorize->require(');
    $parser = strpos($body, 'StatementInput::');
    $read = strpos($body, '->body');

    $offenders = [];

    if (! str_starts_with($statement, '$this->authorize->require($query->actorId, FinancePermissions::REPORTS_VIEW);')) {
        $offenders[] = $path.' does not open with the reports key check';
    }

    if ($require === false || $parser === false || $require > $parser) {
        $offenders[] = $path.' checks the key after its first parser call';
    }

    if ($require === false || $read === false || $require > $read) {
        $offenders[] = $path.' reads the body before checking the key';
    }

    return $offenders;
}

it('(h) every handler\'s first statement is the reports key check, before the body is read or any input is parsed (AC-6)', function () {
    $files = qaStmFinanceFiles();
    $offenders = [];

    foreach (QA_STM_SLICES as $slice) {
        $path = 'Features/'.$slice.'/'.$slice.'Handler.php';

        expect(array_key_exists($path, $files))->toBeTrue($path);

        $offenders = [...$offenders, ...qaStmKeyFirstOffenders($path, $files[$path])];
    }

    expect($offenders)->toBe([]);
});

it('(h) control: a key check after an input call, after a body read, or missing is reported; one in order is not', function () {
    $good = "<?php\nclass H {\npublic function handle(\$query)\n{\n\$this->authorize->require(\$query->actorId, FinancePermissions::REPORTS_VIEW);\n\$body = \$query->body;\nStatementInput::keys(\$body, []);\n}\n}\n";
    $late = "<?php\nclass H {\npublic function handle(\$query)\n{\nStatementInput::keys(\$query->body, []);\n\$this->authorize->require(\$query->actorId, FinancePermissions::REPORTS_VIEW);\n}\n}\n";
    $body = "<?php\nclass H {\npublic function handle(\$query)\n{\n\$body = \$query->body;\n\$this->authorize->require(\$query->actorId, FinancePermissions::REPORTS_VIEW);\nStatementInput::keys(\$body, []);\n}\n}\n";
    $none = "<?php\nclass H {\npublic function handle(\$query)\n{\nStatementInput::keys(\$query->body, []);\n}\n}\n";
    $wrongKey = "<?php\nclass H {\npublic function handle(\$query)\n{\n\$this->authorize->require(\$query->actorId, FinancePermissions::JOURNAL_VIEW);\nStatementInput::keys(\$query->body, []);\n}\n}\n";

    expect(qaStmKeyFirstOffenders('good', SourceRules::codeOnly($good)))->toBe([])
        ->and(count(qaStmKeyFirstOffenders('late', SourceRules::codeOnly($late))))->toBeGreaterThan(0)
        ->and(count(qaStmKeyFirstOffenders('body', SourceRules::codeOnly($body))))->toBeGreaterThan(0)
        ->and(count(qaStmKeyFirstOffenders('none', SourceRules::codeOnly($none))))->toBeGreaterThan(0)
        ->and(count(qaStmKeyFirstOffenders('wrong', SourceRules::codeOnly($wrongKey))))->toBeGreaterThan(0);
});
