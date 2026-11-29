<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-041 plan step 21 - the attendance source rules (AC-5 construction, AC-6
| construction, AC-12 scan, Ruling 4's lock rule), written by dev,
| qa-accountable
|--------------------------------------------------------------------------
|
| Reads code only: the words these rules name appear in attendance's
| docblocks on purpose, so a scan over raw text would report the documentation
| of a rule as a violation of it. Numbers and strings are read from the token
| stream, never from text.
|
| WHAT EACH RULE COVERS (named for what it scans)
|
|  Authorization and locks (`packages/hr/src/Attendance`)
|   A1  every handler under `Features` reaches for `$this->authorize` before any
|       other collaborator or method of its own: authorization is the first
|       thing it does (T-032 D-24);
|   L1  every class that opens a transaction and writes an employee's
|       attendance opens it by **locking the employee row first**
|       (`lockStandingOf(`, or the one helper `EmployeeLocks` whose body calls
|       it): no data-access call (a `*Rows` gateway, the recalculator, the
|       rebuilder, the reactor, the shift resolver) runs before the lock, inside
|       the transaction, **with private methods read in place** so a lock
|       hidden in a helper counts and a read hidden in one is seen. The only
|       thing before the transaction is **one** plain `*Unlocked` discovery
|       read (a row's employee never changes, so the lock can be taken first)
|       and the pure `context()` factory; nothing else reads a table first;
|   L2  `EmployeeLocks` sorts ids ascending before it takes the first lock, in
|       both of its methods (the order that keeps two writers from forming a
|       cycle);
|   L3  no handler issues a terminal read of its own (`->first(`, `->get(`,
|       `->count(` ...) or names a table or `DB::`: it reads through a gateway.
|       **Exempt by property:** a class that locks nothing is exempt only when
|       it writes through `ShiftRows` alone (a shift row has no employee key);
|       the scope proof pins the exempt set so a drift is loud.
|
|  Construction
|   N1  no numeric literal other than 0 and 1 in `Features` (AC-12): every
|       bound has a name in `AttendanceLimits`. A number that is the value of a
|       named constant is the name and is exempt by property (a list's cursor
|       holds two parts, and says so once); every other place is reported;
|   T1  no table name `employees`, `branches`, `terminals`, `settings` or
|       `settings_registry` as a string in attendance: those are read through
|       published contracts (AC-6);
|   T2  no attendance table name in the `src` of any other package (AC-6);
|   P1  the two append-only tables are named in exactly one file,
|       `Rows/PunchRows.php`, and it has no `update`, `delete`, `upsert`,
|       `truncate`, `increment` or `decrement` (AC-5);
|   C1  no `date()`, `time()`, `now()`, `strtotime()` ... function, no
|       `date_default_timezone_get()` and no `new DateTime(` without an explicit
|       zone (or an `@` timestamp) in attendance: time comes from the injected
|       clock and every conversion names its zone (AC-34, AC-75);
|   B1  the contracts attendance publishes (`Hr`, `Organization`, and the
|       employee standing pair of `Access`) import nothing but contracts and
|       call no facade or helper.
|
| Every rule is a function of a source directory, so each control runs the
| same function over a planted file in a fresh temporary directory: a rule that
| has only ever seen the real tree is not known to see a violation. The scope
| checks assert that the real tree holds what each rule looks for, so a rename
| fails loudly instead of emptying a rule. Every helper is prefixed `qaHrAtt`,
| so no other scan file's helper can be called by accident.
|
| Honest limit: a rule over text is not the run-time lock. The engine test
| (`HrAttendanceEngineTest`) is the run-time proof, and is skipped under
| ENGINE_HOLD.
*/

/** The seven tables attendance adds. */
const QA_HR_ATT_TABLES = ['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'];

/** The two tables nothing may update or delete from. */
const QA_HR_ATT_APPEND_ONLY = ['attendance_records', 'attendance_record_voids'];

/** The tables other modules own, which attendance reads only through a published contract. */
const QA_HR_ATT_FOREIGN = ['employees', 'branches', 'terminals', 'settings', 'settings_registry'];

/** The terminal reads: the call that actually executes a select. */
const QA_HR_ATT_TERMINAL_READS = ['first', 'get', 'value', 'pluck', 'count', 'exists', 'doesntExist', 'sum', 'max', 'min', 'avg', 'find', 'sole', 'cursor'];

/** What a transaction body must not touch before it has locked: a gateway or a service that reads a table. */
const QA_HR_ATT_DATA_TYPES = '/(?:Rows|DayRecalculator|DayRebuilder|OvertimeReactor|ShiftResolver)\z/';

/**
 * The pre-transaction calls on a data collaborator that are not a read, **by the collaborator's type and the method**:
 * the factory of the per-operation memory, a delegate judged on its own, and the punch gateway's row-to-value mappers
 * (they touch no table: they turn a row already read into a punch, a date or an instant, which the replay answer of a
 * clock event does before its transaction). A method of the same name on any other type is a read like any other.
 */
const QA_HR_ATT_PURE_CALLS = [
    'DayRecalculator' => ['context'],
    'DayRebuilder' => ['rebuild'],
    'PunchRows' => ['punchOf', 'dateOf', 'instantOf', 'rankOf', 'effectivePunches'],
];

/** The types whose lock methods count as taking the employee lock: the helper, and the contract it wraps. */
const QA_HR_ATT_LOCK_TYPES = ['EmployeeLocks', 'EmployeeStandings'];

/** The tables a class that locks nothing may touch and still be exempt (by property): the shift row and what counts it. */
const QA_HR_ATT_SHIFT_ONLY = ['ShiftRows', 'AssignmentRows', 'DayRows'];

function qaHrAttRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaHrAttRealPath(string $relative): string
{
    $real = realpath(qaHrAttRoot().'/'.$relative);

    if ($real === false) {
        throw new \RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not empty it.");
    }

    return $real;
}

function qaHrAttTempDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_hr_att_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaHrAttDeleteDirectory(string $directory): void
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
 * Plant files in a fresh directory, run a rule over it, and clean up.
 *
 * @param  array<string, string>  $files  relative path => source
 * @param  callable(string): list<string>  $rule
 * @return list<string>
 */
function qaHrAttPlanted(array $files, callable $rule): array
{
    $directory = qaHrAttTempDirectory();

    try {
        foreach ($files as $relative => $source) {
            $path = $directory.'/'.$relative;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $source);
        }

        return $rule($directory);
    } finally {
        qaHrAttDeleteDirectory($directory);
    }
}

/**
 * Every PHP file under a directory, by path relative to it (forward slashes): the raw source.
 *
 * @return array<string, string>
 */
function qaHrAttSources(string $directory): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        $files[str_replace('\\', '/', $file->getRelativePathname())] = (string) file_get_contents($file->getRealPath());
    }

    ksort($files);

    return $files;
}

