<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-045 plan step 12 - the two doors between leave and attendance (AC-6,
| AC-20 scan, AC-33 source half, AC-48 construction), written by dev,
| qa-accountable
|--------------------------------------------------------------------------
|
| Reads code only (comments removed through `SourceRules::codeOnly`): the words
| these rules name appear in docblocks on purpose. The logic is copied from
| `QaHrLeaveSourceRulesTest` under its own prefix, `qaHrDoor`: that file's
| helpers are global functions in a test file, so calling them from here would
| depend on which file Pest loads first. A fix to one copy must be made to the
| other until the follow-up that folds them into one helper file (FP-470 family).
|
| THE TWO DOORS
|
|   attendance into leave   `Leave\Days\LeaveForAttendance` (+ `LeaveDayFact`):
|                           the one read of leave attendance may make;
|   leave into attendance   `Attendance\Days\AttendanceForLeave::refreshDays`:
|                           the one write leave may make to attendance.
|
| WHAT EACH RULE COVERS
|
|   D1  the only `Flexipos\Hr\Leave\` imports under `packages/hr/src/Attendance`
|       are `Leave\Days\LeaveForAttendance` and `Leave\Days\LeaveDayFact`, in
|       exactly `Days/DayRecalculator.php`, `Days/DayRebuilder.php` and
|       `Payroll/DatabasePayrollAttendance.php`; calls on a property typed
|       `LeaveForAttendance` are only `factsOf` and `employeesWithLeave`;
|   D2  `Leave/Days/LeaveForAttendance.php` calls only the two plain gateway
|       methods, and those two method bodies hold no `lockForUpdate(`,
|       `sharedLock(` or `lock(`: the leave read is plain (AC-48);
|   D3  no leave table named in `Attendance`, and no attendance table named in
|       `Leave` (AC-6);
|   D4  under `Leave`, calls on a property typed `AttendanceForLeave` are only
|       `rosteredDates`, `lockedDates` and `refreshDays`; `refreshDays` is
|       called only from the three handlers that decide approved leave, once
|       each, inside the transaction closure, after the employee lock and the
|       request's status update and before the audit row, and by no other
|       handler (AC-28, AC-30, AC-48);
|   D5  `AttendanceForLeave::refreshDays` reaches day rows only through
|       `DayRecalculator::refreshForLeave`, and every call it makes is on a
|       closed list by collaborator type and exact method (the recalculator's
|       `context`, `leaveByDate` and `refreshForLeave`, the rebuilder's
|       `rosteredDates`, the connection's `get`): the rebuild is not on it;
|       `DayRows::removeIfUnlocked` is called only from
|       `DayRecalculator::refreshForLeave`, and the one `->delete(` of `DayRows`
|       is its body (AC-33);
|   D6  every call in `refreshForLeave` (its leave read and the range read read
|       in place) is on a closed list by collaborator type and **exact method**:
|       a name that only ends `Unlocked` is not a plain read, and the one
|       conditional delete is listed by name; D6b: `writeDay` and its helpers
|       call only the closed writer list (the shift, the effective punches, the
|       row write, the reaction), a type or method not on it is refused, and it
|       hands the reactor the plain flag of its caller (AC-48);
|   D7  `Attendance/Rules/Thresholds.php`, `Attendance/Rules/OvertimeReaction.php`
|       and `Attendance/Days/OvertimeReactor.php` name no identifier containing
|       `leave` other than the early-leave field names (AC-20).
|
| Every rule is a function of a source directory (`packages/hr/src` or a planted
| copy of its shape), so each control runs the same function over planted files
| in a fresh temporary directory: a rule that has only ever seen the real tree is
| not known to see a violation. The scope proof prints the files each rule reads
| and asserts the list is what the plan pins.
|
| Honest limit: a rule over text is not the run-time lock. `HrLeaveEngineTest`
| (held under ENGINE_HOLD) is the run-time proof. No child process is spawned.
*/

/** The five tables leave adds. */
const QA_HR_DOOR_LEAVE_TABLES = ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'];

/** The seven tables attendance adds. */
const QA_HR_DOOR_ATTENDANCE_TABLES = ['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'];

/** The only leave classes attendance may import, and the three attendance files that may import them. */
const QA_HR_DOOR_ALLOWED_IMPORTS = ['Flexipos\\Hr\\Leave\\Days\\LeaveForAttendance', 'Flexipos\\Hr\\Leave\\Days\\LeaveDayFact'];

const QA_HR_DOOR_IMPORTING_FILES = ['Attendance/Days/DayRebuilder.php', 'Attendance/Days/DayRecalculator.php', 'Attendance/Payroll/DatabasePayrollAttendance.php'];

/** The three handlers that decide approved leave and so refresh days. */
const QA_HR_DOOR_REFRESHING_HANDLERS = ['Leave/Features/ApproveLeave/ApproveLeaveHandler.php', 'Leave/Features/CancelLeave/CancelLeaveHandler.php', 'Leave/Features/RevokeLeave/RevokeLeaveHandler.php'];

/** The calls on a leave read and on the attendance door. */
const QA_HR_DOOR_READ_CALLS = ['factsOf', 'employeesWithLeave'];

const QA_HR_DOOR_ATTENDANCE_CALLS = ['rosteredDates', 'lockedDates', 'refreshDays'];

/*
 * Three closed lists of "what this code may call", each by the collaborator's type and the exact method. Anything not
 * in a list is refused: a property of a type that is not listed, a listed type with a method that is not listed, and a
 * property with no type at all. A name that merely ends `Unlocked` is not a plain read (S-1): `removeIfUnlocked` is the
 * one conditional delete and is listed by name.
 */

/** What `refreshForLeave`, its plain leave read and the range read may call. */
const QA_HR_DOOR_REFRESH_CALLS = [
    'DayRows' => ['lockStateOfDateUnlocked', 'removeIfUnlocked'],
    'PunchRows' => ['forDateUnlocked'],
    'OvertimeRows' => ['anyNamingDayUnlocked'],
    'LeaveForAttendance' => ['factsOf'],
];

/** What the one writer (`writeDay`, `store`, `firstBranchOf`) may call: the shift, the effective punches, the row write, the reaction. */
const QA_HR_DOOR_WRITER_CALLS = [
    'ShiftResolver' => ['forDate'],
    'PunchRows' => ['effectivePunches', 'punchOf'],
    'DayRows' => ['insert', 'update'],
    'OvertimeReactor' => ['react'],
];

/** What `AttendanceForLeave::refreshDays` may call: the recalculator's three entries, the owed-dates read and the connection getter. */
const QA_HR_DOOR_DOOR_CALLS = [
    'DayRecalculator' => ['context', 'leaveByDate', 'refreshForLeave'],
    'DayRebuilder' => ['rosteredDates'],
    'TenantConnection' => ['get'],
];

function qaHrDoorRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaHrDoorRealPath(string $relative): string
{
    $real = realpath(qaHrDoorRoot().'/'.$relative);

    if ($real === false) {
        throw new \RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not empty it.");
    }

    return $real;
}

function qaHrDoorTempDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_hr_door_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaHrDoorDeleteDirectory(string $directory): void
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
function qaHrDoorPlanted(array $files, callable $rule): array
{
    $directory = qaHrDoorTempDirectory();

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
        qaHrDoorDeleteDirectory($directory);
    }
}

/**
 * Every PHP file under a directory, code only (comments removed, strings kept), by path relative to it.
 *
 * @return array<string, string>
 */
function qaHrDoorCode(string $directory): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        $files[str_replace('\\', '/', $file->getRelativePathname())] = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
    }

    ksort($files);

    return $files;
}

/**
 * The text between a method's braces, by name, for every method of a file (brace matching over tokens).
 *
 * @return array<string, string>
 */
function qaHrDoorMethods(string $code): array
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
 * The constructor-promoted properties of a class, by property name, with the short name of the type.
 *
 * @return array<string, string>
 */
function qaHrDoorProperties(string $code): array
{
    preg_match_all('/(?:private|protected|public)\s+(?:readonly\s+)?\??\\\\?(?:[A-Za-z0-9_]+\\\\)*([A-Za-z0-9_]+)\s+\$(\w+)/', $code, $found, PREG_SET_ORDER);

    $properties = [];

    foreach ($found as $match) {
        $properties[$match[2]] = $match[1];
    }

    return $properties;
}

/**
 * The calls `$this->property->method(` in a text, as [property, method, offset], in order.
 *
 * @return list<array{0: string, 1: string, 2: int}>
 */
function qaHrDoorCalls(string $text): array
{
    preg_match_all('/\$this->(\w+)->(\w+)\(/', $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

    return array_map(static fn (array $match): array => [$match[1][0], $match[2][0], $match[0][1]], $found);
}

/**
 * The body of the first closure that follows `->transaction(`, by brace matching.
 */
function qaHrDoorTransactionBody(string $code): string
{
    $start = strpos($code, '->transaction(');

    if ($start === false || preg_match('/\bfunction\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?(?::\s*\w+\s*)?\{/', $code, $found, PREG_OFFSET_CAPTURE, $start) !== 1) {
        return '';
    }

    $open = $found[0][1] + strlen($found[0][0]) - 1;
    $depth = 0;
    $length = strlen($code);

    for ($i = $open; $i < $length; $i++) {
        if ($code[$i] === '{') {
            $depth++;
        } elseif ($code[$i] === '}') {
            $depth--;

            if ($depth === 0) {
                return substr($code, $open + 1, $i - $open - 1);
            }
        }
    }

    return '';
}

/**
 * D1: the leave classes attendance imports, where, and the calls it makes on the leave read.
 *
 * @return list<string>
 */
function qaHrDoorD1(string $src): array
{
    $found = [];

    foreach (qaHrDoorCode($src) as $relative => $code) {
        if (! str_starts_with($relative, 'Attendance/')) {
            continue;
        }

        preg_match_all('/^use\s+(Flexipos\\\\Hr\\\\Leave\\\\[^;\s]+)\s*;/m', $code, $imports);

        foreach ($imports[1] as $import) {
            if (! in_array($import, QA_HR_DOOR_ALLOWED_IMPORTS, true)) {
                $found[] = "{$relative} imports [{$import}]";
            } elseif (! in_array($relative, QA_HR_DOOR_IMPORTING_FILES, true)) {
                $found[] = "{$relative} imports [{$import}] and is not one of the three files that may";
            }
        }

        // Anything else naming the leave namespace in code (a fully qualified use, a new, a static call).
        $withoutUses = (string) preg_replace('/^use\s+[^;]+;/m', '', $code);

        if (preg_match('/Flexipos\\\\Hr\\\\Leave\\\\/', $withoutUses) === 1) {
            $found[] = "{$relative} names the leave namespace outside a use";
        }

        $properties = qaHrDoorProperties($code);

        foreach (qaHrDoorCalls($code) as [$property, $method]) {
            if (($properties[$property] ?? '') === 'LeaveForAttendance' && ! in_array($method, QA_HR_DOOR_READ_CALLS, true)) {
                $found[] = "{$relative} calls [{$method}] on the leave read";
            }
        }
    }

    return $found;
}

/**
 * The files D1 pins: those that import a leave class.
 *
 * @return list<string>
 */
function qaHrDoorImportingFiles(string $src): array
{
    $files = [];

    foreach (qaHrDoorCode($src) as $relative => $code) {
        if (str_starts_with($relative, 'Attendance/') && preg_match('/^use\s+Flexipos\\\\Hr\\\\Leave\\\\/m', $code) === 1) {
            $files[] = $relative;
        }
    }

    return $files;
}

/**
 * D2: the leave read calls only its two plain gateway methods, and those two bodies hold no lock.
 *
 * @return list<string>
 */
function qaHrDoorD2(string $src): array
{
    $files = qaHrDoorCode($src);
    $found = [];
    $read = $files['Leave/Days/LeaveForAttendance.php'] ?? null;

    if ($read === null) {
        return ['Leave/Days/LeaveForAttendance.php is missing'];
    }

    $allowed = ['days' => 'approvedFactsOfEmployeeInRangeUnlocked', 'requests' => 'employeesWithApprovedInRangeUnlocked'];

    foreach (qaHrDoorCalls($read) as [$property, $method]) {
        if (($allowed[$property] ?? null) !== $method) {
            $found[] = "LeaveForAttendance calls [{$property}->{$method}]";
        }
    }

    foreach (['Leave/Rows/RequestDayRows.php' => 'approvedFactsOfEmployeeInRangeUnlocked', 'Leave/Rows/RequestRows.php' => 'employeesWithApprovedInRangeUnlocked'] as $file => $method) {
        $body = qaHrDoorMethods($files[$file] ?? '')[$method] ?? null;

        if ($body === null) {
            $found[] = "{$file} has no method [{$method}]";

            continue;
        }

        foreach (['lockForUpdate(', 'sharedLock(', 'lock('] as $needle) {
            if (str_contains($body, $needle)) {
                $found[] = "{$file} {$method} holds [{$needle}]";
            }
        }
    }

    return $found;
}

/**
 * D3: a leave table named in attendance, or an attendance table named in leave (a table is a quoted name or a `table(` argument).
 *
 * @return list<string>
 */
function qaHrDoorD3(string $src): array
{
    $found = [];

    foreach (qaHrDoorCode($src) as $relative => $code) {
        $foreign = match (true) {
            str_starts_with($relative, 'Attendance/') => QA_HR_DOOR_LEAVE_TABLES,
            str_starts_with($relative, 'Leave/') => QA_HR_DOOR_ATTENDANCE_TABLES,
            default => [],
        };

        foreach ($foreign as $table) {
            if (preg_match('/[\'"`]'.$table.'[\'"`\s.]|\b'.$table.'\b\s*(?:as\b|where\b|set\b)/i', $code) === 1) {
                $found[] = "{$relative} names [{$table}]";
            }
        }
    }

    return $found;
}

/**
 * D4: the door's calls under leave, and where the refresh sits inside each deciding handler's transaction.
 *
 * @return list<string>
 */
function qaHrDoorD4(string $src): array
{
    $found = [];
    $seen = [];

    foreach (qaHrDoorCode($src) as $relative => $code) {
        if (! str_starts_with($relative, 'Leave/')) {
            continue;
        }

        $properties = qaHrDoorProperties($code);
        $doorCalls = [];

        foreach (qaHrDoorCalls($code) as [$property, $method]) {
            if (($properties[$property] ?? '') !== 'AttendanceForLeave') {
                continue;
            }

            if (! in_array($method, QA_HR_DOOR_ATTENDANCE_CALLS, true)) {
                $found[] = "{$relative} calls [{$method}] on the attendance door";
            }

            if ($method === 'refreshDays') {
                $doorCalls[] = $method;
            }
        }

        $isDeciding = in_array($relative, QA_HR_DOOR_REFRESHING_HANDLERS, true);

        if (! $isDeciding) {
            if ($doorCalls !== []) {
                $found[] = "{$relative} calls refreshDays and does not decide approved leave";
            }

            continue;
        }

        $seen[] = $relative;
        $body = qaHrDoorTransactionBody($code);
        $helpers = qaHrDoorMethods($code);
        $calls = preg_match_all('/\$this->refreshDays\(/', $body);

        if ($calls !== 1) {
            $found[] = "{$relative} calls its refresh helper {$calls} times inside the transaction, not once";
        }

        if (count($doorCalls) !== 1 || ! isset($helpers['refreshDays']) || ! str_contains($helpers['refreshDays'], '->refreshDays(')) {
            $found[] = "{$relative} must reach the door once, in its private refreshDays helper";
        }

        // The order inside the closure: the employee lock, the status update, the refresh, the audit row.
        $lock = strpos($body, '$this->locks->lock(');
        $update = strpos($body, '$this->requests->update(');
        $refresh = strpos($body, '$this->refreshDays(');
        $audit = strpos($body, '$this->audit->record(');

        if ($lock === false || $update === false || $refresh === false || $audit === false) {
            $found[] = "{$relative} lacks one of the lock, the status update, the refresh or the audit row in its transaction";
        } elseif (! ($lock < $update && $update < $refresh && $refresh < $audit)) {
            $found[] = "{$relative} orders its transaction wrongly: the refresh must follow the lock and the status update and precede the audit row";
        }
    }

    foreach (QA_HR_DOOR_REFRESHING_HANDLERS as $handler) {
        if (! in_array($handler, $seen, true) && is_file($src.'/'.$handler)) {
            $found[] = "{$handler} was not read";
        }
    }

    return $found;
}

/**
 * D5: the refresh reaches day rows only through `refreshForLeave`, and the one deletion is called from it alone.
 *
 * @return list<string>
 */
function qaHrDoorD5(string $src): array
{
    $files = qaHrDoorCode($src);
    $found = [];

    $door = qaHrDoorMethods($files['Attendance/Days/AttendanceForLeave.php'] ?? '')['refreshDays'] ?? null;

    if ($door === null) {
        $found[] = 'AttendanceForLeave has no refreshDays';
    } else {
        $properties = qaHrDoorProperties($files['Attendance/Days/AttendanceForLeave.php']);

        foreach (qaHrDoorCalls($door) as [$property, $method]) {
            $type = $properties[$property] ?? "untyped \${$property}";

            if (! in_array($method, QA_HR_DOOR_DOOR_CALLS[$type] ?? [], true)) {
                $found[] = "refreshDays calls [{$type}::{$method}], which is not one of the calls the door may make";
            }
        }
    }

    foreach ($files as $relative => $code) {
        if (! str_contains($code, 'removeIfUnlocked(') || $relative === 'Attendance/Rows/DayRows.php') {
            continue;
        }

        $inside = [];

        foreach (qaHrDoorMethods($code) as $name => $body) {
            if (str_contains($body, '->removeIfUnlocked(')) {
                $inside[] = $name;
            }
        }

        if ($relative !== 'Attendance/Days/DayRecalculator.php') {
            $found[] = "{$relative} calls removeIfUnlocked";
        } elseif ($inside !== ['refreshForLeave']) {
            $found[] = "{$relative} calls removeIfUnlocked from [".implode(', ', $inside).'], not from refreshForLeave alone';
        }
    }

    // The one `->delete(` of the day gateway is the body of the one removal.
    $rows = qaHrDoorMethods($files['Attendance/Rows/DayRows.php'] ?? '');
    $deleting = array_keys(array_filter($rows, static fn (string $body): bool => str_contains($body, '->delete(')));

    if ($deleting !== ['removeIfUnlocked']) {
        $found[] = 'DayRows deletes from ['.implode(', ', $deleting).'], not from removeIfUnlocked alone';
    }

    return $found;
}

/**
 * D6 and D6b: the refresh's reads are plain, and the one writer reads only the shift and hands the reactor its caller's plain flag.
 *
 * @return list<string>
 */
function qaHrDoorD6(string $src): array
{
    $code = qaHrDoorCode($src)['Attendance/Days/DayRecalculator.php'] ?? null;

    if ($code === null) {
        return ['DayRecalculator.php is missing'];
    }

    $methods = qaHrDoorMethods($code);
    $properties = qaHrDoorProperties($code);
    $found = [];

    // refreshForLeave with its private helper and the range read, read in place: every call is on the closed list.
    foreach (['refreshForLeave', 'leaveByDate'] as $required) {
        if (! isset($methods[$required])) {
            return ["DayRecalculator has no {$required}"];
        }
    }

    $text = $methods['refreshForLeave'].($methods['leaveOf'] ?? '').$methods['leaveByDate'].($methods['leaveFrom'] ?? '');

    foreach (qaHrDoorCalls($text) as [$property, $method]) {
        $type = $properties[$property] ?? "untyped \${$property}";

        if (! in_array($method, QA_HR_DOOR_REFRESH_CALLS[$type] ?? [], true)) {
            $found[] = "refreshForLeave calls [{$type}::{$method}], which is not one of the plain reads or the one conditional delete it may make";
        }
    }

    // D6b: the writer. The same closed list, and a type or a method that is not on it is refused.
    $writer = ($methods['writeDay'] ?? '').($methods['store'] ?? '').($methods['firstBranchOf'] ?? '');

    if (! isset($methods['writeDay'])) {
        return [...$found, 'DayRecalculator has no writeDay'];
    }

    foreach (qaHrDoorCalls($writer) as [$property, $method]) {
        $type = $properties[$property] ?? "untyped \${$property}";

        if (! in_array($method, QA_HR_DOOR_WRITER_CALLS[$type] ?? [], true)) {
            $found[] = "writeDay calls [{$type}::{$method}], which is not one of the calls the writer may make";
        }
    }

    if (preg_match('/\$this->overtime->react\([^;]*\$plainRead\s*,?\s*\)\s*;/s', $methods['writeDay']) !== 1) {
        $found[] = 'writeDay does not hand the overtime reaction the plain flag of its caller as its last argument';
    }

    return $found;
}

/**
 * D7: no identifier containing `leave` in the thresholds and the overtime reaction, but the early-leave field names.
 *
 * @return list<string>
 */
function qaHrDoorD7(string $src): array
{
    $found = [];

    foreach (['Attendance/Rules/Thresholds.php', 'Attendance/Rules/OvertimeReaction.php', 'Attendance/Days/OvertimeReactor.php'] as $relative) {
        $path = $src.'/'.$relative;

        if (! is_file($path)) {
            $found[] = "{$relative} is missing";

            continue;
        }

        foreach (token_get_all(SourceRules::codeOnly((string) file_get_contents($path))) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_VARIABLE, T_CONSTANT_ENCAPSED_STRING], true)) {
                continue;
            }

            $name = strtolower($token[1]);

            if (str_contains($name, 'leave') && ! str_contains($name, 'earlyleave') && ! str_contains($name, 'early_leave')) {
                $found["{$relative} names [{$token[1]}]"] = true;
            }
        }
    }

    return array_keys($found);
}

