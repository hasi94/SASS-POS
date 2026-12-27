<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-048 step H1 - the payroll construction rules (AC-4, AC-5, AC-44, AC-64,
| AC-68, AC-69, AC-81, AC-90; plan section "Step H1"), written by dev
|--------------------------------------------------------------------------
|
| The shape of QaExpenseSourceRulesTest: its own helpers (prefix qaPay, nothing
| is called from another Qa file) and code only through SourceRules::codeOnly.
| **It names what it scans** (printed). Every rule is a function from a map of
| `path => code` to its offenders, so the same function runs over the real tree
| (no offender, with an anti-vacuity line naming a file it must have read) and
| over a planted source (an offender it must report): the scan is shown able to
| fail. The planted sources are held in memory, which exercises the same scan as a
| file in a temporary directory would.
*/

const QA_PAY_TABLES = ['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_assignments', 'employee_salary_components'];

const QA_PAY_WRITERS = [
    'Components/PayComponentWriter.php' => 'pay_components',
    'Structures/SalaryStructureWriter.php' => 'salary_structures',
    'Structures/StructureLineWriter.php' => 'salary_structure_components',
    'Salaries/SalaryAssignmentWriter.php' => 'employee_salary_assignments',
    'Salaries/SalaryOverrideWriter.php' => 'employee_salary_components',
];

/**
 * The only two (file, table) pairs that may insert into an append-only table (T-050 plan section 8 row 4): each
 * salary writer inserts into its own table and does nothing else. Every other file, every other verb and the
 * other append-only table stay offenders.
 */
const QA_PAY_APPEND_INSERTS = [
    'Salaries/SalaryAssignmentWriter.php' => 'employee_salary_assignments',
    'Salaries/SalaryOverrideWriter.php' => 'employee_salary_components',
];

function qaPayRoot(): string
{
    return str_replace('\\', '/', dirname(__DIR__, 4));
}

/**
 * @return array<string, string> path relative to `packages/payroll/src` => code, comments removed
 */
function qaPaySourceFiles(): array
{
    $base = qaPayRoot().'/packages/payroll/src';
    $files = [];

    foreach ((new Finder)->files()->in($base)->name('*.php') as $file) {
        $files[str_replace('\\', '/', substr($file->getRealPath(), strlen(realpath($base)) + 1))] = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
    }

    ksort($files);

    return $files;
}

/**
 * The production code outside the payroll package: other packages' source, the modules' source, the host's app and its non-payroll migrations.
 *
 * @return array<string, string>
 */
function qaPayOutsideFiles(): array
{
    $root = qaPayRoot();
    $files = [];

    foreach (['packages/*/src', 'modules/*/src', 'modules/host/app', 'modules/host/database'] as $pattern) {
        foreach (glob($root.'/'.$pattern) ?: [] as $directory) {
            if (str_contains(str_replace('\\', '/', $directory), 'packages/payroll/')) {
                continue;
            }

            foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
                $path = str_replace('\\', '/', $file->getRealPath());

                if (str_contains($path, '_2026_12_03_0048') || str_contains($path, '/2026_12_03_0048')) {
                    continue;
                }

                $files[$path] = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
            }
        }
    }

    return $files;
}

/**
 * The methods of a class: name => body text.
 *
 * @return array<string, string>
 */