/**
 * The same files, code only: comments removed, strings kept.
 *
 * @return array<string, string>
 */
function qaHrAttCode(string $directory): array
{
    return array_map(SourceRules::codeOnly(...), qaHrAttSources($directory));
}

/**
 * The text between a method's braces, by name, for every method of a file (brace matching over tokens, so a
 * brace inside a string does not count).
 *
 * @return array<string, string>
 */
function qaHrAttMethods(string $code): array
{
    $tokens = token_get_all($code);
    $methods = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }

        $name = null;

        for ($j = $i + 1; $j < $count; $j++) {
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                $name = $tokens[$j][1];

                break;
            }

            if ($tokens[$j] === '(') {
                break;
            }
        }

        if ($name === null) {
            continue;
        }

        // The body opens at the first `{` at paren depth zero; a `;` first means no body.
        $depth = 0;
        $open = null;

        for ($j = $i + 1; $j < $count; $j++) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];

            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
            } elseif ($depth === 0 && $text === '{') {
                $open = $j;

                break;
            } elseif ($depth === 0 && $text === ';') {
                break;
            }
        }

        if ($open === null) {
            continue;
        }

        $braces = 0;
        $body = '';

        for ($j = $open; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;

            if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $braces++;
            } elseif ($text === '}') {
                $braces--;
            }

            if ($braces === 0) {
                break;
            }

            if ($j > $open) {
                $body .= $text;
            }
        }

        $methods[$name] = $body;
    }

    return $methods;
}

/**
 * The text of the first closure after a position, between its braces.
 */
function qaHrAttClosureAfter(string $text, int $offset): string
{
    if (preg_match('/\bfunction\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?(?::\s*\w+\s*)?\{/', $text, $found, PREG_OFFSET_CAPTURE, $offset) !== 1) {
        return '';
    }

    $open = $found[0][1] + strlen($found[0][0]) - 1;
    $depth = 0;
    $length = strlen($text);

    for ($i = $open; $i < $length; $i++) {
        if ($text[$i] === '{') {
            $depth++;
        } elseif ($text[$i] === '}') {
            $depth--;

            if ($depth === 0) {
                return substr($text, $open + 1, $i - $open - 1);
            }
        }
    }

    return substr($text, $open + 1);
}

/**
 * A body with the private methods it calls read in place, so a lock hidden in a helper counts and so does a read.
 *
 * @param  array<string, string>  $methods
 */
function qaHrAttExpand(string $text, array $methods, int $depth = 4): string
{
    if ($depth === 0) {
        return $text;
    }

    return (string) preg_replace_callback('/\$this->(\w+)\s*\(/', static function (array $call) use ($methods, $depth): string {
        $body = $methods[$call[1]] ?? null;

        return $body === null ? $call[0] : $call[0].' /* in place */ '.qaHrAttExpand($body, $methods, $depth - 1).' /* end */ ';
    }, $text);
}

/**
 * The constructor's collaborators: property name => type, from `private readonly Type $name`.
 *
 * @return array<string, string>
 */
function qaHrAttCollaborators(string $code): array
{
    preg_match_all('/private\s+readonly\s+\\\\?([\w\\\\]+)\s+\$(\w+)/', $code, $found, PREG_SET_ORDER);

    $collaborators = [];

    foreach ($found as $match) {
        $collaborators[$match[2]] = substr((string) strrchr('\\'.$match[1], '\\'), 1);
    }

    return $collaborators;
}

/**
 * A1: a handler's first collaborator is `authorize`.
 *
 * @return list<string>
 */
function qaHrAttAuthorizeFirst(string $directory): array
{
    $found = [];

    foreach (qaHrAttCode($directory) as $relative => $code) {
        if (preg_match('#(?:\A|/)\w+Handler\.php\z#', $relative) !== 1) {
            continue;
        }

        $body = qaHrAttMethods($code)['handle'] ?? null;

        if ($body === null) {
            $found[] = "{$relative} has no handle()";

            continue;
        }

        if (preg_match('/\$this->(\w+)/', $body, $first) !== 1 || $first[1] !== 'authorize') {
            $found[] = "{$relative} reaches for [".($first[1] ?? 'nothing').'] before it authorizes';

            continue;
        }

        if (preg_match('/\$this->authorize->(?:require|requireAt)\s*\(/', $body) !== 1) {
            $found[] = "{$relative} never asks for a permission";
        }
    }

    return $found;
}

/**
 * The collaborator types of a transaction-opening class, and whether it is exempt from the employee lock by property:
 * it locks nothing and writes through the shift gateway alone.
 *
 * @param  array<string, string>  $collaborators
 */
function qaHrAttIsShiftOnly(array $collaborators): bool
{
    $types = array_values($collaborators);
    $locksAnything = array_intersect($types, ['EmployeeStandings', 'EmployeeLocks', 'DayRebuilder', 'DayRecalculator', 'PunchRows', 'CorrectionRows', 'OvertimeReactor', 'OvertimeRows']) !== [];
    $data = array_values(array_filter($types, static fn (string $type): bool => preg_match(QA_HR_ATT_DATA_TYPES, $type) === 1));

    return ! $locksAnything && in_array('ShiftRows', $data, true) && array_diff($data, QA_HR_ATT_SHIFT_ONLY) === [];
}

/**
 * Every class that opens a transaction: relative path => its code.
 *
 * @return array<string, string>
 */
function qaHrAttTransactionOpeners(string $directory): array
{
    return array_filter(qaHrAttCode($directory), static fn (string $code): bool => str_contains($code, '->transaction('));
}

/**
 * L1: a transaction that writes an employee's attendance locks the employee first.
 *
 * @return list<string>
 */