/** @return array<string, callable(string): list<string>> */
function qaHrDoorRules(): array
{
    return ['D1' => qaHrDoorD1(...), 'D2' => qaHrDoorD2(...), 'D3' => qaHrDoorD3(...), 'D4' => qaHrDoorD4(...), 'D5' => qaHrDoorD5(...), 'D6' => qaHrDoorD6(...), 'D7' => qaHrDoorD7(...)];
}

// ---------------------------------------------------------------------------------------------------------------------
// The real tree
// ---------------------------------------------------------------------------------------------------------------------

it('holds every rule over the real tree, and reads what the plan pins (D1 to D7 scope proof)', function () {
    $src = qaHrDoorRealPath('packages/hr/src');

    foreach (qaHrDoorRules() as $name => $rule) {
        expect([$name => $rule($src)])->toBe([$name => []]);
    }

    // The scope proof: what each rule read, printed, and not none.
    $code = qaHrDoorCode($src);
    $importing = qaHrDoorImportingFiles($src);
    $handlers = array_keys(array_filter(
        $code,
        static fn (string $text, string $relative): bool => str_starts_with($relative, 'Leave/Features/') && str_contains($text, '->refreshDays('),
        ARRAY_FILTER_USE_BOTH
    ));
    $deleting = array_keys(array_filter($code, static fn (string $text): bool => str_contains($text, 'removeIfUnlocked(')));

    fwrite(STDOUT, "\nD1 files importing a leave class: ".implode(', ', $importing)."\n");
    fwrite(STDOUT, 'D4 handlers reaching the refresh door: '.implode(', ', $handlers)."\n");
    fwrite(STDOUT, 'D5 files naming removeIfUnlocked: '.implode(', ', $deleting)."\n");

    expect($importing)->toBe(QA_HR_DOOR_IMPORTING_FILES)
        ->and($handlers)->toBe(QA_HR_DOOR_REFRESHING_HANDLERS)
        ->and($deleting)->toBe(['Attendance/Days/DayRecalculator.php', 'Attendance/Rows/DayRows.php']);

    // And the real tree names every file each rule needs: a rename would otherwise empty a rule.
    foreach (['Leave/Days/LeaveForAttendance.php', 'Leave/Days/LeaveDayFact.php', 'Attendance/Days/AttendanceForLeave.php', 'Attendance/Days/DayRecalculator.php', 'Attendance/Rules/Thresholds.php', 'Attendance/Rules/OvertimeReaction.php', 'Attendance/Days/OvertimeReactor.php'] as $required) {
        expect(is_file($src.'/'.$required))->toBeTrue($required);
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// The controls: each rule is shown a violation
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A minimal, clean copy of the shapes the rules read: the control's baseline, so only the planted difference is reported.
 *
 * @return array<string, string>
 */
function qaHrDoorClean(): array
{
    $recalculator = <<<'PHP'
<?php

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Leave\Days\LeaveDayFact;
use Flexipos\Hr\Leave\Days\LeaveForAttendance;

final class DayRecalculator
{
    public function __construct(
        private readonly PunchRows $punches,
        private readonly DayRows $days,
        private readonly ShiftResolver $shifts,
        private readonly OvertimeReactor $overtime,
        private readonly LeaveForAttendance $leave,
        private readonly OvertimeRows $overtimeRows,
    ) {}

    public function refreshForLeave(): void
    {
        $state = $this->days->lockStateOfDateUnlocked('a', 'b');
        $rows = $this->punches->forDateUnlocked('a', 'b');
        $leave = $this->leaveOf('a', 'b');
        $named = $this->overtimeRows->anyNamingDayUnlocked('x');
        $this->days->removeIfUnlocked('x');
        $this->writeDay($rows, $leave, true);
    }

    public function leaveByDate(string $a, string $b, string $c): array
    {
        return $this->leave->factsOf($a, $b, $c);
    }

    private function leaveOf(string $a, string $b): array
    {
        return array_map(static fn (LeaveDayFact $fact) => $fact, $this->leave->factsOf($a, $b, $b));
    }

    private function writeDay(array $rows, array $leave, bool $plainRead): void
    {
        $effective = $this->punches->effectivePunches($rows);
        $shift = $this->shifts->forDate('a', 'b');
        $this->days->update('x', []);
        $this->overtime->react('a', 'b', 'c', 1, 'd', null, null, 1, $plainRead);
    }
}
PHP;

    return [
        'Attendance/Days/DayRecalculator.php' => $recalculator,
        'Attendance/Days/DayRebuilder.php' => "<?php\n\nuse Flexipos\\Hr\\Leave\\Days\\LeaveForAttendance;\n\nfinal class DayRebuilder\n{\n    public function __construct(private readonly LeaveForAttendance \$leave) {}\n\n    public function run(): void\n    {\n        \$this->leave->factsOf('a', 'b', 'c');\n        \$this->leave->employeesWithLeave('b', 'c');\n    }\n}\n",
        'Attendance/Payroll/DatabasePayrollAttendance.php' => "<?php\n\nuse Flexipos\\Hr\\Leave\\Days\\LeaveForAttendance;\n\nfinal class DatabasePayrollAttendance\n{\n    public function __construct(private readonly LeaveForAttendance \$leave) {}\n}\n",
        'Attendance/Days/AttendanceForLeave.php' => "<?php\n\nfinal class AttendanceForLeave\n{\n    public function __construct(private readonly TenantConnection \$tenant, private readonly DayRebuilder \$rebuilder, private readonly DayRecalculator \$recalculator) {}\n\n    public function refreshDays(): void\n    {\n        \$this->tenant->get();\n        \$this->rebuilder->rosteredDates('a', 'b', 'c', 1);\n        \$this->recalculator->leaveByDate('a', 'b', 'c');\n        \$this->recalculator->context();\n        \$this->recalculator->refreshForLeave();\n    }\n}\n",
        'Attendance/Rows/DayRows.php' => "<?php\n\nclass DayRows\n{\n    public function removeIfUnlocked(string \$id): void\n    {\n        \$this->query()->where('id', \$id)->delete();\n    }\n}\n",
        'Attendance/Rules/Thresholds.php' => "<?php\n\nfinal class Thresholds\n{\n    public function earlyLeaveMinutes(): int\n    {\n        return 0;\n    }\n}\n",
        'Attendance/Rules/OvertimeReaction.php' => "<?php\n\nfinal class OvertimeReaction {}\n",
        'Attendance/Days/OvertimeReactor.php' => "<?php\n\nfinal class OvertimeReactor {}\n",
        'Leave/Days/LeaveForAttendance.php' => "<?php\n\nfinal class LeaveForAttendance\n{\n    public function __construct(private readonly RequestDayRows \$days, private readonly RequestRows \$requests) {}\n\n    public function factsOf(): array\n    {\n        return \$this->days->approvedFactsOfEmployeeInRangeUnlocked('a', 'b', 'c');\n    }\n\n    public function employeesWithLeave(): array\n    {\n        return \$this->requests->employeesWithApprovedInRangeUnlocked('b', 'c');\n    }\n}\n",
        'Leave/Rows/RequestDayRows.php' => "<?php\n\nclass RequestDayRows\n{\n    public function approvedFactsOfEmployeeInRangeUnlocked(): array\n    {\n        return [];\n    }\n}\n",
        'Leave/Rows/RequestRows.php' => "<?php\n\nclass RequestRows\n{\n    public function employeesWithApprovedInRangeUnlocked(): array\n    {\n        return [];\n    }\n}\n",
        'Leave/Features/ApproveLeave/ApproveLeaveHandler.php' => qaHrDoorHandler(),
        'Leave/Features/CancelLeave/CancelLeaveHandler.php' => qaHrDoorHandler(),
        'Leave/Features/RevokeLeave/RevokeLeaveHandler.php' => qaHrDoorHandler(),
        'Leave/Features/RejectLeave/RejectLeaveHandler.php' => "<?php\n\nfinal class RejectLeaveHandler\n{\n    public function __construct(private readonly AttendanceForLeave \$attendance) {}\n\n    public function handle(): void\n    {\n        \$this->attendance->lockedDates('a', 'b', 'c');\n    }\n}\n",
    ];
}

function qaHrDoorHandler(string $order = 'lock update refresh audit'): string
{
    $steps = [
        'lock' => '$this->locks->lock(\'a\', []);',
        'update' => '$this->requests->update(\'a\', []);',
        'refresh' => '$this->refreshDays($row);',
        'audit' => '$this->audit->record(\'a\');',
    ];
    $body = implode("\n            ", array_map(static fn (string $step): string => $steps[$step], explode(' ', $order)));

    return "<?php\n\nfinal class Handler\n{\n    public function __construct(private readonly TenantConnection \$tenant, private readonly AttendanceForLeave \$attendance) {}\n\n    public function handle(): void\n    {\n        \$this->tenant->get()->transaction(function () use (\$row): void {\n            {$body}\n        }, 2);\n    }\n\n    private function refreshDays(object \$row): void\n    {\n        \$this->attendance->refreshDays('a', [], 1, 'b');\n    }\n}\n";
}

it('reports nothing over the clean baseline of every rule (the controls\' baseline)', function () {
    foreach (qaHrDoorRules() as $name => $rule) {
        expect([$name => qaHrDoorPlanted(qaHrDoorClean(), $rule)])->toBe([$name => []]);
    }
});

it('reports D1: an attendance file importing a leave class it may not, or one of the two where it may not, or calling the leave read wrongly', function () {
    $clean = qaHrDoorClean();

    $rules = [
        'a scratch attendance class importing the leave rows' => ['Attendance/Features/Scratch.php' => "<?php\n\nuse Flexipos\\Hr\\Leave\\Rows\\RequestRows;\n\nfinal class Scratch {}\n"],
        'a fourth attendance file importing the leave read' => ['Attendance/Days/Scratch.php' => "<?php\n\nuse Flexipos\\Hr\\Leave\\Days\\LeaveForAttendance;\n\nfinal class Scratch {}\n"],
        'a call on the leave read that is not a question' => ['Attendance/Days/DayRebuilder.php' => "<?php\n\nuse Flexipos\\Hr\\Leave\\Days\\LeaveForAttendance;\n\nfinal class DayRebuilder\n{\n    public function __construct(private readonly LeaveForAttendance \$leave) {}\n\n    public function run(): void\n    {\n        \$this->leave->deleteEverything();\n    }\n}\n"],
        'a fully qualified use in code' => ['Attendance/Days/Scratch.php' => "<?php\n\nfinal class Scratch\n{\n    public function run(): void\n    {\n        new \\Flexipos\\Hr\\Leave\\Rows\\RequestRows;\n    }\n}\n"],
    ];

    foreach ($rules as $name => $plant) {
        expect([$name => count(qaHrDoorPlanted(array_merge($clean, $plant), qaHrDoorD1(...))) >= 1])->toBe([$name => true]);
    }
});

it('reports D2: a locking read in the leave read, and a call to anything but the two plain gateway methods', function () {
    $clean = qaHrDoorClean();

    $locking = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Rows/RequestDayRows.php' => "<?php\n\nclass RequestDayRows\n{\n    public function approvedFactsOfEmployeeInRangeUnlocked(): array\n    {\n        return \$this->query()->lockForUpdate()->get();\n    }\n}\n",
    ]), qaHrDoorD2(...));

    $shared = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Rows/RequestRows.php' => "<?php\n\nclass RequestRows\n{\n    public function employeesWithApprovedInRangeUnlocked(): array\n    {\n        return \$this->query()->sharedLock()->get();\n    }\n}\n",
    ]), qaHrDoorD2(...));

    $wrong = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Days/LeaveForAttendance.php' => "<?php\n\nfinal class LeaveForAttendance\n{\n    public function __construct(private readonly RequestDayRows \$days, private readonly RequestRows \$requests) {}\n\n    public function factsOf(): array\n    {\n        return \$this->days->ofRequestUnlocked('a');\n    }\n}\n",
    ]), qaHrDoorD2(...));

    expect($locking)->toHaveCount(1)->and($locking[0])->toContain('lockForUpdate(')
        ->and($shared)->toHaveCount(1)->and($shared[0])->toContain('sharedLock(')
        ->and(count($wrong))->toBeGreaterThanOrEqual(1);
});

