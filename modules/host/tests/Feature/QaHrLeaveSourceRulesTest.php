<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-044 plan step 18 - the leave source rules (AC-5, AC-6, AC-12, AC-20
| construction; Rulings 4, 8, 12), written by dev, qa-accountable
|--------------------------------------------------------------------------
|
| Reads code only: the words these rules name appear in leave's docblocks on
| purpose, so a scan over raw text would report the documentation of a rule as a
| violation of it. Numbers and strings are read from the token stream, never from
| text. The logic is copied from `QaHrAttendanceSourceRulesTest` under its own
| prefix, `qaHrLeave`: that file's helpers are global functions in a test file, so
| calling them from here would depend on which file Pest loads first. A fix to
| one copy must be made to the other until the follow-up that folds them into one
| helper file (FP-470 family).
|
| WHAT EACH RULE COVERS (named for what it scans)
|
|  Authorization and locks (`packages/hr/src/Leave`)
|   A1  every handler under `Features` reaches for `$this->authorize` before any
|       other collaborator or method of its own, and asks `require`, `requireAt` or
|       `requireAnyAt` (T-032 D-24);
|   L1  every class that opens a transaction opens it by **locking the employee
|       row first** through a property typed `EmployeeLocks` or
|       `EmployeeStandings`: no data call (a `*Rows` gateway, `LeaveLedger`,
|       `AttendanceForLeave`) runs before the lock inside the transaction, **with
|       private methods read in place** so a lock hidden in a helper counts and a
|       read hidden in one is seen. Before the transaction there is at most one
|       data call, and it is a plain `*Unlocked` read; a pure mapper is exempt
|       **by collaborator type and method**, so the same name on another type is
|       a read. **The four plain reads over a range that may be empty** (the
|       overlap read, the ledger's triple read, the entitlement check and the
|       balance row) are sound only after the employee lock: inside the
|       transaction a call before the lock is reported, and before the
|       transaction they are not the one discovery read (W-1). **Exempt by
|       property**: a class that holds no lock collaborator and whose
|       transaction's first data call is the leave type's FOR UPDATE read (the
|       creator alone, which has no row yet, reads by code) (a type has no
|       employee), pinned by the scope proof to the five type writers;
|   L3  no handler issues a terminal read of its own or names a table or `DB::`;
|
|  Construction
|   N1  no numeric literal other than 0 and 1 in `Features` (AC-12);
|   T1  no table of another module, and no attendance table, named in leave (AC-6);
|   T2  no leave table named in the `src` of any other package (AC-6);
|   P1  each leave table is named only in its own gateway (the day rows' gateway
|       also names the two tables its contract join reads); the ledger and the day
|       rows are never updated or deleted from, a balance row is never deleted, and
|       the ledger and the balance gateways' `insert` and `update` are called from
|       `Balances/LeaveLedger.php` alone (AC-5, AC-20);
|   I1  leave imports from `Flexipos\Hr\Attendance\` only the one door and the
|       seven helpers of plan Ruling 2, and never an attendance gateway (AC-6);
|   W1  every write that binds a `reason`, `decision_note`, `cancel_note` or
|       `note` goes through a gateway method that catches the framework's query
|       exception into `LeaveWriteFailed`, so a failed write carries no free text;
|   C1  no clock of its own and no zone left to the server;
|   B1  the seven contract files leave adds import nothing but contracts and
|       the language and call no facade or helper.
|
| Every rule is a function of a source directory, so each control runs the same
| function over a planted file in a fresh temporary directory: a rule that has
| only ever seen the real tree is not known to see a violation. The scope checks
| assert that the real tree holds what each rule looks for, so a rename fails
| loudly instead of emptying a rule.
|
| Honest limit: a rule over text is not the run-time lock. The engine test
| (`HrLeaveEngineTest`) is the run-time proof, and is skipped under ENGINE_HOLD.
*/

/** The five tables leave adds. */
const QA_HR_LEAVE_TABLES = ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'];

/** The tables other modules own, which leave reads only through a published contract, and the attendance tables. */
const QA_HR_LEAVE_FOREIGN = [
    'employees', 'branches', 'terminals', 'settings', 'settings_registry',
    'shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records',
];

/** Which tables each gateway may name: its own, and (for the day rows) the two its contract join reads. */
const QA_HR_LEAVE_GATEWAY_TABLES = [
    'Rows/TypeRows.php' => ['leave_types'],
    'Rows/RequestRows.php' => ['leave_requests'],
    'Rows/RequestDayRows.php' => ['leave_request_days', 'leave_requests', 'leave_types'],
    'Rows/LedgerRows.php' => ['leave_ledger_entries'],
    'Rows/BalanceRows.php' => ['leave_balances'],
];

/** The columns that hold words a person typed. */
const QA_HR_LEAVE_FREE_TEXT = ['reason', 'decision_note', 'cancel_note', 'note'];

/** The gateways whose write binds free text, and the write methods that must wrap their failure. */
const QA_HR_LEAVE_WRAPPED = ['Rows/RequestRows.php' => ['insert', 'update'], 'Rows/LedgerRows.php' => ['insert']];

/** The terminal reads: the call that actually executes a select. */
const QA_HR_LEAVE_TERMINAL_READS = ['first', 'get', 'value', 'pluck', 'count', 'exists', 'doesntExist', 'sum', 'max', 'min', 'avg', 'find', 'sole', 'cursor'];

/** What a transaction body must not touch before it has locked: a gateway or a service that reads a table. */
const QA_HR_LEAVE_DATA_TYPES = '/(?:Rows|LeaveLedger|AttendanceForLeave)\z/';

/**
 * The calls on a data collaborator that are not a read, **by the collaborator's type and the method**: the gateways'
 * row-to-value mappers touch no table, they turn a row already read into a value. A method of the same name on any
 * other type is a read like any other. `LeaveLedger` has none.
 */
const QA_HR_LEAVE_PURE_CALLS = [
    'RequestRows' => ['auditShape', 'present', 'fromDateOf', 'toDateOf'],
    'LedgerRows' => ['auditShape', 'present'],
    'TypeRows' => ['auditShape', 'present', 'inputOf'],
    'BalanceRows' => ['present'],
];

/**
 * The plain reads that are sound **only after the employee's lock**, by the gateway's type (T-044 fix round W-1): each runs
 * over a range that may be empty and is followed by an insert into the same index, so it is a plain read (a locking read
 * there takes a gap lock that two adjacent employees hold together) and the employee's exclusive row is the whole guard.
 * Being named `*Unlocked` they would pass as the one discovery read before the transaction; this list says they may not.
 */
const QA_HR_LEAVE_AFTER_LOCK_ONLY = [
    'RequestRows' => ['activeForEmployeeInRangeUnlocked'],
    'LedgerRows' => ['entriesOfTripleUnlocked', 'hasEntitlementUnlocked'],
    'BalanceRows' => ['ofTripleUnlocked'],
];

/** What a type writer's first data call must be: the type row's FOR UPDATE read, or (the creator alone, which has no row yet) the read by code. */
const QA_HR_LEAVE_TYPE_WRITER_FIRST = 'liveForUpdate';

const QA_HR_LEAVE_TYPE_CREATOR_FIRST = 'byCodeShared';

const QA_HR_LEAVE_TYPE_CREATOR_FILE = 'CreateLeaveTypeHandler.php';

/** The types whose lock methods count as taking the employee lock: the helper, and the contract it wraps. */
const QA_HR_LEAVE_LOCK_TYPES = ['EmployeeLocks', 'EmployeeStandings'];

/** The data types a class may hold and still be exempt from the lock by property (a leave type has no employee). */
const QA_HR_LEAVE_TYPE_WRITER_DATA = ['TypeRows', 'RequestRows', 'LedgerRows', 'BalanceRows'];

/** The only attendance classes leave may import (plan Ruling 2). */
const QA_HR_LEAVE_ATTENDANCE_IMPORTS = [
    'Flexipos\\Hr\\Attendance\\Days\\AttendanceForLeave',
    'Flexipos\\Hr\\Attendance\\Support\\EmployeeLocks',
    'Flexipos\\Hr\\Attendance\\Support\\StatedBranch',
    'Flexipos\\Hr\\Attendance\\Support\\EventLocation',
    'Flexipos\\Hr\\Attendance\\Support\\BranchReferences',
    'Flexipos\\Hr\\Attendance\\Support\\DateWindow',
    'Flexipos\\Hr\\Attendance\\Support\\AttendanceClock',
    'Flexipos\\Hr\\Attendance\\Rules\\WallClock',
];

/** The seven contract files leave adds. */
const QA_HR_LEAVE_CONTRACT_FILES = ['PayrollLeave.php', 'LeaveDay.php', 'LeaveTotals.php', 'LeaveReadiness.php', 'PayrollLeaveRefused.php', 'PayrollLeaveRefusal.php', 'NoPayrollLeave.php'];

function qaHrLeaveRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaHrLeaveRealPath(string $relative): string
{
    $real = realpath(qaHrLeaveRoot().'/'.$relative);

    if ($real === false) {
        throw new \RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not empty it.");
    }

    return $real;
}

function qaHrLeaveTempDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_hr_leave_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaHrLeaveDeleteDirectory(string $directory): void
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
function qaHrLeavePlanted(array $files, callable $rule): array
{
    $directory = qaHrLeaveTempDirectory();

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
        qaHrLeaveDeleteDirectory($directory);
    }
}

/**
 * Every PHP file under a directory, by path relative to it (forward slashes): the raw source.
 *
 * @return array<string, string>
 */
function qaHrLeaveSources(string $directory): array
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
function qaHrLeaveCode(string $directory): array
{
    return array_map(SourceRules::codeOnly(...), qaHrLeaveSources($directory));
}

/**
 * The text between a method's braces, by name, for every method of a file (brace matching over tokens, so a
 * brace inside a string does not count).
 *
 * @return array<string, string>
 */
function qaHrLeaveMethods(string $code): array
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
function qaHrLeaveClosureAfter(string $text, int $offset): string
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
function qaHrLeaveExpand(string $text, array $methods, int $depth = 4): string
{
    if ($depth === 0) {
        return $text;
    }

    return (string) preg_replace_callback('/\$this->(\w+)\s*\(/', static function (array $call) use ($methods, $depth): string {
        $body = $methods[$call[1]] ?? null;

        return $body === null ? $call[0] : $call[0].' /* in place */ '.qaHrLeaveExpand($body, $methods, $depth - 1).' /* end */ ';
    }, $text);
}

/**
 * The constructor's collaborators: property name => type, from `private readonly Type $name`.
 *
 * @return array<string, string>
 */
function qaHrLeaveCollaborators(string $code): array
{
    preg_match_all('/private\s+readonly\s+\\\\?([\w\\\\]+)\s+\$(\w+)/', $code, $found, PREG_SET_ORDER);

    $collaborators = [];

    foreach ($found as $match) {
        $collaborators[$match[2]] = substr((string) strrchr('\\'.$match[1], '\\'), 1);
    }

    return $collaborators;
}

/**
 * The text between the parentheses of a call that starts at a position (brace-agnostic paren matching).
 */
function qaHrLeaveCallArguments(string $code, int $openParen): string
{
    $depth = 0;
    $length = strlen($code);

    for ($i = $openParen; $i < $length; $i++) {
        if ($code[$i] === '(') {
            $depth++;
        } elseif ($code[$i] === ')') {
            $depth--;

            if ($depth === 0) {
                return substr($code, $openParen + 1, $i - $openParen - 1);
            }
        }
    }

    return substr($code, $openParen + 1);
}

/**
 * A1: a handler's first collaborator is `authorize`, and it asks for a permission.
 *
 * @return list<string>
 */
function qaHrLeaveAuthorizeFirst(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveCode($directory) as $relative => $code) {
        if (preg_match('#(?:\A|/)\w+Handler\.php\z#', $relative) !== 1) {
            continue;
        }

        $body = qaHrLeaveMethods($code)['handle'] ?? null;

        if ($body === null) {
            $found[] = "{$relative} has no handle()";

            continue;
        }

        if (preg_match('/\$this->(\w+)/', $body, $first) !== 1 || $first[1] !== 'authorize') {
            $found[] = "{$relative} reaches for [".($first[1] ?? 'nothing').'] before it authorizes';

            continue;
        }

        if (preg_match('/\$this->authorize->(?:require|requireAt|requireAnyAt)\s*\(/', $body) !== 1) {
            $found[] = "{$relative} never asks for a permission";
        }
    }

    return $found;
}

/**
 * Whether a class is exempt from the employee lock **by property**: it holds no lock collaborator, and every data
 * collaborator it holds is a gateway a leave type's write may touch. (A leave type has no employee, so there is no
 * employee row to lock; the type row's own lock is the guard.)
 *
 * @param  array<string, string>  $collaborators
 */
function qaHrLeaveIsTypeWriter(array $collaborators): bool
{
    $types = array_values($collaborators);
    $locksAnything = array_intersect($types, [...QA_HR_LEAVE_LOCK_TYPES, 'LeaveLedger', 'AttendanceForLeave']) !== [];
    $data = array_values(array_filter($types, static fn (string $type): bool => preg_match(QA_HR_LEAVE_DATA_TYPES, $type) === 1));

    return ! $locksAnything && in_array('TypeRows', $data, true) && array_diff($data, QA_HR_LEAVE_TYPE_WRITER_DATA) === [];
}

/**
 * Every class that opens a transaction: relative path => its code.
 *
 * @return array<string, string>
 */
function qaHrLeaveTransactionOpeners(string $directory): array
{
    return array_filter(qaHrLeaveCode($directory), static fn (string $code): bool => str_contains($code, '->transaction('));
}

/**
 * L1: a transaction that writes an employee's leave locks the employee first; one that writes a leave type's row alone
 * starts on the type row.
 *
 * @return list<string>
 */
function qaHrLeaveLockFirst(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveTransactionOpeners($directory) as $relative => $code) {
        $collaborators = qaHrLeaveCollaborators($code);
        $exempt = qaHrLeaveIsTypeWriter($collaborators);
        $data = array_keys(array_filter($collaborators, static fn (string $type): bool => preg_match(QA_HR_LEAVE_DATA_TYPES, $type) === 1));
        $dataPattern = '/\$this->('.implode('|', array_map('preg_quote', $data === [] ? ['__none__'] : $data)).')->(\w+)\s*\(/';
        // Only a property typed as the employee-lock helper or the standings contract can take the lock: a `lock(` on a gateway is no lock.
        $lockers = array_keys(array_filter($collaborators, static fn (string $type): bool => in_array($type, QA_HR_LEAVE_LOCK_TYPES, true)));
        $lockPattern = '/\$this->(?:'.implode('|', array_map('preg_quote', $lockers === [] ? ['__none__'] : $lockers)).')->(?:lockStandingOf|lock|lockEach)\s*\(/';
        $methods = qaHrLeaveMethods($code);

        foreach ($methods as $name => $body) {
            $at = strpos($body, '->transaction(');

            if ($at === false) {
                continue;
            }

            // Before the transaction: one plain discovery read at most, and the pure mappers. The private methods it calls are
            // read in place, as inside the transaction, so a second read hidden in a helper is counted.
            $before = qaHrLeaveExpand(substr($body, 0, $at), $methods);
            $reads = [];
            $afterLockOnly = [];

            if (preg_match_all($dataPattern, $before, $calls, PREG_SET_ORDER) > 0) {
                foreach ($calls as $call) {
                    $type = $collaborators[$call[1]] ?? '';

                    if (! in_array($call[2], QA_HR_LEAVE_PURE_CALLS[$type] ?? [], true)) {
                        $reads[] = $call[2];

                        if (in_array($call[2], QA_HR_LEAVE_AFTER_LOCK_ONLY[$type] ?? [], true)) {
                            $afterLockOnly[] = $call[2];
                        }
                    }
                }
            }

            foreach ($reads as $method) {
                if (in_array($method, $afterLockOnly, true)) {
                    $found[] = "{$relative}::{$name} calls [{$method}] before its transaction, and it is a plain read that is sound only after the employee lock";
                } elseif (! str_ends_with($method, 'Unlocked')) {
                    $found[] = "{$relative}::{$name} calls [{$method}] before its transaction, and it is no plain discovery read";
                }
            }

            if (count($reads) > 1) {
                $found[] = "{$relative}::{$name} reads more than once before its transaction: [".implode(', ', $reads).']';
            }

            $inside = qaHrLeaveExpand(qaHrLeaveClosureAfter($body, $at), $methods);

            if ($exempt) {
                // By property: no employee row to lock, so the first data call must be on the leave-type gateway.
                if ($reads !== []) {
                    $found[] = "{$relative}::{$name} is exempt from the employee lock and still reads before its transaction";
                }

                if (preg_match($dataPattern, $inside, $read) !== 1 || ($collaborators[$read[1]] ?? '') !== 'TypeRows') {
                    $found[] = "{$relative}::{$name} is exempt from the employee lock and its first data call is not on the leave-type gateway";
                } elseif ($read[2] !== QA_HR_LEAVE_TYPE_WRITER_FIRST && ! ($read[2] === QA_HR_LEAVE_TYPE_CREATOR_FIRST && basename($relative) === QA_HR_LEAVE_TYPE_CREATOR_FILE)) {
                    // On the gateway is not enough: the type row is locked first, and only the creator, with no row yet, reads by code.
                    $found[] = "{$relative}::{$name} is exempt from the employee lock and its first data call is not the leave type's FOR UPDATE read (the creator alone may read by code)";
                }

                continue;
            }

            // Inside: a lock, then data.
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
 * L3: no terminal read, no table and no `DB::` in a slice.
 *
 * @return list<string>
 */
function qaHrLeaveNoReadsOfTheirOwn(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveCode($directory) as $relative => $code) {
        $terminal = '/(?<!tenant)(?<!config)->\s*(?:'.implode('|', QA_HR_LEAVE_TERMINAL_READS).')\s*\(/';

        if (preg_match($terminal, $code) === 1 || preg_match('/->\s*table\s*\(|\bDB::/', $code) === 1) {
            $found[] = $relative;
        }
    }

    return $found;
}

/**
 * N1: a numeric literal other than 0 and 1, read from the token stream. A literal that is the value of a named
 * constant is the name, not a hidden number, so it is exempt by property; every other place a number can be written is
 * reported. `$includeConstants` reads the declarations too: the scope proof uses it to show the rule can see numbers.
 *
 * @return list<string>
 */
function qaHrLeaveLiterals(string $directory, bool $includeConstants = false): array
{
    $found = [];

    foreach (qaHrLeaveSources($directory) as $relative => $source) {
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
 * The places a source names one of these tables **as a table**: a string handed to a query or schema call, or a table
 * in SQL context inside a string. A bare string that happens to be the name (a permission group, an array key) is
 * prose, not a table, and is not reported: the rule reads how a string is used, not what it spells.
 *
 * @param  list<string>  $tables
 * @return list<string> the table names found, with their line
 */
function qaHrLeaveTableStrings(string $source, array $tables): array
{
    $found = [];
    $alternation = implode('|', array_map('preg_quote', $tables));
    $callers = ['table', 'from', 'join', 'leftJoin', 'rightJoin', 'crossJoin', 'joinSub', 'hasTable', 'hasColumn', 'hasColumns', 'create', 'drop', 'dropIfExists', 'rename', 'getColumns', 'getColumnListing', 'getForeignKeys', 'getIndexes'];
    $significant = [];

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $text = trim($token[1], '\'"');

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
 * T1: leave names no table of another module and no attendance table.
 *
 * @return list<string>
 */
function qaHrLeaveForeignTables(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveSources($directory) as $relative => $source) {
        foreach (qaHrLeaveTableStrings($source, QA_HR_LEAVE_FOREIGN) as $hit) {
            $found[] = "{$relative} names the table {$hit}";
        }
    }

    return $found;
}

/**
 * T2: no package other than HR names a leave table.
 *
 * @param  list<string>  $packageSources  the `src` directories of the packages that are not HR
 * @return list<string>
 */
function qaHrLeaveNamedElsewhere(array $packageSources): array
{
    $found = [];

    foreach ($packageSources as $directory) {
        foreach (qaHrLeaveSources($directory) as $relative => $source) {
            foreach (qaHrLeaveTableStrings($source, QA_HR_LEAVE_TABLES) as $hit) {
                $found[] = basename(dirname($directory)).'/'.$relative." names the table {$hit}";
            }
        }
    }

    return $found;
}

/**
 * P1: each leave table is named only in its own gateway; the ledger and the day rows change no row once written; a
 * balance row is never deleted; the ledger and the balance gateways are written only from the ledger writer.
 *
 * @return list<string>
 */
function qaHrLeaveOwnTables(string $directory): array
{
    $found = [];
    $code = qaHrLeaveCode($directory);

    foreach (qaHrLeaveSources($directory) as $relative => $source) {
        $allowed = QA_HR_LEAVE_GATEWAY_TABLES[$relative] ?? [];

        foreach (qaHrLeaveTableStrings($source, QA_HR_LEAVE_TABLES) as $hit) {
            $table = (string) preg_replace('/\A.*?(leave_\w+).*\z/s', '$1', $hit);

            if (! in_array($table, $allowed, true)) {
                $found[] = "{$relative} names the leave table {$hit}";
            }
        }
    }

    foreach (['Rows/LedgerRows.php', 'Rows/RequestDayRows.php'] as $appendOnly) {
        $body = $code[$appendOnly] ?? null;

        if ($body === null) {
            $found[] = "{$appendOnly} is missing";
        } elseif (preg_match('/->\s*(?:update|delete|upsert|truncate|increment|decrement|forceDelete|updateOrInsert|insertUsing)\s*\(/i', $body, $match) === 1) {
            $found[] = "{$appendOnly} calls {$match[0]}";
        }
    }

    $balances = $code['Rows/BalanceRows.php'] ?? null;

    if ($balances === null) {
        $found[] = 'Rows/BalanceRows.php is missing';
    } elseif (preg_match('/->\s*(?:delete|truncate|forceDelete)\s*\(/i', $balances, $match) === 1) {
        $found[] = "Rows/BalanceRows.php calls {$match[0]}";
    }

    // Who writes the two gateways: the ledger writer alone.
    foreach ($code as $relative => $body) {
        if ($relative === 'Balances/LeaveLedger.php' || str_starts_with($relative, 'Rows/')) {
            continue;
        }

        foreach (qaHrLeaveCollaborators($body) as $property => $type) {
            if (in_array($type, ['LedgerRows', 'BalanceRows'], true) && preg_match('/\$this->'.preg_quote($property, '/').'->(?:insert|update)\s*\(/', $body, $match) === 1) {
                $found[] = "{$relative} writes through [{$type}]: {$match[0]}";
            }
        }
    }

    return $found;
}

/**
 * I1: leave imports only the one door and the helpers of plan Ruling 2 from attendance, and no attendance gateway.
 *
 * @return list<string>
 */
function qaHrLeaveAttendanceImports(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveCode($directory) as $relative => $code) {
        if (preg_match_all('/^use\s+(Flexipos\\\\Hr\\\\Attendance\\\\[^;\s]+)\s*;/m', $code, $imports) > 0) {
            foreach ($imports[1] as $imported) {
                if (! in_array($imported, QA_HR_LEAVE_ATTENDANCE_IMPORTS, true)) {
                    $found[] = "{$relative} imports [{$imported}]";
                }
            }
        }

        if (preg_match('/Flexipos\\\\Hr\\\\Attendance\\\\Rows\\\\/', $code, $match) === 1) {
            $found[] = "{$relative} names an attendance gateway: {$match[0]}";
        }
    }

    return $found;
}

/**
 * W1: a write that binds free text goes through a gateway method that catches the framework's query exception into
 * `LeaveWriteFailed`; and free text is written through no other gateway.
 *
 * @return list<string>
 */
function qaHrLeaveFreeTextWrites(string $directory): array
{
    $found = [];
    $code = qaHrLeaveCode($directory);

    foreach (QA_HR_LEAVE_WRAPPED as $file => $names) {
        $methods = qaHrLeaveMethods($code[$file] ?? '');

        foreach ($names as $name) {
            $body = $methods[$name] ?? null;

            if ($body === null) {
                $found[] = "{$file}::{$name} is missing";
            } elseif (! str_contains($body, 'catch (QueryException') || preg_match('/LeaveWriteFailed::from\s*\(/', $body) !== 1) {
                $found[] = "{$file}::{$name} binds free text and does not wrap its failure in LeaveWriteFailed";
            }
        }
    }

    $keys = implode('|', array_map('preg_quote', QA_HR_LEAVE_FREE_TEXT));

    foreach ($code as $relative => $body) {
        if (str_starts_with($relative, 'Rows/')) {
            continue;
        }

        $collaborators = qaHrLeaveCollaborators($body);

        if (preg_match_all('/\$this->(\w+)->(insert|update)\s*\(/', $body, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            continue;
        }

        foreach ($calls as $call) {
            $arguments = qaHrLeaveCallArguments($body, (int) $call[0][1] + strlen($call[0][0]) - 1);
            $type = $collaborators[$call[1][0]] ?? '';

            if (preg_match("/'(?:{$keys})'\\s*=>/", $arguments) === 1 && ! in_array($type, ['RequestRows', 'LedgerRows'], true)) {
                $found[] = "{$relative} writes free text through [{$type}]::{$call[2][0]}, which does not wrap its failure";
            }
        }
    }

    return $found;
}

/**
 * C1: no clock of its own and no zone left to the server.
 *
 * @return list<string>
 */
function qaHrLeaveTime(string $directory): array
{
    $found = [];

    foreach (qaHrLeaveCode($directory) as $relative => $code) {
        if (preg_match('/(?<!function )(?<![\w>:$])(?:date|time|now|today|strtotime|mktime|gmdate|gmmktime|microtime|hrtime|usleep|sleep|date_default_timezone_get|date_default_timezone_set)\s*\(/', $code, $match) === 1) {
            $found[] = "{$relative} calls {$match[0]}";
        }

        if (preg_match('/\bCarbon(?:Immutable)?::/', $code, $match) === 1) {
            $found[] = "{$relative} uses {$match[0]}";
        }

        if (preg_match_all('/new\s+\\\\?DateTime(?:Immutable)?\s*\(/', $code, $constructors, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($constructors[0] as [$text, $offset]) {
                $arguments = qaHrLeaveCallArguments($code, (int) $offset + strlen($text) - 1);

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
function qaHrLeaveContractsPure(string $directory, array $files = []): array
{
    $found = [];

    foreach (qaHrLeaveCode($directory) as $relative => $code) {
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
    $leave = qaHrLeaveRealPath('packages/hr/src/Leave');
    $features = qaHrLeaveRealPath('packages/hr/src/Leave/Features');

    $handlers = array_keys(array_filter(qaHrLeaveCode($features), static fn (string $code, string $relative): bool => str_ends_with($relative, 'Handler.php'), ARRAY_FILTER_USE_BOTH));
    $openers = qaHrLeaveTransactionOpeners($leave);
    $exempt = [];
    $locking = [];

    foreach ($openers as $relative => $code) {
        if (qaHrLeaveIsTypeWriter(qaHrLeaveCollaborators($code))) {
            $exempt[] = basename($relative, '.php');
        } else {
            $locking[] = basename($relative, '.php');
        }
    }

    sort($exempt);
    sort($locking);

    fwrite(STDOUT, "\nhandlers: ".count($handlers)."\ntransaction openers that lock the employee first: ".implode(', ', $locking)."\nexempt by property (a leave type has no employee): ".implode(', ', $exempt)."\n");

    expect(count($handlers))->toBe(18)
        // The exemption is by property, and its result is pinned so a new unlocked writer is loud, not quietly exempt.
        ->and($exempt)->toBe(['CreateLeaveTypeHandler', 'DeactivateLeaveTypeHandler', 'DeleteLeaveTypeHandler', 'ReactivateLeaveTypeHandler', 'UpdateLeaveTypeHandler'])
        ->and($locking)->toBe(['AdjustLeaveBalanceHandler', 'ApproveLeaveHandler', 'CancelLeaveHandler', 'GrantLeaveEntitlementHandler', 'RejectLeaveHandler', 'RequestLeaveHandler', 'RevokeLeaveHandler']);

    // Each rule has something to judge.
    expect(count(qaHrLeaveCode($leave)))->toBeGreaterThan(60)
        ->and(array_keys(qaHrLeaveSources(qaHrLeaveRealPath('packages/hr/src/Leave/Rows'))))->toBe(['BalanceRows.php', 'LedgerRows.php', 'RequestDayRows.php', 'RequestRows.php', 'TypeRows.php'])
        ->and(qaHrLeaveSources(qaHrLeaveRealPath('packages/hr/src/Leave/Balances')))->toHaveKey('LeaveLedger.php')
        ->and(qaHrLeaveSources(qaHrLeaveRealPath('packages/hr/src/Leave/Payroll')))->toHaveKey('DatabasePayrollLeave.php');

    $contracts = qaHrLeaveSources(qaHrLeaveRealPath('packages/contracts/src/Hr'));

    foreach (QA_HR_LEAVE_CONTRACT_FILES as $file) {
        expect($contracts)->toHaveKey($file);
    }

    // The numbers rule reads real tokens: the constants file has them, and the features hold only named constants (listed).
    $named = qaHrLeaveLiterals($features, true);

    fwrite(STDOUT, 'numbers named as constants in the features: '.count($named)."\n");

    expect(qaHrLeaveLiterals(qaHrLeaveRealPath('packages/hr/src/Leave/Support'), true))->not->toBe([])
        ->and(count($named))->toBeGreaterThan(1)
        ->and(qaHrLeaveLiterals($features))->toBe([]);

    // The handle() splitter found the methods it is asked about.
    expect(array_keys(qaHrLeaveMethods(qaHrLeaveCode(qaHrLeaveRealPath('packages/hr/src/Leave/Features/RequestLeave'))['RequestLeaveHandler.php'])))->toContain('handle', 'attempt', 'assertNoOverlap');

    // W1 has the writes to judge: the two wrapped gateways and the handlers that bind free text through them.
    $binding = array_keys(array_filter(qaHrLeaveCode($leave), static fn (string $code): bool => preg_match("/'(?:reason|decision_note|cancel_note|note)'\\s*=>/", $code) === 1));
    sort($binding);

    fwrite(STDOUT, 'files that bind free text: '.implode(', ', $binding)."\n");

    expect($binding)->toContain('Features/RequestLeave/RequestLeaveHandler.php', 'Features/RejectLeave/RejectLeaveHandler.php', 'Features/CancelLeave/CancelLeaveHandler.php', 'Features/RevokeLeave/RevokeLeaveHandler.php', 'Balances/LeaveLedger.php');
});

it('has every handler authorize before it reaches for anything else (A1)', function () {
    expect(qaHrLeaveAuthorizeFirst(qaHrLeaveRealPath('packages/hr/src/Leave/Features')))->toBe([]);
});

it('opens every employee-keyed transaction by locking the employee row first, with at most one plain discovery read before it (L1)', function () {
    expect(qaHrLeaveLockFirst(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([]);
});

it('gives no slice a terminal read, a table or DB:: of its own (L3)', function () {
    expect(qaHrLeaveNoReadsOfTheirOwn(qaHrLeaveRealPath('packages/hr/src/Leave/Features')))->toBe([]);
});

it('keeps every number out of the features: no literal but 0 and 1 (N1, AC-12)', function () {
    expect(qaHrLeaveLiterals(qaHrLeaveRealPath('packages/hr/src/Leave/Features')))->toBe([]);
});

it('names no table of another module or of attendance in leave, and no leave table outside HR (T1, T2, AC-6)', function () {
    $others = [];

    foreach (glob(qaHrLeaveRoot().'/packages/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        if (basename(dirname($source)) !== 'hr') {
            $others[] = $source;
        }
    }

    fwrite(STDOUT, "\npackages scanned for a leave table: ".count($others)."\n");

    expect(count($others))->toBeGreaterThan(5)
        ->and(qaHrLeaveForeignTables(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([])
        ->and(qaHrLeaveNamedElsewhere($others))->toBe([]);
});

it('names each leave table in its own gateway only, and writes the ledger and the balance from the ledger writer alone (P1, AC-5, AC-20)', function () {
    expect(qaHrLeaveOwnTables(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([]);
});

it('imports from attendance only the one door and the helpers of Ruling 2 (I1, AC-6)', function () {
    expect(qaHrLeaveAttendanceImports(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([]);
});

it('writes every reason and note through a gateway method that withholds the statement from a failure (W1, AC-64)', function () {
    expect(qaHrLeaveFreeTextWrites(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([]);
});

it('takes the time from the injected clock and names every zone (C1, AC-66)', function () {
    expect(qaHrLeaveTime(qaHrLeaveRealPath('packages/hr/src/Leave')))->toBe([]);
});

it('leaves the seven contract files leave adds pure (B1)', function () {
    $files = QA_HR_LEAVE_CONTRACT_FILES;

    expect(qaHrLeaveContractsPure(qaHrLeaveRealPath('packages/contracts/src/Hr'), $files))->toBe([]);
});

// ---- the controls: each rule is shown a violation, and a clean file ----

/**
 * A handler with a body the control supplies.
 */
function qaHrLeaveHandler(string $body, string $members = '', string $constructor = 'private readonly Authorize $authorize'): string
{
    return "<?php\nnamespace X;\nfinal class ScratchHandler\n{\n    public function __construct({$constructor}) {}\n\n    public function handle(ScratchCommand \$command): void\n    {\n{$body}\n    }\n{$members}}\n";
}

it('reports a handler that reads before it authorizes, and passes one that authorizes first (A1)', function () {
    $late = qaHrLeaveHandler("        \$row = \$this->rows->byIdUnlocked('x');\n        \$this->authorize->require(\$command->actorId, 'k');");
    $first = qaHrLeaveHandler("        \$this->authorize->require(\$command->actorId, 'k');\n        \$row = \$this->rows->byIdUnlocked('x');");
    $any = qaHrLeaveHandler("        \$this->authorize->requireAnyAt(\$command->actorId, ['a', 'b'], 'x');");
    $none = qaHrLeaveHandler('        $row = 1;');
    $own = qaHrLeaveHandler("        \$this->check();\n        \$this->authorize->require(\$command->actorId, 'k');", "    private function check(): void {}\n");
    $never = qaHrLeaveHandler("        \$this->authorize->holds(\$command->actorId, 'k');");

    expect(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $late], qaHrLeaveAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [rows] before it authorizes'])
        ->and(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $first], qaHrLeaveAuthorizeFirst(...)))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $any], qaHrLeaveAuthorizeFirst(...)))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $none], qaHrLeaveAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [nothing] before it authorizes'])
        ->and(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $own], qaHrLeaveAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php reaches for [check] before it authorizes'])
        ->and(qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $never], qaHrLeaveAuthorizeFirst(...)))->toBe(['Scratch/ScratchHandler.php never asks for a permission']);
});

/**
 * A class that opens a transaction, with a closure body, a method set and a constructor the control supplies.
 */
function qaHrLeaveTransactional(string $closure, string $members = '', string $before = '', string $constructor = 'private readonly RequestRows $requests, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant'): string
{
    return qaHrLeaveHandler(
        "{$before}\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$closure}\n        }, 2);",
        $members,
        $constructor,
    );
}

it('reports a transaction that reads before it locks, never locks, or hides a read in a helper; and passes a lock first, also in a helper (L1)', function () {
    $lockFirst = qaHrLeaveTransactional("            \$this->locks->lock('x');\n            \$this->requests->byIdShared('y');");
    $readFirst = qaHrLeaveTransactional("            \$this->requests->byIdShared('y');\n            \$this->locks->lock('x');");
    $neverLocks = qaHrLeaveTransactional("            \$this->requests->byIdShared('y');");
    $helperLocks = qaHrLeaveTransactional("            \$this->open();\n            \$this->requests->byIdShared('y');", "    private function open(): void\n    {\n        \$this->locks->lock('x');\n    }\n");
    $helperReads = qaHrLeaveTransactional("            \$this->open();\n            \$this->locks->lock('x');", "    private function open(): void\n    {\n        \$this->requests->byIdShared('y');\n    }\n");
    $discovery = qaHrLeaveTransactional("            \$this->locks->lock('x');", '', "        \$found = \$this->requests->byIdUnlocked('x');");
    $twoReads = qaHrLeaveTransactional("            \$this->locks->lock('x');", '', "        \$a = \$this->requests->byIdUnlocked('x');\n        \$b = \$this->requests->activeUnlocked('x');");
    $lockingRead = qaHrLeaveTransactional("            \$this->locks->lock('x');", '', "        \$a = \$this->requests->byIdShared('x');");
    $lockEach = str_replace('->lock(', '->lockEach(', $lockFirst);

    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));

    expect($judge($lockFirst))->toBe([])
        ->and($judge($lockEach))->toBe([])
        ->and($judge($readFirst))->toBe(['Scratch/ScratchHandler.php::handle reads through [byIdShared] before it locks an employee'])
        ->and($judge($neverLocks))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($helperLocks))->toBe([])
        ->and($judge($helperReads))->toBe(['Scratch/ScratchHandler.php::handle reads through [byIdShared] before it locks an employee'])
        ->and($judge($discovery))->toBe([])
        ->and($judge($twoReads))->toHaveCount(1)
        ->and($judge($twoReads)[0])->toContain('more than once before its transaction')
        ->and($judge($lockingRead))->toBe(['Scratch/ScratchHandler.php::handle calls [byIdShared] before its transaction, and it is no plain discovery read']);
});

it('counts a read hidden in a private helper before the transaction, and a read through the ledger writer or the attendance door (L1)', function () {
    $lock = "            \$this->locks->lock('x');";
    $peek = "    private function peek(): void\n    {\n        \$this->requests->byIdUnlocked('x');\n    }\n";
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));

    // One discovery read in the handler and a second one inside a helper it calls: two reads, however the second is spelled.
    $hidden = qaHrLeaveTransactional($lock, $peek, "        \$a = \$this->requests->byIdUnlocked('x');\n        \$this->peek();");
    // Control: the helper alone is the one discovery read.
    $helperOnly = qaHrLeaveTransactional($lock, $peek, '        $this->peek();');
    // A helper that reads through a locking method is no discovery read, wherever it is called from.
    $lockingHelper = qaHrLeaveTransactional($lock, "    private function peek(): void\n    {\n        \$this->requests->byIdShared('x');\n    }\n", '        $this->peek();');

    expect($judge($hidden))->toHaveCount(1)
        ->and($judge($hidden)[0])->toContain('reads more than once before its transaction')
        ->and($judge($helperOnly))->toBe([])
        ->and($judge($lockingHelper))->toBe(['Scratch/ScratchHandler.php::handle calls [byIdShared] before its transaction, and it is no plain discovery read']);

    // The ledger writer and the attendance door are data: neither may run before the lock, and neither has a pure call.
    $ledger = qaHrLeaveTransactional("            \$this->ledger->figures('a', 'b', 1);\n            \$this->locks->lock('x');", '', '', 'private readonly LeaveLedger $ledger, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant');
    $door = qaHrLeaveTransactional("            \$this->locks->lock('x');", '', "        \$this->attendance->lockedDates('a', 'b', 'c');", 'private readonly AttendanceForLeave $attendance, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant');

    expect($judge($ledger))->toBe(['Scratch/ScratchHandler.php::handle reads through [figures] before it locks an employee'])
        ->and($judge($door))->toBe(['Scratch/ScratchHandler.php::handle calls [lockedDates] before its transaction, and it is no plain discovery read']);
});

it('reads a pure mapper by the type that carries it, and the same name on another type is a read (L1)', function () {
    $lock = "            \$this->locks->lock('x');";
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));
    $constructor = 'private readonly RequestRows $requests, private readonly TypeRows $types, private readonly BalanceRows $balances, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant';

    // A mapper on the gateway that has it, beside the one discovery read: pure.
    $mapper = qaHrLeaveTransactional($lock, '', "        \$found = \$this->requests->byIdUnlocked('x');\n        \$this->requests->fromDateOf(\$found);\n        \$this->requests->auditShape(\$found);", $constructor);
    // The right name on the wrong type: `fromDateOf` is the request gateway's, `auditShape` has no home on the balance gateway.
    $wrongType = qaHrLeaveTransactional($lock, '', "        \$this->types->fromDateOf('x');", $constructor);
    $noHome = qaHrLeaveTransactional($lock, '', "        \$this->balances->auditShape('x');", $constructor);
    // A real read named like a mapper's neighbour.
    $lookup = qaHrLeaveTransactional($lock, '', "        \$this->requests->activeForEmployeeInRangeShared('e', 'a', 'b');", $constructor);

    expect($judge($mapper))->toBe([])
        ->and($judge($wrongType))->toBe(['Scratch/ScratchHandler.php::handle calls [fromDateOf] before its transaction, and it is no plain discovery read'])
        ->and($judge($noHome))->toBe(['Scratch/ScratchHandler.php::handle calls [auditShape] before its transaction, and it is no plain discovery read'])
        ->and($judge($lookup))->toBe(['Scratch/ScratchHandler.php::handle calls [activeForEmployeeInRangeShared] before its transaction, and it is no plain discovery read']);
});

it('allows a plain read over a range that may be empty only after the employee lock, never before it and never as the discovery read (L1, W-1)', function () {
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));
    $constructor = 'private readonly RequestRows $requests, private readonly LedgerRows $entries, private readonly BalanceRows $balances, private readonly EmployeeLocks $locks, private readonly TenantConnection $tenant';
    $lock = "            \$this->locks->lock('x');";
    $reads = [
        'requests' => ['requests', "activeForEmployeeInRangeUnlocked('e', 'a', 'b')", 'activeForEmployeeInRangeUnlocked'],
        'ledger triple' => ['entries', "entriesOfTripleUnlocked('e', 't', 1)", 'entriesOfTripleUnlocked'],
        'entitlement' => ['entries', "hasEntitlementUnlocked('e', 't', 1)", 'hasEntitlementUnlocked'],
        'balance row' => ['balances', "ofTripleUnlocked('e', 't', 1)", 'ofTripleUnlocked'],
    ];

    foreach ($reads as $label => [$property, $call, $method]) {
        // After the lock, inside the transaction: sound.
        $after = qaHrLeaveTransactional("{$lock}\n            \$this->{$property}->{$call};", '', '', $constructor);
        // Before the lock, inside the transaction: the snapshot would start before the lock.
        $beforeLock = qaHrLeaveTransactional("            \$this->{$property}->{$call};\n{$lock}", '', '', $constructor);
        // Before the transaction, as the one discovery read it is named like: not allowed for these four.
        $discovery = qaHrLeaveTransactional($lock, '', "        \$found = \$this->{$property}->{$call};", $constructor);

        expect([$label => $judge($after)])->toBe([$label => []])
            ->and([$label => $judge($beforeLock)])->toBe([$label => ["Scratch/ScratchHandler.php::handle reads through [{$method}] before it locks an employee"]])
            ->and([$label => $judge($discovery)])->toBe([$label => ["Scratch/ScratchHandler.php::handle calls [{$method}] before its transaction, and it is a plain read that is sound only after the employee lock"]]);
    }

    // The same name on a gateway that has no such read stays the ordinary discovery read: the list is by type and method.
    $otherType = qaHrLeaveTransactional($lock, '', "        \$found = \$this->requests->entriesOfTripleUnlocked('e', 't', 1);", $constructor);

    expect($judge($otherType))->toBe([]);
});

it('takes a lock only from a property typed as an employee-lock helper, not from any `lock(` call (L1)', function () {
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));

    // A `lock(` on the request gateway is no employee lock; the same call on the helper is.
    $gatewayLock = qaHrLeaveTransactional("            \$this->requests->lock('x');\n            \$this->requests->byIdShared('y');");
    // A property typed as the standings contract takes the lock too.
    $standings = qaHrLeaveHandler(
        "        \$this->tenant->get()->transaction(function () use (\$command): void {\n            \$this->employees->lockStandingOf('x');\n            \$this->requests->byIdShared('y');\n        }, 2);",
        '',
        'private readonly RequestRows $requests, private readonly EmployeeStandings $employees, private readonly TenantConnection $tenant',
    );
    // A property named like a locker but typed as something else takes none.
    $wrongProperty = qaHrLeaveHandler(
        "        \$this->tenant->get()->transaction(function () use (\$command): void {\n            \$this->locks->lock('x');\n            \$this->requests->byIdShared('y');\n        }, 2);",
        '',
        'private readonly RequestRows $requests, private readonly RequestDayRows $locks, private readonly TenantConnection $tenant',
    );

    expect($judge($gatewayLock))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($standings))->toBe([])
        ->and($judge($wrongProperty))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee']);
});

it('exempts a class from the lock by property only: it holds no lock and starts on the leave-type gateway (L1)', function () {
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $source], qaHrLeaveLockFirst(...));
    $writer = static fn (string $constructor, string $first, string $before = ''): string => qaHrLeaveHandler(
        "{$before}\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$first}\n        }, 2);",
        '',
        $constructor,
    );

    $types = 'private readonly TypeRows $rows, private readonly RequestRows $requests, private readonly TenantConnection $tenant';
    $startsOnType = $writer($types, "            \$this->rows->liveForUpdate('x');\n            \$this->requests->countByTypeShared('x');");
    $startsOnRequests = $writer($types, "            \$this->requests->countByTypeShared('x');\n            \$this->rows->liveForUpdate('x');");
    $readsBefore = $writer($types, "            \$this->rows->liveForUpdate('x');", "        \$this->rows->liveByIdUnlocked('x');");
    // The same class with the ledger writer or the attendance door added is no longer a type writer, and it never locks.
    $withLedger = $writer($types.', private readonly LeaveLedger $ledger', "            \$this->rows->liveForUpdate('x');");
    $withDoor = $writer($types.', private readonly AttendanceForLeave $attendance', "            \$this->rows->liveForUpdate('x');");
    // A type writer that also holds the employee-lock helper is judged as a locking class: it must lock first.
    $locking = $writer($types.', private readonly EmployeeLocks $locks', "            \$this->rows->liveForUpdate('x');\n            \$this->locks->lock('e');");

    expect($judge($startsOnType))->toBe([])
        ->and($judge($startsOnRequests))->toBe(['Scratch/ScratchHandler.php::handle is exempt from the employee lock and its first data call is not on the leave-type gateway'])
        ->and($judge($readsBefore))->toBe(['Scratch/ScratchHandler.php::handle is exempt from the employee lock and still reads before its transaction'])
        ->and($judge($withLedger))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($withDoor))->toBe(['Scratch/ScratchHandler.php::handle opens a transaction that never locks an employee'])
        ->and($judge($locking))->toBe(['Scratch/ScratchHandler.php::handle reads through [liveForUpdate] before it locks an employee']);
});

it('requires a type writer to start on the type row\'s FOR UPDATE read, and lets only the creator start on the read by code (L1, conformance)', function () {
    $judgeAt = static fn (string $path, string $source): array => qaHrLeavePlanted([$path => $source], qaHrLeaveLockFirst(...));
    $writer = static fn (string $first): string => qaHrLeaveHandler(
        "\n        \$this->tenant->get()->transaction(function () use (\$command): void {\n{$first}\n        }, 2);",
        '',
        'private readonly TypeRows $rows, private readonly RequestRows $requests, private readonly TenantConnection $tenant',
    );
    $scratch = 'Scratch/ScratchHandler.php';
    $creator = 'Features/CreateLeaveType/CreateLeaveTypeHandler.php';
    $message = static fn (string $path): string => "{$path}::handle is exempt from the employee lock and its first data call is not the leave type's FOR UPDATE read (the creator alone may read by code)";

    $forUpdate = $writer("            \$this->rows->liveForUpdate('x');");
    $byCode = $writer("            \$this->rows->byCodeShared('x');");
    // On the type gateway, but not the locking read: a shared read of the row, a plain read, a read by id of any state.
    $shared = $writer("            \$this->rows->liveByIdShared('x');\n            \$this->rows->liveForUpdate('x');");
    $any = $writer("            \$this->rows->anyByIdShared('x');\n            \$this->rows->liveForUpdate('x');");
    $plain = $writer("            \$this->rows->liveByIdUnlocked('x');\n            \$this->rows->liveForUpdate('x');");
    // The right call after the wrong one does not count: it is the first that is judged.
    $lateLock = $writer("            \$this->rows->byCodeShared('x');\n            \$this->rows->liveForUpdate('x');");

    expect($judgeAt($scratch, $forUpdate))->toBe([])
        ->and($judgeAt($creator, $forUpdate))->toBe([])
        // The read by code starts the creator only: the same call in any other type writer is reported.
        ->and($judgeAt($creator, $byCode))->toBe([])
        ->and($judgeAt($scratch, $byCode))->toBe([$message($scratch)])
        ->and($judgeAt('Features/UpdateLeaveType/UpdateLeaveTypeHandler.php', $byCode))->toBe([$message('Features/UpdateLeaveType/UpdateLeaveTypeHandler.php')])
        ->and($judgeAt($scratch, $shared))->toBe([$message($scratch)])
        ->and($judgeAt($scratch, $any))->toBe([$message($scratch)])
        ->and($judgeAt($scratch, $plain))->toBe([$message($scratch)])
        ->and($judgeAt($creator, $shared))->toBe([$message($creator)])
        ->and($judgeAt($scratch, $lateLock))->toBe([$message($scratch)]);
});

it('reports a terminal read, a table and DB:: in a slice, and passes the connection accessor and a config read (L3)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class ScratchHandler\n{\n    public function handle(): void\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrLeavePlanted(['Scratch/ScratchHandler.php' => $slice($line)], qaHrLeaveNoReadsOfTheirOwn(...));

    expect($judge('$x = $this->tenant->get()->transaction(fn () => 1);'))->toBe([])
        ->and($judge("\$x = \$this->config->get('hr.page_size');"))->toBe([])
        ->and($judge("\$x = \$this->rows->byIdUnlocked('a');"))->toBe([])
        ->and($judge("\$x = \$query->where('a', 1)->first();"))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge('$x = $query->count();'))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge("\$x = \$this->tenant->get()->table('leave_types');"))->toBe(['Scratch/ScratchHandler.php'])
        ->and($judge("\$x = DB::table('leave_types');"))->toBe(['Scratch/ScratchHandler.php']);
});

it('reports a literal of 0.5, 7 or 366, and passes 0, 1, -1, a constant and a number inside a string (N1)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrLeavePlanted(['Scratch/Scratch.php' => $slice($line)], qaHrLeaveLiterals(...));

    expect($judge('return 0.5;'))->toHaveCount(1)
        ->and($judge('return 0.5;')[0])->toContain('[0.5]')
        ->and($judge('return $days > 7;'))->toHaveCount(1)
        ->and($judge('return [7, 366];'))->toHaveCount(2)
        ->and($judge('return 0x10;'))->toHaveCount(1)
        ->and($judge('return [0, 1, -1, 0.0, 1.0];'))->toBe([])
        // A number that is the value of a named constant is its name; the same number written in a body is not.
        ->and(qaHrLeavePlanted(['Scratch/Scratch.php' => "<?php\nfinal class Scratch\n{\n    private const PARTS = 2;\n\n    public const LIMIT = 366;\n}\n"], qaHrLeaveLiterals(...)))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch/Scratch.php' => "<?php\nfinal class Scratch\n{\n    private const PARTS = 2;\n\n    public function run(): int\n    {\n        return 7;\n    }\n}\n"], qaHrLeaveLiterals(...)))->toHaveCount(1)
        ->and($judge("return 'at most 366 days, 7 of them';"))->toBe([])
        ->and($judge('return LeaveLimits::REQUEST_SPAN_MAX;'))->toBe([]);
});

it('reports a table of another module or of attendance named in leave, and one of ours named elsewhere, and passes prose (T1, T2)', function () {
    $named = static fn (string $string): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        return {$string};\n    }\n}\n";

    foreach (QA_HR_LEAVE_FOREIGN as $table) {
        expect(qaHrLeavePlanted(['Scratch.php' => $named("DB::table('{$table}')")], qaHrLeaveForeignTables(...)))->toHaveCount(1, $table);
    }

    foreach (QA_HR_LEAVE_TABLES as $table) {
        expect(qaHrLeavePlanted(['Scratch.php' => $named("DB::table('{$table}')")], static fn (string $directory): array => qaHrLeaveNamedElsewhere([$directory])))->toHaveCount(1, $table);
    }

    expect(qaHrLeavePlanted(['Scratch.php' => $named("'select * from employees where id = ?'")], qaHrLeaveForeignTables(...)))->toHaveCount(1)
        ->and(qaHrLeavePlanted(['Scratch.php' => $named("'update attendance_days set is_locked = 1'")], qaHrLeaveForeignTables(...)))->toHaveCount(1)
        ->and(qaHrLeavePlanted(['Scratch.php' => $named("'The employees may take leave; at most 500 employees; two requests overlap'")], qaHrLeaveForeignTables(...)))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch.php' => $named("'Two requests overlap, and balances differ'")], static fn (string $directory): array => qaHrLeaveNamedElsewhere([$directory])))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch.php' => $named('$this->employees')], qaHrLeaveForeignTables(...)))->toBe([])
        // A permission group named like a table, and an array key, are prose: the rule reads how a string is used.
        ->and(qaHrLeavePlanted(['Scratch.php' => $named("['leave_balances', 'employees' => 1]")], static fn (string $directory): array => [...qaHrLeaveNamedElsewhere([$directory]), ...qaHrLeaveForeignTables($directory)]))->toBe([])
        ->and(qaHrLeavePlanted(['Scratch.php' => $named('$schema->hasTable(\'leave_requests\')')], static fn (string $directory): array => qaHrLeaveNamedElsewhere([$directory])))->toHaveCount(1);
});

it('reports a leave table named outside its gateway, an update or a delete of an append-only table, and a write of the ledger from outside the ledger writer (P1)', function () {
    $gateway = static fn (string $class, string $body): string => "<?php\nfinal class {$class}\n{\n    public function run(): mixed\n    {\n        {$body}\n    }\n}\n";
    $judge = static fn (array $files): array => qaHrLeavePlanted($files, qaHrLeaveOwnTables(...));
    $clean = [
        'Rows/TypeRows.php' => $gateway('TypeRows', "return \$this->tenant->table('leave_types');"),
        'Rows/RequestRows.php' => $gateway('RequestRows', "return \$this->tenant->table('leave_requests');"),
        'Rows/RequestDayRows.php' => $gateway('RequestDayRows', "return \$this->tenant->table('leave_request_days')->join('leave_requests', 'a', 'b')->join('leave_types', 'c', 'd');"),
        'Rows/LedgerRows.php' => $gateway('LedgerRows', "return \$this->tenant->table('leave_ledger_entries')->insert([]);"),
        'Rows/BalanceRows.php' => $gateway('BalanceRows', "return \$this->tenant->table('leave_balances')->update([]);"),
    ];

    expect($judge($clean))->toBe([])
        // A leave table named in the wrong gateway, and in a slice.
        ->and($judge([...$clean, 'Rows/TypeRows.php' => $gateway('TypeRows', "return \$this->tenant->table('leave_balances');")]))->toHaveCount(1)
        ->and($judge([...$clean, 'Features/X/XHandler.php' => $gateway('XHandler', "return \$this->tenant->table('leave_requests');")]))->toHaveCount(1)
        // The day rows' join may name the two tables; the request gateway may not name the day rows.
        ->and($judge([...$clean, 'Rows/RequestRows.php' => $gateway('RequestRows', "return \$this->tenant->table('leave_request_days');")]))->toHaveCount(1)
        // An append-only table changed, and a balance row deleted.
        ->and($judge([...$clean, 'Rows/LedgerRows.php' => $gateway('LedgerRows', "return \$this->tenant->table('leave_ledger_entries')->where('id', 1)->update(['note' => 'x']);")]))->toBe(['Rows/LedgerRows.php calls ->update('])
        ->and($judge([...$clean, 'Rows/LedgerRows.php' => $gateway('LedgerRows', "return \$this->tenant->table('leave_ledger_entries')->delete();")]))->toBe(['Rows/LedgerRows.php calls ->delete('])
        ->and($judge([...$clean, 'Rows/RequestDayRows.php' => $gateway('RequestDayRows', "return \$this->tenant->table('leave_request_days')->delete();")]))->toBe(['Rows/RequestDayRows.php calls ->delete('])
        ->and($judge([...$clean, 'Rows/BalanceRows.php' => $gateway('BalanceRows', "return \$this->tenant->table('leave_balances')->delete();")]))->toBe(['Rows/BalanceRows.php calls ->delete('])
        // The ledger writer is the only caller of the two gateways' writes; any other class, by the property's type, is reported.
        ->and($judge([...$clean, 'Balances/LeaveLedger.php' => "<?php\nfinal class LeaveLedger\n{\n    public function __construct(private readonly LedgerRows \$ledger, private readonly BalanceRows \$balances) {}\n\n    public function post(): void\n    {\n        \$this->ledger->insert([]);\n        \$this->balances->update('x', []);\n    }\n}\n"]))->toBe([])
        ->and($judge([...$clean, 'Features/X/XHandler.php' => "<?php\nfinal class XHandler\n{\n    public function __construct(private readonly LedgerRows \$entries) {}\n\n    public function handle(): void\n    {\n        \$this->entries->insert([]);\n    }\n}\n"]))->toBe(['Features/X/XHandler.php writes through [LedgerRows]: $this->entries->insert('])
        ->and($judge([...$clean, 'Features/X/XHandler.php' => "<?php\nfinal class XHandler\n{\n    public function __construct(private readonly BalanceRows \$cache) {}\n\n    public function handle(): void\n    {\n        \$this->cache->update('x', []);\n    }\n}\n"]))->toBe(['Features/X/XHandler.php writes through [BalanceRows]: $this->cache->update('])
        // A read through the same property, and a write on another gateway, are not the ledger being written.
        ->and($judge([...$clean, 'Features/X/XHandler.php' => "<?php\nfinal class XHandler\n{\n    public function __construct(private readonly LedgerRows \$entries, private readonly TypeRows \$types) {}\n\n    public function handle(): void\n    {\n        \$this->entries->byIdShared('x');\n        \$this->types->update('x', []);\n    }\n}\n"]))->toBe([])
        ->and($judge(['Rows/TypeRows.php' => $clean['Rows/TypeRows.php']]))->toContain('Rows/LedgerRows.php is missing');
});

it('reports an import of an attendance gateway or of a helper outside the list, and passes the one door and the listed helpers (I1)', function () {
    $imports = static fn (string ...$uses): string => "<?php\nnamespace Flexipos\\Hr\\Leave\\Rules;\n".implode("\n", array_map(static fn (string $use): string => "use {$use};", $uses))."\nfinal class Scratch {}\n";
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch.php' => $source], qaHrLeaveAttendanceImports(...));

    expect($judge($imports(...QA_HR_LEAVE_ATTENDANCE_IMPORTS)))->toBe([])
        ->and($judge($imports('Flexipos\\Hr\\Attendance\\Rows\\DayRows')))->toBe(['Scratch.php imports [Flexipos\\Hr\\Attendance\\Rows\\DayRows]', 'Scratch.php names an attendance gateway: Flexipos\\Hr\\Attendance\\Rows\\'])
        ->and($judge($imports('Flexipos\\Hr\\Attendance\\Days\\ShiftResolver')))->toBe(['Scratch.php imports [Flexipos\\Hr\\Attendance\\Days\\ShiftResolver]'])
        ->and($judge($imports('Flexipos\\Hr\\Attendance\\Support\\AttendanceLimits')))->toBe(['Scratch.php imports [Flexipos\\Hr\\Attendance\\Support\\AttendanceLimits]'])
        ->and($judge($imports('Flexipos\\Hr\\Support\\Authorize')))->toBe([]);
});

it('reports a write of free text through a gateway that does not wrap its failure, and passes the wrapped ones (W1)', function () {
    $wrapped = static fn (string $class, string $method): string => "<?php\nfinal class {$class}\n{\n    public function {$method}(array \$row): void\n    {\n        try {\n            \$this->query()->{$method}(\$row);\n        } catch (QueryException \$failure) {\n            throw LeaveWriteFailed::from(\$failure, 't', '{$method}');\n        }\n    }\n}\n";
    $bare = static fn (string $class, string $method): string => "<?php\nfinal class {$class}\n{\n    public function {$method}(array \$row): void\n    {\n        \$this->query()->{$method}(\$row);\n    }\n}\n";
    $handler = static fn (string $type, string $call): string => "<?php\nfinal class XHandler\n{\n    public function __construct(private readonly {$type} \$rows) {}\n\n    public function handle(): void\n    {\n        {$call}\n    }\n}\n";
    $judge = static fn (array $files): array => qaHrLeavePlanted($files, qaHrLeaveFreeTextWrites(...));
    $gateways = [
        'Rows/RequestRows.php' => "<?php\nfinal class RequestRows\n{\n    public function insert(array \$row): void\n    {\n        try {\n            \$this->query()->insert(\$row);\n        } catch (QueryException \$failure) {\n            throw LeaveWriteFailed::from(\$failure, 'leave_requests', 'insert');\n        }\n    }\n\n    public function update(string \$id, array \$changes): void\n    {\n        try {\n            \$this->query()->update(\$changes);\n        } catch (QueryException \$failure) {\n            throw LeaveWriteFailed::from(\$failure, 'leave_requests', 'update');\n        }\n    }\n}\n",
        'Rows/LedgerRows.php' => $wrapped('LedgerRows', 'insert'),
    ];

    expect($judge($gateways))->toBe([])
        // An insert or an update that lets the framework's exception, with its bound statement, escape.
        ->and($judge([...$gateways, 'Rows/LedgerRows.php' => $bare('LedgerRows', 'insert')]))->toBe(['Rows/LedgerRows.php::insert binds free text and does not wrap its failure in LeaveWriteFailed'])
        ->and($judge([...$gateways, 'Rows/RequestRows.php' => str_replace('LeaveWriteFailed::from', 'rethrow', $gateways['Rows/RequestRows.php'])]))->toHaveCount(2)
        ->and($judge(['Rows/LedgerRows.php' => $wrapped('LedgerRows', 'insert')]))->toContain('Rows/RequestRows.php::insert is missing')
        // A handler that writes a note through a gateway that does not wrap, and through one that does.
        ->and($judge([...$gateways, 'Features/X/XHandler.php' => $handler('TypeRows', "\$this->rows->update('x', ['note' => \$n]);")]))->toBe(['Features/X/XHandler.php writes free text through [TypeRows]::update, which does not wrap its failure'])
        ->and($judge([...$gateways, 'Features/X/XHandler.php' => $handler('BalanceRows', "\$this->rows->insert(['decision_note' => \$n]);")]))->toBe(['Features/X/XHandler.php writes free text through [BalanceRows]::insert, which does not wrap its failure'])
        ->and($judge([...$gateways, 'Features/X/XHandler.php' => $handler('RequestRows', "\$this->rows->update('x', ['status' => 'a', 'cancel_note' => \$n]);")]))->toBe([])
        ->and($judge([...$gateways, 'Features/X/XHandler.php' => $handler('LedgerRows', "\$this->rows->insert(['note' => \$n]);")]))->toBe([])
        // A write on an unwrapped gateway that binds no free text is not W1's business.
        ->and($judge([...$gateways, 'Features/X/XHandler.php' => $handler('TypeRows', "\$this->rows->update('x', ['name' => \$n]);")]))->toBe([]);
});

it('reports a clock of its own and a date with no zone, and passes the injected clock, an @ timestamp and a named zone (C1)', function () {
    $slice = static fn (string $line): string => "<?php\nfinal class Scratch\n{\n    public function run(): mixed\n    {\n        {$line}\n    }\n}\n";
    $judge = static fn (string $line): array => qaHrLeavePlanted(['Scratch.php' => $slice($line)], qaHrLeaveTime(...));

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
        ->and($judge('return WallClock::businessDate($now, $zone);'))->toBe([]);
});

it('reports a contract that imports an implementation or calls a facade or a helper (B1)', function () {
    $contract = static fn (string $use, string $body): string => "<?php\nnamespace Flexipos\\Contracts\\Hr;\n{$use}\ninterface Scratch\n{\n    {$body}\n}\n";
    $judge = static fn (string $source): array => qaHrLeavePlanted(['Scratch.php' => $source], qaHrLeaveContractsPure(...));

    expect($judge($contract('use Flexipos\\Contracts\\Access\\EmployeeStanding;', 'public function run(): void;')))->toBe([])
        ->and($judge($contract('use InvalidArgumentException;', 'public function run(): void;')))->toBe([])
        ->and($judge($contract('use Flexipos\\Hr\\Leave\\Rows\\RequestRows;', 'public function run(): void;')))->toHaveCount(1)
        ->and($judge($contract('use Illuminate\\Support\\Facades\\DB;', 'public function run(): void;')))->toHaveCount(1)
        ->and($judge($contract('', 'public const X = config("a");')))->toHaveCount(1);
});