function qaHrAttLockFirst(string $directory): array
{
    $found = [];

    foreach (qaHrAttTransactionOpeners($directory) as $relative => $code) {
        $collaborators = qaHrAttCollaborators($code);

        if (qaHrAttIsShiftOnly($collaborators)) {
            continue;
        }

        $data = array_keys(array_filter($collaborators, static fn (string $type): bool => preg_match(QA_HR_ATT_DATA_TYPES, $type) === 1));
        $dataPattern = '/\$this->('.implode('|', array_map('preg_quote', $data === [] ? ['__none__'] : $data)).')->(\w+)\s*\(/';
        // Only a property typed as the employee-lock helper or the standings contract can take the lock: a `lock(` on a gateway is no lock.
        $lockers = array_keys(array_filter($collaborators, static fn (string $type): bool => in_array($type, QA_HR_ATT_LOCK_TYPES, true)));
        $lockPattern = '/\$this->(?:'.implode('|', array_map('preg_quote', $lockers === [] ? ['__none__'] : $lockers)).')->(?:lockStandingOf|lock|lockEach)\s*\(/';
        $methods = qaHrAttMethods($code);

        foreach ($methods as $name => $body) {
            $at = strpos($body, '->transaction(');

            if ($at === false) {
                continue;
            }

            // Before the transaction: one plain discovery read, and the pure helpers. The private methods it calls are read in
            // place, as inside the transaction, so a second read hidden in a helper is counted.
            $before = qaHrAttExpand(substr($body, 0, $at), $methods);
            $reads = [];

            if (preg_match_all($dataPattern, $before, $calls, PREG_SET_ORDER) > 0) {
                foreach ($calls as $call) {
                    if (! in_array($call[2], QA_HR_ATT_PURE_CALLS[$collaborators[$call[1]] ?? ''] ?? [], true)) {
                        $reads[] = $call[2];
                    }
                }
            }

            foreach ($reads as $method) {
                if (! str_ends_with($method, 'Unlocked')) {
                    $found[] = "{$relative}::{$name} calls [{$method}] before its transaction, and it is no plain discovery read";
                }
            }

            if (count($reads) > 1) {
                $found[] = "{$relative}::{$name} reads more than once before its transaction: [".implode(', ', $reads).']';
            }

            // Inside: a lock, then data.
            $inside = qaHrAttExpand(qaHrAttClosureAfter($body, $at), $methods);

            if (preg_match($lockPattern, $inside, $lock, PREG_OFFSET_CAPTURE) !== 1) {
                $found[] = "{$relative}::{$name} opens a transaction that never locks an employee";

                continue;
            }

            if (preg_match($dataPattern, $inside, $read, PREG_OFFSET_CAPTURE) === 1 && $read[0][1] < $lock[0][1]) {
                $found[] = "{$relative}::{$name} reads through [{$read[2][0]}] before it locks an employee";
            }
        }
    }

    return $found;
}

/**
 * L2: the employee lock helper sorts ascending before its first lock, in both methods.
 *
 * @return list<string>
 */
function qaHrAttLockOrder(string $directory): array
{
    $code = qaHrAttCode($directory)['Support/EmployeeLocks.php'] ?? null;

    if ($code === null) {
        return ['Support/EmployeeLocks.php is missing'];
    }

    $found = [];

    foreach (['lock', 'lockEach'] as $name) {
        $body = qaHrAttMethods($code)[$name] ?? '';
        $sort = strpos($body, 'sort(');
        $lock = strpos($body, 'lockStandingOf(');

        if ($lock === false) {
            $found[] = "EmployeeLocks::{$name} takes no lock";
        } elseif ($sort === false || $sort > $lock || ! str_contains($body, 'SORT_STRING')) {
            $found[] = "EmployeeLocks::{$name} does not sort ascending before its first lock";
        }
    }

    return $found;
}

/**
 * L3: no terminal read, no table and no `DB::` in a slice.
 *
 * @return list<string>
 */
function qaHrAttNoReadsOfTheirOwn(string $directory): array
{
    $found = [];

    foreach (qaHrAttCode($directory) as $relative => $code) {
        $terminal = '/(?<!tenant)(?<!config)->\s*(?:'.implode('|', QA_HR_ATT_TERMINAL_READS).')\s*\(/';

        if (preg_match($terminal, $code) === 1 || preg_match('/->\s*table\s*\(|\bDB::/', $code) === 1) {
            $found[] = $relative;
        }
    }

    return $found;
}

/**
 * N1: a numeric literal other than 0 and 1, read from the token stream.
 *
 * **A literal that is the value of a named constant is the name, not a hidden
 * number**, so it is exempt by property (a `const NAME = 2;` declaration); every
 * other place a number can be written is reported. `$includeConstants` reads the
 * declarations too: the scope proof uses it to show the rule can see numbers.
 *
 * @return list<string>
 */
function qaHrAttLiterals(string $directory, bool $includeConstants = false): array
{
    $found = [];

    foreach (qaHrAttSources($directory) as $relative => $source) {
        $declaring = false;

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONST) {
                $declaring = true;
            } elseif ($token === ';') {
                $declaring = false;
            }

            if (! is_array($token) || ! in_array($token[0], [T_LNUMBER, T_DNUMBER], true) || ($declaring && ! $includeConstants)) {
                continue;
            }

            $value = $token[0] === T_LNUMBER ? intval($token[1], 0) : (float) $token[1];

            if ($value != 0 && $value != 1) {
                $found[] = "{$relative}:{$token[2]} the literal [{$token[1]}]";
            }
        }
    }

    return $found;
}

/**
 * The places a source names one of these tables **as a table**: a string handed to a query or schema call
 * (`->table('x')`, `->from('x as y')`, `join('x', ...)`, `Schema::create('x')`), or a table in SQL context inside
 * a string (`from x`, `join x`, `into x`, `update x`).
 *
 * A bare string that happens to be the name (a permission group `shifts`, an array key `employees`) is prose, not a
 * table, and is not reported: the rule reads how a string is used, not what it spells.
 *
 * @param  list<string>  $tables
 * @return list<string> the table names found, with their line
 */