it('reports D3: a leave table named in attendance and an attendance table named in leave', function () {
    $clean = qaHrDoorClean();

    $attendance = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Days/Scratch.php' => "<?php\n\nfinal class Scratch\n{\n    public function run(): void\n    {\n        \$this->tenant->get()->table('leave_request_days')->get();\n    }\n}\n",
    ]), qaHrDoorD3(...));

    $leave = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Rows/Scratch.php' => "<?php\n\nfinal class Scratch\n{\n    public function run(): void\n    {\n        \$this->tenant->get()->table('attendance_days')->update(['status' => 'absent']);\n    }\n}\n",
    ]), qaHrDoorD3(...));

    expect($attendance)->toHaveCount(1)->and($attendance[0])->toContain('leave_request_days')
        ->and($leave)->toHaveCount(1)->and($leave[0])->toContain('attendance_days');
});

it('reports D4: a refresh before the lock, a refresh in a handler that must not, a second refresh, and the right name on the wrong type', function () {
    $clean = qaHrDoorClean();

    $beforeLock = qaHrDoorPlanted(array_merge($clean, ['Leave/Features/ApproveLeave/ApproveLeaveHandler.php' => qaHrDoorHandler('refresh lock update audit')]), qaHrDoorD4(...));
    $beforeUpdate = qaHrDoorPlanted(array_merge($clean, ['Leave/Features/CancelLeave/CancelLeaveHandler.php' => qaHrDoorHandler('lock refresh update audit')]), qaHrDoorD4(...));
    $afterAudit = qaHrDoorPlanted(array_merge($clean, ['Leave/Features/RevokeLeave/RevokeLeaveHandler.php' => qaHrDoorHandler('lock update audit refresh')]), qaHrDoorD4(...));
    $twice = qaHrDoorPlanted(array_merge($clean, ['Leave/Features/ApproveLeave/ApproveLeaveHandler.php' => qaHrDoorHandler('lock update refresh refresh audit')]), qaHrDoorD4(...));

    $reject = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Features/RejectLeave/RejectLeaveHandler.php' => "<?php\n\nfinal class RejectLeaveHandler\n{\n    public function __construct(private readonly AttendanceForLeave \$attendance) {}\n\n    public function handle(): void\n    {\n        \$this->attendance->refreshDays('a', [], 1, 'b');\n    }\n}\n",
    ]), qaHrDoorD4(...));

    // The right method name on the wrong type is not a door call: the handler then has no door call at all.
    $wrongType = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Features/RevokeLeave/RevokeLeaveHandler.php' => str_replace('private readonly AttendanceForLeave $attendance', 'private readonly SomethingElse $attendance', qaHrDoorHandler()),
    ]), qaHrDoorD4(...));

    // A call on the door that is not one of its three questions.
    $unknown = qaHrDoorPlanted(array_merge($clean, [
        'Leave/Features/RejectLeave/RejectLeaveHandler.php' => "<?php\n\nfinal class RejectLeaveHandler\n{\n    public function __construct(private readonly AttendanceForLeave \$attendance) {}\n\n    public function handle(): void\n    {\n        \$this->attendance->recalculateEverything();\n    }\n}\n",
    ]), qaHrDoorD4(...));

    foreach (['before the lock' => $beforeLock, 'before the update' => $beforeUpdate, 'after the audit row' => $afterAudit, 'twice' => $twice, 'in reject' => $reject, 'the wrong type' => $wrongType, 'an unknown call' => $unknown] as $name => $reported) {
        expect([$name => count($reported) >= 1])->toBe([$name => true]);
    }

    expect($beforeLock[0])->toContain('orders its transaction wrongly')
        ->and($reject[0])->toContain('does not decide approved leave');
});