function qaPayMethods(string $code): array
{
    $methods = [];
    preg_match_all('/function\s+(\w+)\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE);

    foreach ($matches[1] as [$name, $offset]) {
        $open = strpos($code, '{', (int) $offset);

        if ($open === false) {
            continue;
        }

        $depth = 0;
        $end = $open;

        for ($i = $open, $length = strlen($code); $i < $length; $i++) {
            if ($code[$i] === '{') {
                $depth++;
            } elseif ($code[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    $end = $i;

                    break;
                }
            }
        }

        $methods[$name] = substr($code, $open, $end - $open + 1);
    }

    return $methods;
}

/** Every query-builder write verb but a plain `insert`. */
const QA_PAY_OTHER_WRITE_VERBS = 'insert\w+|update\w*|upsert|delete|forceDelete|increment\w*|decrement\w*|truncate';

/**
 * Files that write through the query builder: a write verb chained after a call.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayBuilderWriters(array $files): array
{
    return array_keys(array_filter($files, static fn (string $code): bool => preg_match('/\)\s*->\s*(insert|'.QA_PAY_OTHER_WRITE_VERBS.')\s*\(/', $code) === 1
        || preg_match('/\b(insert\s+into|delete\s+from|update\s+["`]?\w+["`]?\s+set|truncate\s+table)\b/i', $code) === 1));
}

/**
 * (a) one writer class per table, and no other file writes.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayWriterOffenders(array $files): array
{
    $offenders = [];
    $writers = qaPayBuilderWriters($files);

    foreach (array_diff($writers, array_keys(QA_PAY_WRITERS)) as $path) {
        $offenders[] = $path.' writes outside the five writers';
    }

    foreach (QA_PAY_WRITERS as $path => $table) {
        $code = $files[$path] ?? '';

        foreach (array_diff(QA_PAY_TABLES, [$table]) as $other) {
            if (preg_match('/\b'.$other.'\b/', $code) === 1) {
                $offenders[] = $path.' names '.$other;
            }
        }

        if (preg_match('/[\'"]'.$table.'[\'"]/', $code) !== 1) {
            $offenders[] = $path.' does not name its own table '.$table;
        }
    }

    return $offenders;
}

/**
 * (b) no hard delete of a soft-deleted table, no write of an append-only table, the line writer called from two slices only.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayDeleteOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        $namesDeletable = preg_match('/[\'"](pay_components|salary_structures)[\'"]/', $code) === 1;

        if ($namesDeletable && preg_match('/->\s*delete\s*\(|forceDelete\s*\(|delete\s+from/i', $code) === 1) {
            $offenders[] = $path.' deletes a row of a soft-deleted table';
        }

        if (preg_match_all('/[\'"](employee_salary_assignments|employee_salary_components)[\'"]/', $code, $named) > 0) {
            $own = QA_PAY_APPEND_INSERTS[$path] ?? null;
            $otherVerb = preg_match('/->\s*('.QA_PAY_OTHER_WRITE_VERBS.')\s*\(/', $code) === 1
                || preg_match('/\b(insert\s+into|replace\s+into|delete\s+from|update\s+\S+\s+set|truncate\s+table)\b/i', $code) === 1;
            $insert = preg_match('/->\s*insert\s*\(/', $code) === 1;
            $foreign = array_diff(array_unique($named[1]), $own === null ? [] : [$own]);

            // Only the two salary writers may insert, each into its own table, and by a plain `insert` alone.
            if ($otherVerb || ($insert && ($own === null || $foreign !== []))) {
                $offenders[] = $path.' writes an append-only table';
            }
        }

        if (preg_match('/\bStructureLineWriter\b/', $code) === 1
            && ! in_array($path, ['Structures/StructureLineWriter.php', 'Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php', 'Features/CloneSalaryStructure/CloneSalaryStructureHandler.php'], true)) {
            $offenders[] = $path.' uses StructureLineWriter';
        }
    }

    return $offenders;
}

/**
 * (c) a file outside the payroll package that names one of the five tables.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayNamingOffenders(array $files): array
{
    return array_keys(array_filter($files, static fn (string $code): bool => preg_match('/\b('.implode('|', QA_PAY_TABLES).')\b/', $code) === 1));
}

/**
 * (d) a payroll file that names a table payroll must reach through a contract.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayForeignTableOffenders(array $files): array
{
    return array_keys(array_filter($files, static fn (string $code): bool => preg_match('/[\'"\s](employees|employee_profiles|attendance_\w+|leave_\w+|journal_entries|journal_lines|accounts|settings|settings_registry|audit_logs)[\'"\s(]/', $code) === 1));
}

/**
 * (e) float arithmetic, and (e2) a money column inside a SQL decision.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayFloatOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        $blanked = preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/', "''", $code) ?? $code;

        if (preg_match('/\bfloat\b|\(\s*float\s*\)|\bfloatval\s*\(|(?<![\w>:])round\s*\(|\bfloor\s*\(|\bceil\s*\(|\bnumber_format\s*\(|\bfdiv\s*\(/', $blanked) === 1) {
            $offenders[] = $path.' uses float arithmetic';
        }

        if ((str_starts_with($path, 'Calculation/') || in_array($path, ['Support/Money.php', 'Support/Percent.php'], true))
            && preg_match('/\(\s*int\s*\)|\bintval\s*\(|\bbc[a-z]+\s*\(/', $blanked) === 1) {
            $offenders[] = $path.' uses machine-integer or bcmath arithmetic';
        }

        if (preg_match('/->\s*(where|orWhere|whereIn|orderBy|having|sum|max|min|avg)\s*\(\s*[\'"][^\'"]*\b(amount|percent|basic_salary)\b/', $code) === 1) {
            $offenders[] = $path.' decides on a money column in SQL';
        }
    }

    return $offenders;
}

/**
 * (f) the calculation core is pure.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayCoreOffenders(array $files): array
{
    $offenders = [];
    $allowedImport = '/^(Brick\\\\Math\\\\|Flexipos\\\\Payroll\\\\Calculation\\\\|Flexipos\\\\Payroll\\\\Components\\\\(ComponentKind|CalculationMethod)$|Flexipos\\\\Payroll\\\\Salaries\\\\PayFrequency$|Flexipos\\\\Payroll\\\\Exceptions\\\\(PayrollRefusal|PayrollRefused)$|InvalidArgumentException$)/';

    foreach ($files as $path => $code) {
        if (! str_starts_with($path, 'Calculation/')) {
            continue;
        }

        preg_match_all('/^use\s+([^;]+);/m', $code, $uses);

        foreach ($uses[1] as $import) {
            if (preg_match($allowedImport, $import) !== 1) {
                $offenders[] = $path.' imports '.$import;
            }
        }

        if (preg_match('/\b(DB|Connection|RunnerClock|Str)::|\bconfig\s*\(|\bapp\s*\(|\bnow\s*\(|\btime\s*\(|\bdate\s*\(|\brand\w*\s*\(|\brandom_\w+\s*\(|\bstatic\s+\$|\bRunnerClock\b/', $code) === 1) {
            $offenders[] = $path.' reads state, a clock or a random source';
        }
    }

    return $offenders;
}

/**
 * (g) logging, and (l) everything AC-90 puts out of reach.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayOutOfReachOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        if (preg_match('/\bLog::|\blogger\s*\(|\berror_log\s*\(|\breport\s*\(|\bdump\s*\(|\bdd\s*\(|->\s*(info|warning|error|debug)\s*\(/', $code) === 1) {
            $offenders[] = $path.' logs';
        }

        if (preg_match('/\b(Route::|Artisan::|Schedule\b|dispatch\s*\(|ShouldQueue|event\s*\(|Outbox|NotificationSender|Storage::|Filesystem|UploadedFile|DocumentNumbers|Workflow)/', $code) === 1) {
            $offenders[] = $path.' reaches outside AC-90';
        }
    }

    return $offenders;
}

/**
 * (h) an audit record is built by an `*Audit` class, never an array literal of the handler's own.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayAuditOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        preg_match_all('/->\s*record\s*\(/', $code, $calls, PREG_OFFSET_CAPTURE);

        foreach ($calls[0] as [, $offset]) {
            $open = strpos($code, '(', (int) $offset);
            $depth = 0;
            $end = $open;

            for ($i = (int) $open, $length = strlen($code); $i < $length; $i++) {
                if ($code[$i] === '(') {
                    $depth++;
                } elseif ($code[$i] === ')') {
                    $depth--;

                    if ($depth === 0) {
                        $end = $i;

                        break;
                    }
                }
            }

            $arguments = substr($code, (int) $open, $end - (int) $open);

            if (preg_match('/\[[^\]]/', $arguments) === 1 || ! str_contains($arguments, 'Audit::')) {
                $offenders[] = $path.' passes an array literal or no *Audit result to record()';
            }
        }

        if (str_ends_with($path, 'Audit.php') && preg_match('/function\s+\w+\s*\([^)]*\$(amount|percent|basicSalary|reason|description)\b/', $code) === 1) {
            $offenders[] = $path.' has an audit method taking a figure, a reason or a description';
        }
    }

    return $offenders;
}

/**
 * (i) permission first, replay look-ups before and after the locks, locks before plain reads.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayOrderOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        if (! preg_match('#^Features/(\w+)/\1Handler\.php$#', $path, $slice)) {
            continue;
        }

        $methods = qaPayMethods($code);
        $handle = $methods['handle'] ?? '';
        $name = $slice[1];

        if (preg_match('/^\{\s*(\$actorId\s*=\s*)?\$this->authorize->require\(/', $handle) !== 1) {
            $offenders[] = $path.': the first statement of handle() is not the permission check';
        }

        $firstPlain = static function (string $body): ?string {
            return preg_match('/->(\w+Unlocked)\(/', $body, $m) === 1 ? $m[1] : null;
        };
        $first = static fn (string $body, string $needle): ?int => ($p = strpos($body, $needle)) === false ? null : $p;

        if (str_starts_with($name, 'Create') || $name === 'CloneSalaryStructure') {
            $replay = $first($handle, '->byIdUnlocked(');
            $transaction = $first($handle, '->transaction(');

            if ($replay === null || $transaction === null || $replay > $transaction) {
                $offenders[] = $path.': the replay look-up does not precede the transaction';
            }

            $inside = $methods['create'] ?? $methods['cloneInto'] ?? '';

            if ($firstPlain($inside) !== 'byIdUnlocked') {
                $offenders[] = $path.': the first plain read inside the transaction is not the replay re-check';
            }

            if ($name === 'CloneSalaryStructure') {
                $lock = $first($inside, '->byIdShared(');
                $plain = $first($inside, 'Unlocked(');

                if ($lock === null || $plain === null || $lock > $plain) {
                    $offenders[] = $path.': the source is not locked before the first plain read';
                }
            }
        } elseif ($name === 'AssignSalary' || $name === 'SetSalaryOverride') {
            $replay = $first($handle, '->byIdUnlocked(');
            $transaction = $first($handle, '->transaction(');

            if ($replay === null || $transaction === null || $replay > $transaction) {
                $offenders[] = $path.': the replay look-up does not precede the transaction';
            }

            $inside = $methods[$name === 'AssignSalary' ? 'assign' : 'setOverride'] ?? '';
            $a = $first($inside, '$this->locks->lock(');
            $b = $first($inside, $name === 'AssignSalary' ? '->byIdShared(' : '->lockSharedAscending(');
            $c = $first($inside, 'Unlocked(');

            if ($a === null || $b === null || $c === null || ! ($a < $b && $b < $c) || $firstPlain($inside) !== 'byIdUnlocked') {
                $offenders[] = $path.': the locks are not employees, then the structure or component, then the replay re-check';
            }
        } elseif (preg_match('/^(List|Get|Calculate)/', $name) === 1) {
            if (preg_match('/(\btransaction|ForUpdate|Shared|SharedAscending|->\s*lock|->\s*lockShared\w*)\s*\(/', $code) === 1) {
                $offenders[] = $path.': a read opens a transaction or takes a lock';
            }
        } elseif ($name === 'ReplaceStructureLines') {
            $body = $methods['replace'] ?? '';
            $a = $first($body, '->byIdForUpdate(');
            $b = $first($body, '->lockSharedAscending(');
            $c = $first($body, 'Unlocked(');

            if ($a === null || $b === null || $c === null || ! ($a < $b && $b < $c)) {
                $offenders[] = $path.': the locks are not structure, then components ascending, then the first plain read';
            }
        } elseif (preg_match('/^(Update|Deactivate|Reactivate|Delete)/', $name) === 1) {
            $body = $methods['update'] ?? $methods['apply'] ?? '';
            $lock = $first($body, '->byIdForUpdate(');
            $plain = $first($body, 'Unlocked(');

            if ($lock === null || $plain === null || $lock > $plain) {
                $offenders[] = $path.': a plain read precedes the row lock';
            }
        }
    }

    return $offenders;
}

/**
 * (j) every terminal read of a rows class outside a `*Unlocked` method chains a lock.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayUnlockedReadOffenders(array $files): array
{
    $offenders = [];

    foreach ($files as $path => $code) {
        if (! str_ends_with($path, 'Rows.php')) {
            continue;
        }

        foreach (qaPayMethods($code) as $method => $body) {
            if (str_ends_with($method, 'Unlocked') || $method === '__construct' || $method === 'table') {
                continue;
            }

            if (preg_match('/->\s*(first|get|count|value|exists|pluck)\s*\(/', $body) === 1 && preg_match('/lockForUpdate\s*\(|sharedLock\s*\(/', $body) !== 1) {
                $offenders[] = $path.'::'.$method.' reads without a lock and is not named *Unlocked';
            }
        }
    }

    return $offenders;
}

/**
 * (k) the failure class keeps nothing, every writer statement sits in a try, and a line row has exactly one value.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayFailureOffenders(array $files): array
{
    $offenders = [];
    $failed = $files['Support/PayrollWriteFailed.php'] ?? '';

    if (preg_match('/->\s*(getSql|getBindings|getMessage|getPrevious)\s*\(/', $failed) === 1) {
        $offenders[] = 'PayrollWriteFailed reads a statement, a binding, a message or a previous exception';
    }

    foreach (array_keys(QA_PAY_WRITERS) as $path) {
        $code = $files[$path] ?? '';
        preg_match_all('/\)\s*->\s*(insert|update|delete)\s*\(/', $code, $verbs, PREG_OFFSET_CAPTURE);

        foreach ($verbs[0] as [, $offset]) {
            $before = substr($code, 0, (int) $offset);
            $try = strrpos($before, 'try {');
            $catch = strpos($code, 'catch (QueryException', (int) $offset);
            $closed = $try === false ? 0 : preg_match_all('/\}\s*catch/', substr($before, $try));

            if ($try === false || $catch === false || $closed > 0) {
                $offenders[] = $path.' has a writer statement outside a try with a QueryException catch';
            }
        }
    }

    $line = $files['Structures/StructureLineWriter.php'] ?? '';
    $row = qaPayMethods($line)['row'] ?? '';

    if (preg_match("/'amount'\s*=>\s*\\\$mode\s*===\s*'amount'\s*\?[^,]*:\s*null/", $row) !== 1
        || preg_match("/'percent'\s*=>\s*\\\$mode\s*===\s*'percent'\s*\?[^,]*:\s*null/", $row) !== 1
        || substr_count($line, "'amount' =>") !== 1) {
        $offenders[] = 'the line writer does not build every row through one method that sets exactly one value';
    }

    $override = $files['Salaries/SalaryOverrideWriter.php'] ?? '';
    $row = qaPayMethods($override)['row'] ?? '';

    if (preg_match("/'amount'\s*=>\s*\\\$mode\s*===\s*'amount'\s*\?[^,]*:\s*null/", $row) !== 1
        || preg_match("/'percent'\s*=>\s*\\\$mode\s*===\s*'percent'\s*\?[^,]*:\s*null/", $row) !== 1
        || substr_count($override, "'amount' =>") !== 1) {
        $offenders[] = 'the override writer does not build every row through one method that sets exactly one value';
    }

    return $offenders;
}

/**
 * (m) a database, schema or tenant name in a payroll statement, outside the one connection helper.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function qaPayDatabaseNameOffenders(array $files): array
{
    return array_keys(array_filter(
        $files,
        static fn (string $code, string $path): bool => $path !== 'Support/TenantConnection.php'
            && preg_match('/\binformation_schema\b|flexipos_\w+|DB::connection|->\s*connection\s*\(\s*[\'"]|[\'"][^\'"]*\bmaster\b[^\'"]*[\'"]|[\'"]tenant[\'"]|\bSchema::/', $code) === 1,
        ARRAY_FILTER_USE_BOTH,
    ));
}

it('names what it scans: the payroll source files, and every other production tree for the table names (printed)', function () {
    $files = qaPaySourceFiles();
    $outside = qaPayOutsideFiles();

    fwrite(STDOUT, "\npayroll source files scanned: ".count($files)."\noutside production files scanned: ".count($outside)."\n");

    expect(count($files))->toBeGreaterThan(80)
        ->and($files)->toHaveKeys(['Calculation/SalaryCalculator.php', 'Components/PayComponentWriter.php', 'Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php', 'Support/PayrollWriteFailed.php'])
        ->and(count($outside))->toBeGreaterThan(500)
        ->and(array_keys($outside))->toContain(qaPayRoot().'/packages/hr/src/HrServiceProvider.php');
});

it('(a) has one writer class per table, each naming only its own (AC-4)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayWriterOffenders($files))->toBe([])
        ->and(qaPayBuilderWriters($files))->toEqualCanonicalizing(array_keys(QA_PAY_WRITERS));

    // Controls: a second writer class, and a writer naming another table.
    $planted = [...$files, 'Features/Scratch/Scratch.php' => '<?php $c->table(\'pay_components\')->where(\'id\', 1)->update([\'name\' => 2]);'];
    $other = [...$files, 'Components/PayComponentWriter.php' => $files['Components/PayComponentWriter.php'].' $x = \'salary_structures\';'];

    expect(qaPayWriterOffenders($planted))->toBe(['Features/Scratch/Scratch.php writes outside the five writers'])
        ->and(qaPayWriterOffenders($other))->toBe(['Components/PayComponentWriter.php names salary_structures']);
});

it('(b) never hard-deletes a soft-deleted table, never writes an append-only table and calls the line writer from two slices only (AC-4)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayDeleteOffenders($files))->toBe([]);

    $hard = [...$files, 'Scratch.php' => '<?php $c->table(\'pay_components\')->where(\'id\', 1)->delete();'];
    $append = [...$files, 'Scratch.php' => '<?php $c->table(\'employee_salary_assignments\')->where(\'id\', 1)->update([\'revision\' => 2]);'];
    $caller = [...$files, 'Features/Scratch/Scratch.php' => '<?php $w = new StructureLineWriter($t);'];

    expect(qaPayDeleteOffenders($hard))->toBe(['Scratch.php deletes a row of a soft-deleted table'])
        ->and(qaPayDeleteOffenders($append))->toBe(['Scratch.php writes an append-only table'])
        ->and(qaPayDeleteOffenders($caller))->toBe(['Features/Scratch/Scratch.php uses StructureLineWriter']);

    // T-050 section 8 row 4: the two salary writers may insert into their own table and nothing else (AC-4).
    expect(array_keys(QA_PAY_APPEND_INSERTS))->toBe(['Salaries/SalaryAssignmentWriter.php', 'Salaries/SalaryOverrideWriter.php'])
        ->and(array_values(QA_PAY_APPEND_INSERTS))->toBe(['employee_salary_assignments', 'employee_salary_components'])
        ->and(array_intersect_key($files, QA_PAY_APPEND_INSERTS))->toHaveCount(2);

    $updated = [...$files, 'Salaries/SalaryAssignmentWriter.php' => $files['Salaries/SalaryAssignmentWriter.php'].' $c->table(\'employee_salary_assignments\')->where(\'id\', 1)->update([\'revision\' => 2]);'];
    $crossed = [...$files, 'Salaries/SalaryAssignmentWriter.php' => $files['Salaries/SalaryAssignmentWriter.php'].' $c->table(\'employee_salary_components\')->insert([\'id\' => 1]);'];
    $handler = [...$files, 'Features/Scratch/ScratchHandler.php' => '<?php $c->table(\'employee_salary_assignments\')->insert([\'id\' => 1]);'];
    $deleted = [...$files, 'Salaries/SalaryOverrideWriter.php' => $files['Salaries/SalaryOverrideWriter.php'].' $c->table(\'employee_salary_components\')->delete();'];
    $raw = [...$files, 'Salaries/SalaryOverrideWriter.php' => $files['Salaries/SalaryOverrideWriter.php'].' $c->statement(\'update employee_salary_components set revision = 2\');'];

    expect(qaPayDeleteOffenders($updated))->toBe(['Salaries/SalaryAssignmentWriter.php writes an append-only table'])
        ->and(qaPayDeleteOffenders($crossed))->toBe(['Salaries/SalaryAssignmentWriter.php writes an append-only table'])
        ->and(qaPayDeleteOffenders($handler))->toBe(['Features/Scratch/ScratchHandler.php writes an append-only table'])
        ->and(qaPayDeleteOffenders($deleted))->toBe(['Salaries/SalaryOverrideWriter.php writes an append-only table'])
        ->and(qaPayDeleteOffenders($raw))->toBe(['Salaries/SalaryOverrideWriter.php writes an append-only table']);

    // Every other write verb is refused in an allow-listed writer too.
    foreach (['increment(\'revision\')', 'updateOrInsert([\'id\' => 1])', 'insertOrIgnore([\'id\' => 1])', 'insertGetId([\'id\' => 1])', 'insertUsing([], \'x\')', 'decrement(\'revision\')', 'truncate()'] as $verb) {
        $path = 'Salaries/SalaryAssignmentWriter.php';
        $planted = [...$files, $path => $files[$path].' $c->table(\'employee_salary_assignments\')->'.$verb.';'];

        expect(qaPayDeleteOffenders($planted))->toBe([$path.' writes an append-only table'], $verb);
    }

    $truncated = [...$files, 'Salaries/SalaryOverrideWriter.php' => $files['Salaries/SalaryOverrideWriter.php'].' $c->statement(\'truncate table employee_salary_components\');'];

    expect(qaPayDeleteOffenders($truncated))->toBe(['Salaries/SalaryOverrideWriter.php writes an append-only table']);
});

it('(c) lets nothing outside the payroll package and its migrations name one of the five tables (AC-5)', function () {
    $outside = qaPayOutsideFiles();

    expect(qaPayNamingOffenders($outside))->toBe([])
        ->and(qaPayNamingOffenders([...$outside, 'Scratch.php' => '<?php DB::table(\'salary_structures\')->get();']))->toBe(['Scratch.php']);
});

it('(d) lets no payroll file name a table it must reach through a contract (AC-5)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayForeignTableOffenders($files))->toBe([]);

    foreach (['employees', 'employee_profiles', 'attendance_days', 'leave_requests', 'journal_entries', 'journal_lines', 'accounts', 'settings', 'settings_registry', 'audit_logs'] as $table) {
        expect(qaPayForeignTableOffenders(['Scratch.php' => '<?php $c->table(\''.$table.'\')->get();']))->toBe(['Scratch.php'], $table);
    }
});

it('(e) uses no float, round, floor, ceil or number_format anywhere, no machine integer or bcmath in the core and the money classes, and no money column in a SQL decision (AC-44)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayFloatOffenders($files))->toBe([]);

    foreach (['$x = (float) $a;', '$x = floatval($a);', '$x = round($a, 2);', '$x = floor($a);', '$x = ceil($a);', '$x = number_format($a, 2);', 'function f(float $a) {}', '$x = fdiv(1, 2);'] as $planted) {
        expect(qaPayFloatOffenders(['Scratch.php' => '<?php '.$planted]))->toBe(['Scratch.php uses float arithmetic'], $planted);
    }

    expect(qaPayFloatOffenders(['Calculation/Scratch.php' => '<?php $x = (int) $a;']))->toBe(['Calculation/Scratch.php uses machine-integer or bcmath arithmetic'])
        ->and(qaPayFloatOffenders(['Support/Money.php' => '<?php $x = bcadd($a, $b);']))->toBe(['Support/Money.php uses machine-integer or bcmath arithmetic'])
        ->and(qaPayFloatOffenders(['Rows.php' => '<?php $q->where(\'amount\', \'>\', 0);']))->toBe(['Rows.php decides on a money column in SQL'])
        ->and(qaPayFloatOffenders(['Rows.php' => '<?php $q->orderBy(\'basic_salary\');']))->toBe(['Rows.php decides on a money column in SQL'])
        // A string that merely mentions a forbidden word is not code.
        ->and(qaPayFloatOffenders(['Scratch.php' => '<?php $m = \'float round(\';']))->toBe([]);
});

it('(f) keeps the calculation core to its allowed imports and free of any state, clock or random source (AC-44)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayCoreOffenders($files))->toBe([])
        ->and(array_keys(array_filter($files, static fn (string $_, string $path): bool => str_starts_with($path, 'Calculation/'), ARRAY_FILTER_USE_BOTH)))->toContain('Calculation/SalaryCalculator.php');

    expect(qaPayCoreOffenders(['Calculation/Scratch.php' => "<?php\nuse Illuminate\\Support\\Str;\nclass A {}"]))->toBe(['Calculation/Scratch.php imports Illuminate\\Support\\Str'])
        ->and(qaPayCoreOffenders(['Calculation/Scratch.php' => '<?php $t = now();']))->toBe(['Calculation/Scratch.php reads state, a clock or a random source'])
        ->and(qaPayCoreOffenders(['Calculation/Scratch.php' => '<?php $r = random_int(1, 2);']))->toBe(['Calculation/Scratch.php reads state, a clock or a random source']);
});

it('(g)(l) logs nothing and reaches for no route, command, job, event, notification, file, document number or workflow (AC-68, AC-90)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayOutOfReachOffenders($files))->toBe([]);

    foreach (['Log::info($x);', 'logger($x);', 'error_log($x);', 'report($e);', 'dump($x);', 'dd($x);', '$l->warning($x);', '$l->error($x);', '$l->debug($x);', 'Route::get();', 'Artisan::call($x);', 'dispatch($j);', 'event($e);', 'Storage::put($f);'] as $planted) {
        expect(qaPayOutOfReachOffenders(['Scratch.php' => '<?php '.$planted]))->toHaveCount(1, $planted);
    }
});

it('(h) builds every audit before and after through an *Audit class, and gives no audit method a figure, a reason or a description (AC-67)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayAuditOffenders($files))->toBe([])
        ->and(count(array_filter($files, static fn (string $code): bool => str_contains($code, '->record('))))->toBeGreaterThanOrEqual(12);

    expect(qaPayAuditOffenders(['Features/A/AHandler.php' => '<?php $this->audit->record(M, $a, self::ACTION, S, $id, null, [\'amount\' => $x]);']))->toHaveCount(1)
        ->and(qaPayAuditOffenders(['Components/ComponentAudit.php' => '<?php function created(string $code, string $percent) {}']))->toHaveCount(1)
        ->and(qaPayAuditOffenders(['Structures/StructureAudit.php' => '<?php function created(string $code, string $description) {}']))->toHaveCount(1);
});

it('(i) checks the permission first and keeps the replay look-ups and the locks in order in every handler (AC-64, AC-80, AC-81)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayOrderOffenders($files))->toBe([]);

    $create = $files['Features/CreatePayComponent/CreatePayComponentHandler.php'];

    // Control 1: a plain read before the replay re-check inside the transaction (the code look-up first).
    $swapped = str_replace(
        "        \$stored = \$this->rows->byIdUnlocked(\$draft->componentId);\n\n        if (\$stored !== null) {\n            return \$this->answer(\$stored, \$draft);\n        }\n\n        \$holder = \$this->rows->byCodeUnlocked(\$draft->code);",
        "        \$holder = \$this->rows->byCodeUnlocked(\$draft->code);\n        \$stored = \$this->rows->byIdUnlocked(\$draft->componentId);",
        $create,
    );

    expect($swapped)->not->toBe($create)
        ->and(qaPayOrderOffenders(['Features/CreatePayComponent/CreatePayComponentHandler.php' => $swapped]))->toBe(['Features/CreatePayComponent/CreatePayComponentHandler.php: the first plain read inside the transaction is not the replay re-check']);

    // Control 2: a plain read before the row lock in an update.
    $update = $files['Features/UpdatePayComponent/UpdatePayComponentHandler.php'];
    $early = str_replace("        \$this->rows->byIdForUpdate(\$id);\n\n        \$row = \$this->rows->byIdUnlocked(\$id);", "        \$row = \$this->rows->byIdUnlocked(\$id);\n        \$this->rows->byIdForUpdate(\$id);", $update);

    expect($early)->not->toBe($update)
        ->and(qaPayOrderOffenders(['Features/UpdatePayComponent/UpdatePayComponentHandler.php' => $early]))->toBe(['Features/UpdatePayComponent/UpdatePayComponentHandler.php: a plain read precedes the row lock']);

    // Control 3: the permission check is not the first statement.
    $late = str_replace('$this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);', '$z = 1; $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);', $files['Features/GetPayComponent/GetPayComponentHandler.php']);

    expect(qaPayOrderOffenders(['Features/GetPayComponent/GetPayComponentHandler.php' => $late]))->toBe(['Features/GetPayComponent/GetPayComponentHandler.php: the first statement of handle() is not the permission check']);

    // Control 4: the component locks taken before the structure lock in the replacement.
    $replace = $files['Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php'];
    $reordered = str_replace("        \$this->structures->byIdForUpdate(\$structureId);\n        \$this->components->lockSharedAscending(\$componentIds);", "        \$this->components->lockSharedAscending(\$componentIds);\n        \$this->structures->byIdForUpdate(\$structureId);", $replace);

    expect($reordered)->not->toBe($replace)
        ->and(qaPayOrderOffenders(['Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php' => $reordered]))->toBe(['Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php: the locks are not structure, then components ascending, then the first plain read']);

    // Control 5: in each salary write, the employee lock moved after a plain read.
    foreach (['AssignSalary' => '$stored = $this->rows->byIdUnlocked($draft->assignmentId);', 'SetSalaryOverride' => '$stored = $this->rows->byIdUnlocked($draft->overrideId);'] as $slice => $plain) {
        $path = "Features/{$slice}/{$slice}Handler.php";
        $lock = '$this->locks->lock($draft->employeeId, [$actorId]);';
        $at = (int) strrpos($files[$path], $plain);
        $moved = str_replace($lock, '', substr_replace($files[$path], $plain.' '.$lock, $at, strlen($plain)));

        expect($moved)->not->toBe($files[$path])
            ->and(qaPayOrderOffenders([$path => $moved]))->toBe([$path.': the locks are not employees, then the structure or component, then the replay re-check']);
    }

    // Control 6: a transaction opened by the calculation.
    $path = 'Features/CalculateSalary/CalculateSalaryHandler.php';
    $opened = str_replace('$assignment = $this->assignments->inForceUnlocked', '$this->tenant->get()->transaction(fn () => null); $assignment = $this->assignments->inForceUnlocked', $files[$path]);

    expect($opened)->not->toBe($files[$path])
        ->and(qaPayOrderOffenders([$path => $opened]))->toBe([$path.': a read opens a transaction or takes a lock']);
});

it('(j) chains a lock on every terminal read of a rows class that is not named *Unlocked', function () {
    $files = qaPaySourceFiles();

    expect(qaPayUnlockedReadOffenders($files))->toBe([])
        ->and(array_keys(array_filter($files, static fn (string $_, string $path): bool => str_ends_with($path, 'Rows.php'), ARRAY_FILTER_USE_BOTH)))->toContain('Components/PayComponentRows.php');

    $planted = $files['Components/PayComponentRows.php'];
    $planted = str_replace("->where('id', \$id)->lockForUpdate()->first()", "->where('id', \$id)->first()", $planted);

    expect(qaPayUnlockedReadOffenders(['Components/PayComponentRows.php' => $planted]))->toBe(['Components/PayComponentRows.php::byIdForUpdate reads without a lock and is not named *Unlocked']);
});

it('(k) keeps the failure class from reading a statement, a binding or a message, every writer statement in a try, and a line row to one value (AC-69)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayFailureOffenders($files))->toBe([]);

    $chained = [...$files, 'Support/PayrollWriteFailed.php' => $files['Support/PayrollWriteFailed.php'].' $m = $failure->getMessage();'];
    $bare = [...$files, 'Components/PayComponentWriter.php' => str_replace('try {', 'if (true) {', $files['Components/PayComponentWriter.php'])];
    $both = [...$files, 'Structures/StructureLineWriter.php' => str_replace("'percent' => \$mode === 'percent' ? Percent::format(\$value) : null", "'percent' => Percent::format(\$value)", $files['Structures/StructureLineWriter.php'])];

    expect(qaPayFailureOffenders($chained))->toBe(['PayrollWriteFailed reads a statement, a binding, a message or a previous exception'])
        ->and(qaPayFailureOffenders($bare))->not->toBe([])
        ->and($both['Structures/StructureLineWriter.php'])->not->toBe($files['Structures/StructureLineWriter.php'])
        ->and(qaPayFailureOffenders($both))->toBe(['the line writer does not build every row through one method that sets exactly one value']);

    // An override row that sets both value columns in one mode.
    $path = 'Salaries/SalaryOverrideWriter.php';
    $set = str_replace("\$mode === 'percent' ? Percent::format(self::present(\$value)) : null", 'Percent::format(self::present($value))', $files[$path]);

    expect($set)->not->toBe($files[$path])
        ->and(qaPayFailureOffenders([...$files, $path => $set]))->toBe(['the override writer does not build every row through one method that sets exactly one value']);
});

it('(m) names no database, schema or tenant in a payroll statement, outside the one connection helper (AC-85)', function () {
    $files = qaPaySourceFiles();

    expect(qaPayDatabaseNameOffenders($files))->toBe([])
        ->and($files)->toHaveKey('Support/TenantConnection.php');

    foreach (['$c->select(\'select * from information_schema.tables\');', '$c = DB::connection(\'tenant\');', '$c->table(\'flexipos_t8test.pay_components\');', '$c = $d->connection(\'master\');', '$s = Schema::hasTable(\'x\');'] as $planted) {
        expect(qaPayDatabaseNameOffenders(['Scratch.php' => '<?php '.$planted]))->toBe(['Scratch.php'], $planted);
    }
});

it('checks the five migrations only create tables (AC-2)', function () {
    foreach (glob(qaPayRoot().'/modules/host/database/migrations-tenant/2026_12_03_0048*.php') ?: [] as $path) {
        $code = SourceRules::codeOnly((string) file_get_contents($path));

        expect($code)->toContain('Schema::create(')
            ->and(preg_match('/Schema::table\s*\(|->\s*change\s*\(|->\s*dropColumn\s*\(|Schema::drop|->\s*insert\s*\(|DB::/', $code))->toBe(0, basename($path));
    }

    expect(count(glob(qaPayRoot().'/modules/host/database/migrations-tenant/2026_12_03_0048*.php') ?: []))->toBe(5);
});

/**
 * Every index and foreign-key name a migration source gives, default or explicit, as `name`.
 * A default name is Laravel's `<table>_<columns joined by _>_<type>` (`Blueprint::createIndexName`, unshortened).
 *
 * @return list<string>
 */
function qaPayIndexNames(string $code): array
{
    if (preg_match('/Schema::create\(\s*\'(\w+)\'/', $code, $created) !== 1) {
        return [];
    }

    preg_match_all('/->\s*(unique|index|foreign)\(\s*(\[[^\]]*\]|\'[^\']*\')\s*(?:,\s*\'([^\']*)\')?\s*\)/', $code, $matches, PREG_SET_ORDER);

    $names = [];

    foreach ($matches as $match) {
        preg_match_all('/\'([^\']*)\'/', $match[2], $columns);
        $explicit = $match[3] ?? '';

        $names[] = $explicit !== '' ? $explicit : strtolower($created[1].'_'.implode('_', $columns[1]).'_'.$match[1]);
    }

    return $names;
}

it('keeps every index and foreign-key name of the five payroll migrations within the 64-character identifier limit of MySQL and MariaDB (AC-2)', function () {
    $examined = 0;

    foreach (glob(qaPayRoot().'/modules/host/database/migrations-tenant/2026_12_03_0048*.php') ?: [] as $path) {
        foreach (qaPayIndexNames(SourceRules::codeOnly((string) file_get_contents($path))) as $name) {
            expect(strlen($name))->toBeLessThanOrEqual(64, basename($path).' '.$name.' is '.strlen($name).' characters');
            $examined++;
        }
    }

    fwrite(STDOUT, "\nindex and foreign-key names examined: {$examined}\n");

    expect($examined)->toBeGreaterThanOrEqual(20);

    // Controls: the original column lists give names that really are too long, and a short explicit name is read as given.
    $original = "<?php Schema::create('employee_salary_components', function (\$table) { \$table->unique(['employee_id', 'component_id', 'effective_from', 'revision']); \$table->index(['employee_id', 'component_id', 'effective_from']); });";
    $names = qaPayIndexNames($original);

    expect(array_map('strlen', $names))->toBe([82, 72])
        ->and(qaPayIndexNames("<?php Schema::create('employee_salary_assignments', function (\$table) { \$table->unique(['employee_id', 'effective_from', 'revision']); });"))->toBe(['employee_salary_assignments_employee_id_effective_from_revision_unique'])
        ->and(qaPayIndexNames("<?php Schema::create('t', function (\$table) { \$table->unique(['a', 'b'], 'short_name'); });"))->toBe(['short_name']);
});