function qaHrAttTableStrings(string $source, array $tables): array
{
    $found = [];
    $alternation = implode('|', array_map('preg_quote', $tables));
    $callers = ['table', 'from', 'join', 'leftJoin', 'rightJoin', 'crossJoin', 'joinSub', 'hasTable', 'hasColumn', 'hasColumns', 'create', 'drop', 'dropIfExists', 'rename', 'table', 'getColumns', 'getColumnListing', 'getForeignKeys', 'getIndexes'];
    $significant = [];

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $text = trim($token[1], '\'"');

            // A name handed to a query or schema call.
            $afterCall = $token[0] === T_CONSTANT_ENCAPSED_STRING
                && count($significant) >= 2
                && $significant[count($significant) - 1] === '('
                && is_array($significant[count($significant) - 2])
                && $significant[count($significant) - 2][0] === T_STRING
                && in_array($significant[count($significant) - 2][1], $callers, true);

            $match = [];

            if (($afterCall && preg_match('/\A(?:'.$alternation.')(?:\s+as\s+\w+)?\z/i', $text, $match) === 1)
                || preg_match('/\b(?:from|join|into|update|table)\s*\(?\s*[\'"`]?(?:'.$alternation.')\b/i', $text, $match) === 1) {
                $found[] = ($match[0] ?? '').' (line '.$token[2].')';
            }
        }

        $significant[] = $token;
    }

    return $found;
}

/**
 * T1: attendance names no table of another module.
 *
 * @return list<string>
 */
function qaHrAttForeignTables(string $directory): array
{
    $found = [];

    foreach (qaHrAttSources($directory) as $relative => $source) {
        foreach (qaHrAttTableStrings($source, QA_HR_ATT_FOREIGN) as $hit) {
            $found[] = "{$relative} names the table {$hit}";
        }
    }

    return $found;
}

/**
 * T2: no package other than HR names an attendance table.
 *
 * @param  list<string>  $packageSources  the `src` directories of the packages that are not HR
 * @return list<string>
 */
function qaHrAttNamedElsewhere(array $packageSources): array
{
    $found = [];

    foreach ($packageSources as $directory) {
        foreach (qaHrAttSources($directory) as $relative => $source) {
            foreach (qaHrAttTableStrings($source, QA_HR_ATT_TABLES) as $hit) {
                $found[] = basename(dirname($directory)).'/'.$relative." names the table {$hit}";
            }
        }
    }

    return $found;
}

/**
 * P1: the punch and void tables are named in one file, which cannot change a row.
 *
 * @return list<string>
 */
function qaHrAttAppendOnly(string $directory): array
{
    $found = [];

    foreach (qaHrAttSources($directory) as $relative => $source) {
        $names = qaHrAttTableStrings($source, QA_HR_ATT_APPEND_ONLY);

        if ($names !== [] && $relative !== 'Rows/PunchRows.php') {
            $found[] = "{$relative} names an append-only table: {$names[0]}";
        }
    }

    $punches = qaHrAttCode($directory)['Rows/PunchRows.php'] ?? null;

    if ($punches === null) {
        return [...$found, 'Rows/PunchRows.php is missing'];
    }

    if (preg_match('/->\s*(?:update|delete|upsert|truncate|increment|decrement|forceDelete|updateOrInsert|insertUsing)\s*\(/i', $punches, $match) === 1) {
        $found[] = "Rows/PunchRows.php calls {$match[0]}";
    }

    return $found;
}

/**
 * C1: no clock of its own and no zone left to the server.
 *
 * @return list<string>
 */
function qaHrAttTime(string $directory): array
{
    $found = [];

    foreach (qaHrAttCode($directory) as $relative => $code) {
        if (preg_match('/(?<!function )(?<![\w>:$])(?:date|time|now|today|strtotime|mktime|gmdate|gmmktime|microtime|hrtime|usleep|sleep|date_default_timezone_get|date_default_timezone_set)\s*\(/', $code, $match) === 1) {
            $found[] = "{$relative} calls {$match[0]}";
        }

        if (preg_match('/\bCarbon(?:Immutable)?::/', $code, $match) === 1) {
            $found[] = "{$relative} uses {$match[0]}";
        }

        if (preg_match_all('/new\s+\\\\?DateTime(?:Immutable)?\s*\(/', $code, $constructors, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($constructors[0] as [$text, $offset]) {
                $open = (int) $offset + strlen($text);
                $depth = 1;
                $arguments = '';

                for ($i = $open; $i < strlen($code) && $depth > 0; $i++) {
                    $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);

                    if ($depth > 0) {
                        $arguments .= $code[$i];
                    }
                }

                // An `@` timestamp is UTC by its form; anything else must name a zone.
                if (! str_starts_with(ltrim($arguments), "'@'") && ! str_contains($arguments, 'DateTimeZone') && ! str_contains($arguments, '$utc')) {
                    $found[] = "{$relative} builds a date with no zone: new DateTime({$arguments})";
                }
            }
        }
    }

    return $found;
}

/**
 * B1: the contracts import nothing but contracts and call no facade or helper.
 *
 * @param  list<string>  $files  relative paths to look at, or every file when empty
 * @return list<string>
 */
function qaHrAttContractsPure(string $directory, array $files = []): array
{
    $found = [];

    foreach (qaHrAttCode($directory) as $relative => $code) {
        if ($files !== [] && ! in_array($relative, $files, true)) {
            continue;
        }

        if (preg_match_all('/^use\s+([^;]+);/m', $code, $uses) > 0) {
            foreach ($uses[1] as $imported) {
                // A contract may name the language's own exceptions and interfaces (no namespace separator), nothing else.
                if (! str_starts_with(trim($imported), 'Flexipos\\Contracts\\') && str_contains(trim($imported), '\\')) {
                    $found[] = "{$relative} imports [".trim($imported).']';
                }
            }
        }

        if (preg_match('/\b(?:DB|Cache|Log|Config|Storage|Http|Route|Auth|Event)::|\b(?:app|config|env|now|request|resolve|dispatch|event)\s*\(/', $code, $match) === 1) {
            $found[] = "{$relative} calls [{$match[0]}]";
        }
    }

    return $found;
}

// ---- the real tree: every rule reports nothing, over a tree it provably looked at ----