it('reports D5: a rebuilder calling the deletion, a deletion outside the refresh, and a second delete in the day gateway', function () {
    $clean = qaHrDoorClean();

    $rebuilder = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Days/DayRebuilder.php' => "<?php\n\nfinal class DayRebuilder\n{\n    public function __construct(private readonly DayRows \$days) {}\n\n    public function rebuild(): void\n    {\n        \$this->days->removeIfUnlocked('x');\n    }\n}\n",
    ]), qaHrDoorD5(...));

    $elsewhere = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Days/DayRecalculator.php' => str_replace('public function refreshForLeave(): void', "public function recalculate(): void\n    {\n        \$this->days->removeIfUnlocked('x');\n    }\n\n    public function refreshForLeave(): void", $clean['Attendance/Days/DayRecalculator.php']),
    ]), qaHrDoorD5(...));

    $second = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Rows/DayRows.php' => "<?php\n\nclass DayRows\n{\n    public function removeIfUnlocked(string \$id): void\n    {\n        \$this->query()->where('id', \$id)->delete();\n    }\n\n    public function purge(): void\n    {\n        \$this->query()->delete();\n    }\n}\n",
    ]), qaHrDoorD5(...));

    $door = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Days/AttendanceForLeave.php' => "<?php\n\nfinal class AttendanceForLeave\n{\n    public function __construct(private readonly DayRows \$days, private readonly DayRecalculator \$recalculator) {}\n\n    public function refreshDays(): void\n    {\n        \$this->days->insert([]);\n        \$this->recalculator->recalculate();\n    }\n}\n",
    ]), qaHrDoorD5(...));

    expect($rebuilder[0])->toContain('DayRebuilder.php calls removeIfUnlocked')
        ->and($elsewhere[0])->toContain('not from refreshForLeave alone')
        ->and($second[0])->toContain('DayRows deletes from')
        ->and(count($door))->toBeGreaterThanOrEqual(2);
});