it('looks at the files each rule is about (the scope proof)', function () {
    $attendance = qaHrAttRealPath('packages/hr/src/Attendance');
    $features = qaHrAttRealPath('packages/hr/src/Attendance/Features');

    $handlers = array_keys(array_filter(qaHrAttCode($features), static fn (string $code, string $relative): bool => str_ends_with($relative, 'Handler.php'), ARRAY_FILTER_USE_BOTH));
    $openers = qaHrAttTransactionOpeners($attendance);
    $exempt = [];
    $locking = [];

    foreach ($openers as $relative => $code) {
        if (qaHrAttIsShiftOnly(qaHrAttCollaborators($code))) {
            $exempt[] = basename($relative, '.php');
        } else {
            $locking[] = basename($relative, '.php');
        }
    }

    sort($exempt);
    sort($locking);

    fwrite(STDOUT, "\nhandlers: ".count($handlers)."\ntransaction openers that lock the employee first: ".implode(', ', $locking)."\nexempt by property (a shift row has no employee): ".implode(', ', $exempt)."\n");

    expect(count($handlers))->toBe(29)
        // The exemption is by property, and its result is pinned so a new unlocked writer is loud, not quietly exempt.
        ->and($exempt)->toBe(['CreateShiftHandler', 'DeactivateShiftHandler', 'DeleteShiftHandler', 'ReactivateShiftHandler', 'UpdateShiftHandler'])
        ->and($locking)->toContain('RecordClockEventHandler', 'RequestCorrectionHandler', 'ApproveCorrectionHandler', 'RejectCorrectionHandler', 'CancelCorrectionHandler', 'ApproveOvertimeHandler', 'RejectOvertimeHandler', 'AssignShiftHandler', 'EndShiftAssignmentHandler', 'DeleteShiftAssignmentHandler', 'DayRebuilder', 'DatabasePayrollAttendance');

    // Each rule has something to judge.
    expect(count(qaHrAttCode($attendance)))->toBeGreaterThan(100)
        ->and(qaHrAttSources(qaHrAttRealPath('packages/hr/src/Attendance/Rows')))->toHaveKey('PunchRows.php')
        ->and(qaHrAttSources(qaHrAttRealPath('packages/hr/src/Attendance/Support')))->toHaveKey('EmployeeLocks.php')
        ->and(qaHrAttSources(qaHrAttRealPath('packages/contracts/src/Hr')))->toHaveKey('PayrollAttendance.php')
        ->and(qaHrAttSources(qaHrAttRealPath('packages/contracts/src/Organization')))->toHaveKey('BranchTimezones.php')
        ->and(qaHrAttSources(qaHrAttRealPath('packages/contracts/src/Access')))->toHaveKey('EmployeeStandings.php');

    // The numbers rule reads real tokens: the constants file has them, and the features hold only named constants (listed).
    $named = qaHrAttLiterals($features, true);

    fwrite(STDOUT, 'numbers named as constants in the features: '.count($named)."\n");

    expect(qaHrAttLiterals(qaHrAttRealPath('packages/hr/src/Attendance/Support'), true))->not->toBe([])
        ->and(count($named))->toBeGreaterThan(5)
        ->and(qaHrAttLiterals($features))->toBe([]);

    // The handle() splitter found the methods it is asked about.
    expect(array_keys(qaHrAttMethods(qaHrAttCode(qaHrAttRealPath('packages/hr/src/Attendance/Features/RecordClockEvent'))['RecordClockEventHandler.php'])))->toContain('handle', 'write', 'lockEmployees');
});

it('has every handler authorize before it reaches for anything else (A1)', function () {
    expect(qaHrAttAuthorizeFirst(qaHrAttRealPath('packages/hr/src/Attendance/Features')))->toBe([]);
});

it('opens every employee-keyed transaction by locking the employee row first, with at most one plain discovery read before it (L1)', function () {
    expect(qaHrAttLockFirst(qaHrAttRealPath('packages/hr/src/Attendance')))->toBe([]);
});

it('sorts the employee ids ascending before the first lock (L2)', function () {
    expect(qaHrAttLockOrder(qaHrAttRealPath('packages/hr/src/Attendance')))->toBe([]);
});

it('gives no slice a terminal read, a table or DB:: of its own (L3)', function () {
    expect(qaHrAttNoReadsOfTheirOwn(qaHrAttRealPath('packages/hr/src/Attendance/Features')))->toBe([]);
});

it('keeps every number out of the features: no literal but 0 and 1 (N1, AC-12)', function () {
    expect(qaHrAttLiterals(qaHrAttRealPath('packages/hr/src/Attendance/Features')))->toBe([]);
});

it('names no table of another module in attendance, and no attendance table outside HR (T1, T2, AC-6)', function () {
    $others = [];

    foreach (glob(qaHrAttRoot().'/packages/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        if (basename(dirname($source)) !== 'hr') {
            $others[] = $source;
        }
    }

    fwrite(STDOUT, "\npackages scanned for an attendance table: ".count($others)."\n");

    expect(count($others))->toBeGreaterThan(5)
        ->and(qaHrAttForeignTables(qaHrAttRealPath('packages/hr/src/Attendance')))->toBe([])
        ->and(qaHrAttNamedElsewhere($others))->toBe([]);
});

it('names the punch and void tables in one file and changes no row of either (P1, AC-5)', function () {
    expect(qaHrAttAppendOnly(qaHrAttRealPath('packages/hr/src/Attendance')))->toBe([]);
});

it('takes the time from the injected clock and names every zone (C1, AC-34, AC-75)', function () {
    expect(qaHrAttTime(qaHrAttRealPath('packages/hr/src/Attendance')))->toBe([]);
});

it('leaves the contracts attendance publishes pure (B1)', function () {
    expect(qaHrAttContractsPure(qaHrAttRealPath('packages/contracts/src/Hr')))->toBe([])
        ->and(qaHrAttContractsPure(qaHrAttRealPath('packages/contracts/src/Organization')))->toBe([])
        ->and(qaHrAttContractsPure(qaHrAttRealPath('packages/contracts/src/Access'), ['EmployeeStanding.php', 'EmployeeStandings.php']))->toBe([]);
});

// ---- the controls: each rule is shown a violation, and a clean file ----

/**
 * A handler with a body the control supplies.
 */