it('reports D5 on the door itself: the rebuild, a method of the connection other than its getter, and an untyped property (W-2)', function () {
    $clean = qaHrDoorClean();
    $door = $clean['Attendance/Days/AttendanceForLeave.php'];

    // The exemption was once by type alone: the rebuilder as a type passed whatever was called on it.
    $rebuild = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/AttendanceForLeave.php' => str_replace("\$this->rebuilder->rosteredDates('a', 'b', 'c', 1);", "\$this->rebuilder->rebuild([], 'a', 'b', 1, null);", $door)]), qaHrDoorD5(...));
    $transaction = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/AttendanceForLeave.php' => str_replace('$this->tenant->get();', '$this->tenant->transaction();', $door)]), qaHrDoorD5(...));
    $untyped = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/AttendanceForLeave.php' => str_replace('$this->tenant->get();', '$this->mystery->get();', $door)]), qaHrDoorD5(...));
    $recalculate = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/AttendanceForLeave.php' => str_replace('$this->recalculator->refreshForLeave();', '$this->recalculator->recalculate();', $door)]), qaHrDoorD5(...));

    expect($rebuild)->toHaveCount(1)->and($rebuild[0])->toContain('DayRebuilder::rebuild')
        ->and($transaction)->toHaveCount(1)->and($transaction[0])->toContain('TenantConnection::transaction')
        ->and($untyped)->toHaveCount(1)->and($untyped[0])->toContain('untyped $mystery')
        ->and($recalculate)->toHaveCount(1)->and($recalculate[0])->toContain('DayRecalculator::recalculate');
});