function qaHrAttHandler(string $body, string $members = '', string $constructor = 'private readonly Authorize $authorize'): string
{
    return "<?php\nnamespace X;\nfinal class ScratchHandler\n{\n    public function __construct({$constructor}) {}\n\n    public function handle(ScratchCommand \$command): void\n    {\n{$body}\n    }\n{$members}}\n";
}

it('reports a handler that reads before it authorizes, and passes one that authorizes first (A1)', function () {
    $late = qaHrAttHandler("        \$row = \$this->rows->byIdUnlocked('x');\n        \$this->authorize->require(\$command->actorId, 'k');");
    $first = qaHrAttHandler("        \$this->authorize->require(\$command->actorId, 'k');\n        \$row = \$this->rows->byIdUnlocked('x');");
    $none = qaHrAttHandler('        $row = 1;');
    $own = qaHrAttHandler("        \$this->check();\n        \$this->authorize->require(\$command->actorId, 'k');", "    private function check(): void {}\n");

    expect(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $late], qaHrAttAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [rows] before it authorizes'])
        ->and(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $first], qaHrAttAuthorizeFirst(...)))->toBe([])
        ->and(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $none], qaHrAttAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [nothing] before it authorizes'])
        ->and(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $own], qaHrAttAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [check] before it authorizes']);
});

/**
 * A class that opens a transaction, with a closure body, a method set and a constructor the control supplies.
 */
function qaHrAttTransactional(string $closure, string $members = '', string $before = ''): string
{
    $constructor = 'private readonly PunchRows $punches, private readonly EmployeeStandings $employees, private readonly TenantConnection $tenant';

    return qaHrAttHandler(
        "{$before}\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$closure}\n        }, 2);",
        $members,
        $constructor,
    );
}

it('reports a transaction that reads before it locks, never locks, or hides a read in a helper; and passes a lock first, also in a helper (L1)', function () {
    $lockFirst = qaHrAttTransactional("            \$this->employees->lockStandingOf('x');\n            \$this->punches->byIdShared('y');");
    $readFirst = qaHrAttTransactional("            \$this->punches->byIdShared('y');\n            \$this->employees->lockStandingOf('x');");
    $neverLocks = qaHrAttTransactional("            \$this->punches->byIdShared('y');");
    $helperLocks = qaHrAttTransactional("            \$this->open();\n            \$this->punches->byIdShared('y');", "    private function open(): void\n    {\n        \$this->employees->lockStandingOf('x');\n    }\n");
    $helperReads = qaHrAttTransactional("            \$this->open();\n            \$this->employees->lockStandingOf('x');", "    private function open(): void\n    {\n        \$this->punches->byIdShared('y');\n    }\n");
    $discovery = qaHrAttTransactional("            \$this->employees->lockStandingOf('x');", '', "        \$found = \$this->punches->byIdUnlocked('x');");
    $twoReads = qaHrAttTransactional("            \$this->employees->lockStandingOf('x');", '', "        \$a = \$this->punches->byIdUnlocked('x');\n        \$b = \$this->punches->latestEffectiveUnlocked('x');");
    $lockingRead = qaHrAttTransactional("            \$this->employees->lockStandingOf('x');", '', "        \$a = \$this->punches->byIdShared('x');");

    $judge = static fn (string $source): array => qaHrAttPlanted(['Scratch/ScratchHandler.php' => $source], qaHrAttLockFirst(...));

    expect($judge($lockFirst))->toBe([])
        ->and($judge($readFirst))->toBe(['Scratch/ScratchHandler.php::handle reads through [byIdShared] before it locks an employee'])
        ->and($judge($neverLocks))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($helperLocks))->toBe([])
        ->and($judge($helperReads))->toBe(['Scratch/ScratchHandler.php::handle reads through [byIdShared] before it locks an employee'])
        ->and($judge($discovery))->toBe([])
        ->and($judge($twoReads))->toHaveCount(1)
        ->and($judge($twoReads)[0])->toContain('more than once before its transaction')
        ->and($judge($lockingRead))->toBe(['Scratch/ScratchHandler.php::handle calls [byIdShared] before its transaction, and it is no plain discovery read']);
});

it('counts a read hidden in a private helper before the transaction, and reads a pure call by the type that carries it (L1)', function () {
    $lock = "            \$this->employees->lockStandingOf('x');";
    $peek = "    private function peek(): void\n    {\n        \$this->punches->latestEffectiveUnlocked('x');\n    }\n";
    $judge = static fn (string $source): array => qaHrAttPlanted(['Scratch/ScratchHandler.php' => $source], qaHrAttLockFirst(...));

    // One discovery read in the handler and a second one inside a helper it calls: two reads, however the second is spelled.
    $hidden = qaHrAttTransactional($lock, $peek, "        \$a = \$this->punches->byIdUnlocked('x');\n        \$this->peek();");
    // Control: the helper alone is the one discovery read.
    $helperOnly = qaHrAttTransactional($lock, $peek, '        $this->peek();');
    // A helper that reads through a locking method is no discovery read, wherever it is called from.
    $lockingHelper = qaHrAttTransactional($lock, "    private function peek(): void\n    {\n        \$this->punches->byIdShared('x');\n    }\n", '        $this->peek();');

    expect($judge($hidden))->toHaveCount(1)
        ->and($judge($hidden)[0])->toContain('reads more than once before its transaction')
        ->and($judge($helperOnly))->toBe([])
        ->and($judge($lockingHelper))->toBe(['Scratch/ScratchHandler.php::handle calls [byIdShared] before its transaction, and it is no plain discovery read']);

    // `context` is pure on the recalculator and nowhere else: the same name on the punch gateway is a read.
    $recalculator = qaHrAttHandler(
        "        \$this->recalculator->context();\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$lock}\n        }, 2);",
        '',
        'private readonly DayRecalculator $recalculator, private readonly EmployeeStandings $employees, private readonly TenantConnection $tenant',
    );
    $gateway = qaHrAttTransactional($lock, '', '        $this->punches->context();');
    // `rebuild` is exempt on the rebuilder only.
    $rebuilder = qaHrAttHandler(
        "        \$this->rebuilder->rebuild(['x']);\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$lock}\n        }, 2);",
        '',
        'private readonly DayRebuilder $rebuilder, private readonly EmployeeStandings $employees, private readonly TenantConnection $tenant',
    );
    $punchRebuild = qaHrAttTransactional($lock, '', "        \$this->punches->rebuild(['x']);");

    // The punch gateway's mappers read no table; its lookups do.
    $mapper = qaHrAttTransactional($lock, '', "        \$found = \$this->punches->byIdUnlocked('x');
        \$this->punches->dateOf(\$found);
        \$this->punches->instantOf(\$found);");
    $lookup = qaHrAttTransactional($lock, '', "        \$this->punches->forDateShared('e', 'd');");

    expect($judge($recalculator))->toBe([])
        ->and($judge($mapper))->toBe([])
        ->and($judge($lookup))->toBe(['Scratch/ScratchHandler.php::handle calls [forDateShared] before its transaction, and it is no plain discovery read'])
        ->and($judge($gateway))->toBe(['Scratch/ScratchHandler.php::handle calls [context] before its transaction, and it is no plain discovery read'])
        ->and($judge($rebuilder))->toBe([])
        ->and($judge($punchRebuild))->toBe(['Scratch/ScratchHandler.php::handle calls [rebuild] before its transaction, and it is no plain discovery read']);
});

it('takes a lock only from a property typed as an employee-lock helper, not from any `lock(` call (L1)', function () {
    $judge = static fn (string $source): array => qaHrAttPlanted(['Scratch/ScratchHandler.php' => $source], qaHrAttLockFirst(...));

    // A `lock(` on the punch gateway is no employee lock; the same call on the helper is.
    $gatewayLock = qaHrAttTransactional("            \$this->punches->lock('x');\n            \$this->punches->byIdShared('y');");
    $helperLock = qaHrAttHandler(
        "        \$this->tenant->get()->transaction(function () use (\$command): void {\n            \$this->locks->lock('x');\n            \$this->punches->byIdShared('y');\n        }, 2);",
        '',
        'private readonly PunchRows $punches, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant',
    );
    $helperLockEach = str_replace('->lock(', '->lockEach(', $helperLock);

    expect($judge($gatewayLock))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($helperLock))->toBe([])
        ->and($judge($helperLockEach))->toBe([]);
});

it('exempts a class from the lock by property only: it writes through the shift gateway alone (L1)', function () {
    $shifts = "<?php\nfinal class ScratchHandler\n{\n    public function __construct(private readonly ShiftRows \$rows, private readonly TenantConnection \$tenant) {}\n\n    public function handle(): void\n    {\n        \$this->tenant->get()->transaction(function (): void {\n            \$this->rows->liveForUpdate('x');\n        }, 2);\n    }\n}\n";
    // The same class with the punch gateway added is no longer exempt, and it never locks.
    $punches = str_replace('private readonly ShiftRows $rows,', 'private readonly ShiftRows $rows, private readonly PunchRows $punches,', $shifts);

    expect(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $shifts], qaHrAttLockFirst(...)))->toBe([])
        ->and(qaHrAttPlanted(['Scratch/ScratchHandler.php' => $punches], qaHrAttLockFirst(...)))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee']);
});

it('reports a lock helper that takes its first lock before it sorts (L2)', function () {
    $helper = static fn (string $lock, string $each): string => "<?php\nfinal class EmployeeLocks\n{\n    public function lock(string \$s, array \$o = []): void\n    {\n{$lock}\n    }\n\n    public function lockEach(array \$ids): void\n    {\n{$each}\n    }\n}\n";
    $good = "        sort(\$ids, SORT_STRING);\n        foreach (\$ids as \$id) { \$this->standings->lockStandingOf(\$id); }";
    $late = "        foreach (\$ids as \$id) { \$this->standings->lockStandingOf(\$id); }\n        sort(\$ids, SORT_STRING);";
    $loose = "        sort(\$ids);\n        foreach (\$ids as \$id) { \$this->standings->lockStandingOf(\$id); }";

    expect(qaHrAttPlanted(['Support/EmployeeLocks.php' => $helper($good, $good)], qaHrAttLockOrder(...)))->toBe([])
        ->and(qaHrAttPlanted(['Support/EmployeeLocks.php' => $helper($good, $late)], qaHrAttLockOrder(...)))->toBe(['EmployeeLocks::lockEach does not sort ascending before its first lock'])
        ->and(qaHrAttPlanted(['Support/EmployeeLocks.php' => $helper($loose, $good)], qaHrAttLockOrder(...)))->toBe(['EmployeeLocks::lock does not sort ascending before its first lock'])
        ->and(qaHrAttPlanted(['Support/EmployeeLocks.php' => $helper($good, '        return;')], qaHrAttLockOrder(...)))->toBe(['EmployeeLocks::lockEach takes no lock']);
});

it('reports a terminal read, a table and DB:: in a slice, and passes the connection accessor and a config read (L3)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class ScratchHandler\n{\n    public function handle(): void\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrAttPlanted(['Scratch/ScratchHandler.php' => $slice($line)], qaHrAttNoReadsOfTheirOwn(...));

    expect($judge('$x = $this->tenant->get()->transaction(fn () => 1);'))->toBe([])
        ->and($judge("\$x = \$this->config->get('hr.page_size');"))->toBe([])
        ->and($judge("\$x = \$this->rows->byIdUnlocked('a');"))->toBe([])
        ->and($judge("\$x = \$query->where('a', 1)->first();"))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge('$x = $query->count();'))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge("\$x = \$this->tenant->get()->table('shifts');"))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge("\$x = DB::table('shifts');"))->toBe(['Scratch/ScratchHandler.php']);
});

it('reports a literal of 1.5, 2 or 480, and passes 0, 1, -1, a constant and a number inside a string (N1)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrAttPlanted(['Scratch/Scratch.php' => $slice($line)], qaHrAttLiterals(...));

    expect($judge('return 1.5;'))->toHaveCount(1)
        ->and($judge('return 1.5;')[0])->toContain('[1.5]')
        ->and($judge('return [2, 480];'))->toHaveCount(2)
        ->and($judge('return 0x10;'))->toHaveCount(1)
        ->and($judge('return [0, 1, -1, 0.0, 1.0];'))->toBe([])
        // A number that is the value of a named constant is its name; the same number written in a body is not.
        ->and(qaHrAttPlanted(['Scratch/Scratch.php' => "<?php\nfinal class Scratch\n{\n    private const PARTS = 2;\n\n    public const LIMIT = 480;\n}\n"], qaHrAttLiterals(...)))->toBe([])
        ->and(qaHrAttPlanted(['Scratch/Scratch.php' => "<?php\nfinal class Scratch\n{\n    private const PARTS = 2;\n\n    public function run(): int\n    {\n        return 480;\n    }\n}\n"], qaHrAttLiterals(...)))->toHaveCount(1)
        ->and($judge("return 'at most 50 punches, 2 sessions';"))->toBe([])
        ->and($judge('return AttendanceLimits::PUNCHES_PER_DAY_MAX;'))->toBe([]);
});