it('reports D6: a locking read in the refresh, a read the writer must not make, and a writer that drops the plain flag', function () {
    $clean = qaHrDoorClean();
    $recalculator = $clean['Attendance/Days/DayRecalculator.php'];

    $locking = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/DayRecalculator.php' => str_replace('lockStateOfDateUnlocked', 'forUpdate', $recalculator)]), qaHrDoorD6(...));
    $shared = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/DayRecalculator.php' => str_replace('forDateUnlocked', 'forDateShared', $recalculator)]), qaHrDoorD6(...));
    $writerReads = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/DayRecalculator.php' => str_replace('$shift = $this->shifts->forDate', '$this->days->forUpdate(\'a\', \'b\');$shift = $this->shifts->forDate', $recalculator)]), qaHrDoorD6(...));
    $noFlag = qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/DayRecalculator.php' => str_replace('1, $plainRead)', '1)', $recalculator)]), qaHrDoorD6(...));

    expect($locking[0])->toContain('forUpdate')
        ->and($shared[0])->toContain('forDateShared')
        ->and($writerReads[0])->toContain('writeDay calls')
        ->and($noFlag[0])->toContain('plain flag');
});

it('reports D6 on the closed lists: a locking overtime read in the writer, a collaborator or method not listed, and a method that only ends Unlocked (W-1, S-1)', function () {
    $clean = qaHrDoorClean();
    $recalculator = $clean['Attendance/Days/DayRecalculator.php'];
    $plant = static fn (string $source): array => qaHrDoorPlanted(array_merge($clean, ['Attendance/Days/DayRecalculator.php' => $source]), qaHrDoorD6(...));

    // W-1: the writer's list once ended in a default that allowed everything. A locking overtime read inside it is the control.
    $overtimeLock = $plant(str_replace("\$this->days->update('x', []);", "\$this->days->update('x', []);\n        \$this->overtimeRows->forDayForUpdate('a', 'b');", $recalculator));
    // A collaborator the writer is not listed to use, typed, and one with no type at all.
    $typed = $plant(str_replace('private readonly OvertimeRows $overtimeRows,', "private readonly OvertimeRows \$overtimeRows,\n        private readonly AttendancePolicyReader \$policies,", str_replace("\$this->days->update('x', []);", "\$this->days->update('x', []);\n        \$this->policies->policyAt('a');", $recalculator)));
    $untyped = $plant(str_replace("\$this->days->update('x', []);", "\$this->days->update('x', []);\n        \$this->mystery->go();", $recalculator));
    // A listed type with a method that is not listed.
    $method = $plant(str_replace("\$this->shifts->forDate('a', 'b');", "\$this->shifts->forDates('a', ['b']);", $recalculator));

    // S-1: names that end `Unlocked` are not plain reads by that name alone.
    $purge = $plant(str_replace("\$this->days->removeIfUnlocked('x');", '$this->days->purgeEverythingUnlocked();', $recalculator));
    $typeFiltered = $plant(str_replace('anyNamingDayUnlocked', 'forDayUnlocked', $recalculator));

    expect($overtimeLock)->toHaveCount(1)->and($overtimeLock[0])->toContain('writeDay calls [OvertimeRows::forDayForUpdate]')
        ->and($typed)->toHaveCount(1)->and($typed[0])->toContain('writeDay calls [AttendancePolicyReader::policyAt]')
        ->and($untyped)->toHaveCount(1)->and($untyped[0])->toContain('untyped $mystery')
        ->and($method)->toHaveCount(1)->and($method[0])->toContain('ShiftResolver::forDates')
        ->and($purge)->toHaveCount(1)->and($purge[0])->toContain('DayRows::purgeEverythingUnlocked')
        ->and($typeFiltered)->toHaveCount(1)->and($typeFiltered[0])->toContain('OvertimeRows::forDayUnlocked');
});

it('reports D7: a scratch threshold that subtracts leave quantity, and lets the early-leave names through', function () {
    $clean = qaHrDoorClean();

    $subtracts = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Rules/Thresholds.php' => "<?php\n\nfinal class Thresholds\n{\n    public function overtimeOf(int \$worked, int \$leaveHalves): int\n    {\n        return \$worked - \$leaveHalves * 240;\n    }\n}\n",
    ]), qaHrDoorD7(...));

    $reactor = qaHrDoorPlanted(array_merge($clean, [
        'Attendance/Days/OvertimeReactor.php' => "<?php\n\nfinal class OvertimeReactor\n{\n    public function react(): void\n    {\n        \$this->leave->factsOf();\n    }\n}\n",
    ]), qaHrDoorD7(...));

    expect($subtracts)->toHaveCount(1)->and($subtracts[0])->toContain('leaveHalves')
        ->and($reactor)->toHaveCount(1)->and($reactor[0])->toContain('leave')
        // The clean baseline names `earlyLeaveMinutes` and is not reported.
        ->and(qaHrDoorPlanted($clean, qaHrDoorD7(...)))->toBe([]);
});