it('reports a table of another module named in attendance, and one of ours named elsewhere, and passes prose (T1, T2)', function () {
    $named = static fn (string $string): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        return {$string};\n    }\n}\n";

    foreach (QA_HR_ATT_FOREIGN as $table) {
        expect(qaHrAttPlanted(['Scratch.php' => $named("DB::table('{$table}')")], qaHrAttForeignTables(...)))->toHaveCount(1, $table);
    }

    foreach (QA_HR_ATT_TABLES as $table) {
        expect(qaHrAttPlanted(['Scratch.php' => $named("DB::table('{$table}')")], static fn (string $directory): array => qaHrAttNamedElsewhere([$directory])))->toHaveCount(1, $table);
    }

    expect(qaHrAttPlanted(['Scratch.php' => $named("'select * from employees where id = ?'")], qaHrAttForeignTables(...)))->toHaveCount(1)
        ->and(qaHrAttPlanted(['Scratch.php' => $named("'The employees may clock in; at most 500 employees; two shifts overlap'")], qaHrAttForeignTables(...)))->toBe([])
        ->and(qaHrAttPlanted(['Scratch.php' => $named("'Two shifts overlap, and settings differ'")], static fn (string $directory): array => qaHrAttNamedElsewhere([$directory])))->toBe([])
        ->and(qaHrAttPlanted(['Scratch.php' => $named('$this->employees')], qaHrAttForeignTables(...)))->toBe([])
        // A permission group named like a table, and an array key, are prose: the rule reads how a string is used.
        ->and(qaHrAttPlanted(['Scratch.php' => $named("['shifts', 'employees' => 1]")], static fn (string $directory): array => [...qaHrAttNamedElsewhere([$directory]), ...qaHrAttForeignTables($directory)]))->toBe([])
        ->and(qaHrAttPlanted(['Scratch.php' => $named('$schema->hasTable(\'shifts\')')], static fn (string $directory): array => qaHrAttNamedElsewhere([$directory])))->toHaveCount(1);
});

it('reports an update or a delete of a punch, and an append-only table named outside PunchRows (P1)', function () {
    $punches = static fn (string $body): string => "<?php\nfinal class PunchRows\n{\n    public function insert(array \$row): void\n    {\n        {$body}\n    }\n}\n";
    $judge = static fn (array $files): array => qaHrAttPlanted($files, qaHrAttAppendOnly(...));

    expect($judge(['Rows/PunchRows.php' => $punches('$this->query()->insert($row);')]))->toBe([])
        ->and($judge(['Rows/PunchRows.php' => $punches("\$this->query()->where('id', 1)->update(['note' => 'x']);")]))->toBe(['Rows/PunchRows.php calls ->update('])
        ->and($judge(['Rows/PunchRows.php' => $punches("\$this->query()->where('id', 1)->delete();")]))->toBe(['Rows/PunchRows.php calls ->delete('])
        ->and($judge(['Rows/PunchRows.php' => $punches('$x = 1;'), 'Rows/DayRows.php' => "<?php\nfinal class DayRows\n{\n    public function run(): mixed\n    {\n        return \$db->table('attendance_record_voids')->delete();\n    }\n}\n"]))
        ->toBe(['Rows/DayRows.php names an append-only table: attendance_record_voids (line 6)'])
        ->and($judge(['Rows/DayRows.php' => '<?php']))->toBe(['Rows/PunchRows.php is missing']);
});

it('reports a clock of its own and a date with no zone, and passes the injected clock, an @ timestamp and a named zone (C1)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrAttPlanted(['Scratch.php' => $slice($line)], qaHrAttTime(...));

    expect($judge("return date('Y-m-d');"))->toHaveCount(1)
        ->and($judge('return time();'))->toHaveCount(1)
        ->and($judge('return now();'))->toHaveCount(1)
        ->and($judge("return strtotime('tomorrow');"))->toHaveCount(1)
        ->and($judge('return date_default_timezone_get();'))->toHaveCount(1)
        ->and($judge('return Carbon::now();'))->toHaveCount(1)
        ->and($judge("return new DateTimeImmutable('2026-03-01');"))->toHaveCount(1)
        ->and($judge("return new DateTime('now');"))->toHaveCount(1)
        ->and($judge('return $clock->now();'))->toBe([])
        ->and($judge('return $this->clock->timestamp();'))->toBe([])
        ->and($judge("return new DateTimeImmutable('@'.intdiv(\$ms, 1000));"))->toBe([])
        ->and($judge("return new DateTimeImmutable('2026-03-01', new DateTimeZone('UTC'));"))->toBe([])
        ->and($judge('return self::date($x);'))->toBe([]);
});

it('reports a contract that imports an implementation or calls a facade or a helper (B1)', function () {
    $contract = static fn (string $use, string $body): string => "<?php\nnamespace Flexipos\\Contracts\\Hr;\n{$use}\ninterface Scratch\n{\n    {$body}\n}\n";
    $judge = static fn (string $source): array => qaHrAttPlanted(['Scratch.php' => $source], qaHrAttContractsPure(...));

    expect($judge($contract('use Flexipos\\Contracts\\Access\\EmployeeStanding;', 'public function run(): void;')))->toBe([])
        ->and($judge($contract('use Flexipos\\Hr\\Attendance\\Rows\\PunchRows;', 'public function run(): void;')))->toHaveCount(1)
        ->and($judge($contract('use Illuminate\\Support\\Facades\\DB;', 'public function run(): void;')))->toHaveCount(1)
        ->and($judge($contract('', 'public const X = config("a");')))->toHaveCount(1);
});
