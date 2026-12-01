<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| T-038 step 24 - the HR source rules (AC-8, AC-59 sink 5, AC-71, AC-81,
| AC-101 construction halves; mutation M7), written by dev, qa-accountable
|--------------------------------------------------------------------------
|
| Reads code only (SourceRules::codeOnly): the tokens these rules name
| appear in HR's docblocks on purpose, so a scan over raw text would report
| the documentation of a rule as a violation of it.
|
| WHAT EACH RULE COVERS (named for what it scans)
|
|  Locked reads
|   L1  no terminal read in a write handler (`->first(`, `->get(`, `->value(`,
|       `->pluck(`, `->count(`, `->exists(` and the aggregates): a write slice
|       reads only through a `*Rows` gateway, so every read in a write is a
|       named, lockable method;
|   L2  in every `*Rows` class (Departments, Designations, Profiles,
|       Documents), a method with a terminal read that is not named `*Unlocked`
|       carries `lockForUpdate(` or `sharedLock(`, and a method named
|       `*Unlocked` carries neither (the name is the claim);
|   L3  MoveDepartment takes the whole-table lock (`->allForUpdate(`) before
|       its first write, and `allForUpdate` is a locking read with no
|       predicate. **This is mutation M7's instrument**: skipping the lock
|       turns it red;
|   L4  every write handler that sets an employee reference holds the live
|       employee (`holdLive(`, or the reference collaborators that call it:
|       `assertHead(`, `assertAcceptable(`), and those collaborators do;
|   L5  `ReportsToChain` reads each link with `lockForUpdate(`.
|
|  Boundaries
|   B1  no `employees` table or identifier in `packages/hr/src`: identity is
|       read through access's contract only;
|   B2  no HR table name in the `src` of any other package, access included;
|   B3  none of `Route::`, `Cache::`, `Storage::`, `Http::`, `curl_`,
|       `fsockopen`, `dispatch(`, `HookGateway`, `select('*')`, an empty
|       `->select()`, and every `->select(` in the profile reads takes the
|       caller's column list. `Log` and `LoggerInterface` are NOT on the list:
|       the Add and Download document handlers log an error-level line when a
|       stored file cannot be trusted, which is required;
|   B4  no token, claim or credential class referenced (AC-59 sink 5);
|   B5  no inline rendering: no `Response`, `view(` or `inline` (AC-71, AC-81);
|   B6  a regex that is anchored at the start ends in `\z`, and none ends in
|       `$`;
|   B7  the HR contracts are pure: they `use` nothing outside
|       `Flexipos\Contracts`, and call no facade or helper.
|
| Every rule is a function of a source directory, so each control runs the
| same function over a planted file in a fresh temporary directory: a rule
| that has only ever seen the real tree is not known to see a violation. The
| scope checks assert that the real tree holds what each rule looks for, so a
| rename fails loudly instead of emptying a rule. Every helper is prefixed
| `qaHr`, so no other scan file's helper can be called by accident.
|
| Honest limit: a rule over text is not the run-time lock. M7's run-time
| proof is the engine test, skipped under ENGINE_HOLD.
*/

/** The terminal reads: the call that actually executes a select. */
const QA_HR_TERMINAL_READS = ['first', 'get', 'value', 'pluck', 'count', 'exists', 'doesntExist', 'sum', 'max', 'min', 'avg', 'find', 'sole', 'cursor'];

/** The four tables this task adds. */
const QA_HR_TABLES = ['departments', 'designations', 'employee_profiles', 'employee_documents'];

function qaHrRoot(): string
{
    return dirname(__DIR__, 4);
}

function qaHrRealPath(string $relative): string
{
    $real = realpath(qaHrRoot().'/'.$relative);

    if ($real === false) {
        throw new \RuntimeException("Expected [{$relative}] to exist; a rename must fail this scan loudly, not empty it.");
    }

    return $real;
}

function qaHrTempDirectory(): string
{
    $directory = sys_get_temp_dir().'/qa_hr_scan_'.bin2hex(random_bytes(6));

    mkdir($directory, 0777, true);

    return $directory;
}

function qaHrDeleteDirectory(string $directory): void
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
function qaHrPlanted(array $files, callable $rule): array
{
    $directory = qaHrTempDirectory();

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
        qaHrDeleteDirectory($directory);
    }
}

/**
 * Every PHP file under a directory, code only, by path relative to it (with forward slashes).
 *
 * @return array<string, string>
 */
function qaHrCode(string $directory): array
{
    $files = [];

    if (! is_dir($directory)) {
        return $files;
    }

    foreach ((new Finder)->files()->in($directory)->name('*.php') as $file) {
        $relative = str_replace('\\', '/', $file->getRelativePathname());

        $files[$relative] = SourceRules::codeOnly((string) file_get_contents($file->getRealPath()));
    }

    ksort($files);

    return $files;
}

/**
 * The text between a method's braces, by name, for every method of a file.
 *
 * @return array<string, string>
 */
function qaHrMethods(string $code): array
{
    $methods = [];

    if (preg_match_all('/\bfunction\s+(\w+)\s*\(/', $code, $found, PREG_OFFSET_CAPTURE) === 0) {
        return $methods;
    }

    foreach ($found[1] as [$name, $offset]) {
        $open = strpos($code, '{', (int) $offset);
        $semicolon = strpos($code, ';', (int) $offset);

        // An abstract or interface method has no body.
        if ($open === false || ($semicolon !== false && $semicolon < $open)) {
            continue;
        }

        $depth = 0;

        for ($index = $open, $length = strlen($code); $index < $length; $index++) {
            if ($code[$index] === '{') {
                $depth++;
            } elseif ($code[$index] === '}') {
                $depth--;

                if ($depth === 0) {
                    $methods[(string) $name] = substr($code, $open + 1, $index - $open - 1);

                    break;
                }
            }
        }
    }

    return $methods;
}

function qaHrHasTerminalRead(string $code): bool
{
    // `->tenant->get()` is the connection accessor and `->config->get('key')` a setting, neither a select.
    return preg_match('/(?<!tenant)(?<!config)->\s*(?:'.implode('|', QA_HR_TERMINAL_READS).')\s*\(/', $code) === 1;
}

function qaHrHasLock(string $code): bool
{
    return preg_match('/\b(?:lockForUpdate|sharedLock)\s*\(/', $code) === 1;
}

/**
 * The handlers of the write slices: a slice named for a change.
 *
 * @return array<string, string> relative path => code
 */
function qaHrWriteHandlers(string $src): array
{
    return array_filter(
        qaHrCode($src),
        static fn (string $relative): bool => preg_match('#\AFeatures/(?:Create|Update|Move|Deactivate|Reactivate|Delete|Add)[A-Za-z]+/[A-Za-z]+Handler\.php\z#', $relative) === 1,
        ARRAY_FILTER_USE_KEY,
    );
}

/**
 * @return array<string, string> relative path => code
 */
function qaHrRowsClasses(string $src): array
{
    return array_filter(qaHrCode($src), static fn (string $relative): bool => preg_match('#Rows\.php\z#', $relative) === 1, ARRAY_FILTER_USE_KEY);
}

/**
 * L1: a terminal read written directly in a write handler.
 *
 * @return list<string>
 */
function qaHrReadsInWriteSlices(string $src): array
{
    $found = [];

    foreach (qaHrWriteHandlers($src) as $relative => $code) {
        if (qaHrHasTerminalRead($code) || preg_match('/->\s*table\s*\(|\bDB::/', $code) === 1) {
            $found[] = $relative;
        }
    }

    return $found;
}

/**
 * L2: a `*Rows` read that is neither locked nor named for being unlocked, and an `*Unlocked` method that locks.
 *
 * @return list<string>
 */
function qaHrRowsLocks(string $src): array
{
    $found = [];

    foreach (qaHrRowsClasses($src) as $relative => $code) {
        foreach (qaHrMethods($code) as $name => $body) {
            $unlocked = str_ends_with($name, 'Unlocked');

            if (qaHrHasTerminalRead($body) && ! $unlocked && ! qaHrHasLock($body)) {
                $found[] = "{$relative}::{$name} reads without a lock and is not named Unlocked";
            }

            if ($unlocked && qaHrHasLock($body)) {
                $found[] = "{$relative}::{$name} is named Unlocked and locks";
            }
        }
    }

    return $found;
}

/**
 * L3: MoveDepartment's whole-table lock (M7's instrument).
 *
 * @return list<string>
 */
function qaHrMoveLock(string $src): array
{
    $handler = qaHrCode($src)['Features/MoveDepartment/MoveDepartmentHandler.php'] ?? null;
    $rows = qaHrCode($src)['Departments/DepartmentRows.php'] ?? null;

    if ($handler === null || $rows === null) {
        return ['the MoveDepartment handler or DepartmentRows is missing'];
    }

    $found = [];
    $lock = strpos($handler, '->allForUpdate(');
    $write = strpos($handler, '->update(');

    if ($lock === false) {
        $found[] = 'MoveDepartmentHandler never takes the whole-table lock (->allForUpdate)';
    } elseif ($write !== false && $lock > $write) {
        $found[] = 'MoveDepartmentHandler writes before it takes the whole-table lock';
    }

    $all = qaHrMethods($rows)['allForUpdate'] ?? null;

    if ($all === null || ! str_contains($all, 'lockForUpdate(')) {
        $found[] = 'DepartmentRows::allForUpdate is not a locking read';
    } elseif (preg_match('/->\s*(?:where\w*|limit|take)\s*\(/', $all) === 1) {
        $found[] = 'DepartmentRows::allForUpdate carries a predicate, so it is not the whole table';
    }

    return $found;
}

/**
 * The write handlers that name an employee reference: the property L4 judges, so a new write that
 * sets one is caught without anyone adding it to a list.
 *
 * @return list<string>
 */
function qaHrReferenceWriters(string $src): array
{
    $found = [];

    foreach (qaHrWriteHandlers($src) as $relative => $code) {
        if (preg_match('/\b(?:manager_employee_id|reports_to_employee_id|managerEmployeeId|reportsToEmployeeId)\b|[\'"]employee_id[\'"]|->employeeId\b/', $code) === 1) {
            $found[] = $relative;
        }
    }

    return $found;
}

/**
 * L4: a write that names an employee reference holds the live employee.
 *
 * @return list<string>
 */
function qaHrHoldLive(string $src): array
{
    $files = qaHrCode($src);
    $found = [];

    foreach (qaHrReferenceWriters($src) as $relative) {
        $code = $files[$relative];

        if (preg_match('/\b(?:holdLive|assertHead|assertAcceptable)\s*\(/', $code) !== 1) {
            $found[] = "{$relative} sets an employee reference and never holds the live employee";
        }
    }

    foreach (['Departments/DepartmentReferences.php' => 'assertHead', 'Profiles/ReportsToChain.php' => 'assertAcceptable'] as $relative => $method) {
        $body = isset($files[$relative]) ? (qaHrMethods($files[$relative])[$method] ?? null) : null;

        if ($body === null || ! str_contains($body, 'holdLive(')) {
            $found[] = "{$relative}::{$method} does not call holdLive";
        }
    }

    return $found;
}

/**
 * L5: the reports-to walk locks every link it reads.
 *
 * @return list<string>
 */
function qaHrChainLock(string $src): array
{
    $code = qaHrCode($src)['Profiles/ReportsToChain.php'] ?? null;

    if ($code === null) {
        return ['ReportsToChain is missing'];
    }

    $body = qaHrMethods($code)['assertAcceptable'] ?? '';
    $walk = strstr($body, 'while');

    return $walk !== false && str_contains($walk, 'lockForUpdate(') && qaHrHasTerminalRead($walk)
        ? []
        : ['ReportsToChain::assertAcceptable does not read each link with lockForUpdate'];
}

/**
 * B1: the `employees` table named anywhere in HR.
 *
 * @return list<string>
 */
function qaHrEmployeesTable(string $src): array
{
    $found = [];

    foreach (qaHrCode($src) as $relative => $code) {
        // The table as an argument (`table('employees')`, `join('employees', ...)`, `'employees.id'`) or in raw SQL;
        // the word as a permission group label is not a table.
        if (preg_match('/\b(?:table|from|join|leftJoin|rightJoin|crossJoin|joinSub)\s*\(\s*[\'"]employees\b|[\'"]employees\.|\b(?:from|join|into|update)\s+[`"\[]?employees\b/i', $code) === 1) {
            $found[] = $relative;
        }
    }

    return $found;
}

/**
 * B2: an HR table named in the source of any package other than HR.
 *
 * @return list<string>
 */
function qaHrForeignTables(string $packages): array
{
    $found = [];
    $pattern = '/[\'"`](?:'.implode('|', QA_HR_TABLES).')[\'"`]|\b(?:from|join|into|update)\s+[`"\[]?(?:'.implode('|', QA_HR_TABLES).')\b/i';

    foreach ((new Finder)->directories()->in($packages)->depth('== 0') as $package) {
        if ($package->getFilename() === 'hr') {
            continue;
        }

        foreach (qaHrCode($package->getRealPath().'/src') as $relative => $code) {
            if (preg_match($pattern, $code) === 1) {
                $found[] = $package->getFilename().'/src/'.$relative;
            }
        }
    }

    sort($found);

    return $found;
}

/**
 * B3: the surfaces HR has none of, and the profile reads that must name their columns.
 *
 * @return list<string>
 */
function qaHrBannedTokens(string $src): array
{
    $found = [];
    $banned = '/\b(?:Route|Cache|Storage|Http)::|\bcurl_\w+|\bfsockopen\b|\bdispatch\s*\(|\bHookGateway\b|->select\(\s*\)|select\(\s*[\'"]\*[\'"]|select\(\s*\[\s*[\'"]\*[\'"]/';

    foreach (qaHrCode($src) as $relative => $code) {
        if (preg_match($banned, $code, $match) === 1) {
            $found[] = "{$relative} [{$match[0]}]";
        }
    }

    // The profile reads take the caller's column list, never a literal or nothing.
    $profiles = qaHrCode($src)['Profiles/ProfileRows.php'] ?? null;

    if ($profiles === null) {
        $found[] = 'ProfileRows is missing';
    } else {
        foreach (qaHrMethods($profiles) as $name => $body) {
            if (preg_match('/->select\(\s*(?!\$columns\b)/', $body) === 1) {
                $found[] = "Profiles/ProfileRows.php::{$name} selects something other than the caller's column list";
            }

            if (str_ends_with($name, 'Unlocked') && preg_match('/->\s*(?:first|get)\s*\(/', $body) === 1 && ! str_contains($body, '->select(')) {
                $found[] = "Profiles/ProfileRows.php::{$name} reads a row without a column list";
            }
        }
    }

    return $found;
}

/**
 * B4: a token, claim or credential named in HR.
 *
 * @return list<string>
 */
function qaHrTokenClasses(string $src): array
{
    $found = [];
    $pattern = '/Flexipos\\\\Auth\\\\|\b(?:TokenClaims|EmployeeClaims|SigningKey\w*|RefreshToken\w*|AccessToken\w*|IssueTokenPair\w*|Jwt\w*)\b|\b(?:refresh_tokens?|access_tokens?|signing_keys?|bearer)\b/i';

    foreach (qaHrCode($src) as $relative => $code) {
        if (preg_match($pattern, $code, $match) === 1) {
            $found[] = "{$relative} [{$match[0]}]";
        }
    }

    return $found;
}

/**
 * B5: inline rendering.
 *
 * @return list<string>
 */
function qaHrInlineRendering(string $src): array
{
    $found = [];

    foreach (qaHrCode($src) as $relative => $code) {
        if (preg_match('/\bResponse\b|\bview\s*\(|\binline\b/i', $code, $match) === 1) {
            $found[] = "{$relative} [{$match[0]}]";
        }
    }

    return $found;
}

/**
 * B6: regex literals anchored at the start without `\z`, and any ending in `$`.
 *
 * @return list<string>
 */
function qaHrRegexAnchors(string $src): array
{
    $found = [];

    foreach (qaHrCode($src) as $relative => $code) {
        if (preg_match_all('/\'(\/(?:[^\'\\\\]|\\\\.)*\/[imsuxADSUX]*)\'/', $code, $matches) === 0) {
            continue;
        }

        foreach ($matches[1] as $regex) {
            $startsAnchored = preg_match('#\A/(?:\\\\A|\^)#', $regex) === 1;
            $endsDollar = preg_match('#(?<!\\\\)\$/[a-zA-Z]*\z#', $regex) === 1;

            if (($startsAnchored && ! str_contains($regex, '\\z')) || $endsDollar) {
                $found[] = "{$relative} [{$regex}]";
            }
        }
    }

    return $found;
}

/**
 * B7: the contracts import nothing but contracts and call no facade or helper.
 *
 * @return list<string>
 */
function qaHrContractsPure(string $directory): array
{
    $found = [];

    foreach (qaHrCode($directory) as $relative => $code) {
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
    $src = qaHrRealPath('packages/hr/src');

    $writes = array_keys(qaHrWriteHandlers($src));
    $rows = array_keys(qaHrRowsClasses($src));

    fwrite(STDOUT, "\nwrite handlers: ".count($writes)."\n*Rows classes: ".implode(', ', $rows)."\n");

    expect(count($writes))->toBe(16)
        ->and($rows)->toBe(['Attendance/Rows/AssignmentRows.php', 'Attendance/Rows/CorrectionRows.php', 'Attendance/Rows/DayRows.php', 'Attendance/Rows/OvertimeRows.php', 'Attendance/Rows/PunchRows.php', 'Attendance/Rows/ShiftRows.php', 'Departments/DepartmentRows.php', 'Designations/DesignationRows.php', 'Documents/DocumentRows.php', 'Leave/Rows/BalanceRows.php', 'Leave/Rows/LedgerRows.php', 'Leave/Rows/RequestDayRows.php', 'Leave/Rows/RequestRows.php', 'Leave/Rows/TypeRows.php', 'Profiles/ProfileRows.php'])
        ->and(count(qaHrCode($src)))->toBeGreaterThan(80)
        ->and(count(qaHrCode(qaHrRealPath('packages/contracts/src/Hr'))))->toBeGreaterThanOrEqual(6);

    // L4 judges a real set of writes: the ones that name an employee reference.
    $writers = array_map(static fn (string $path): string => basename($path, 'Handler.php'), qaHrReferenceWriters($src));

    fwrite(STDOUT, 'reference writers: '.implode(', ', $writers)."\n");

    expect($writers)->toContain('AddEmployeeDocument', 'CreateEmployeeProfile', 'UpdateEmployeeProfile');

    // Each *Rows class has terminal reads for the lock rule to judge, and DocumentRows is one of them.
    foreach (qaHrRowsClasses($src) as $relative => $code) {
        expect(qaHrHasTerminalRead($code))->toBeTrue($relative);
    }

    // And each is a class of methods the splitter found.
    expect(array_keys(qaHrMethods(qaHrRowsClasses($src)['Documents/DocumentRows.php'])))->toContain('liveForUpdate', 'oneUnlocked', 'pageUnlocked', 'expiringUnlocked');
});

it('finds every read in a write slice behind a Rows gateway, and every Rows read locked or named Unlocked (L1, L2)', function () {
    $src = qaHrRealPath('packages/hr/src');

    expect(qaHrReadsInWriteSlices($src))->toBe([])
        ->and(qaHrRowsLocks($src))->toBe([]);
});

it('takes the whole-table lock in MoveDepartment (L3, mutation M7), holds the live employee in every reference write (L4) and locks the reports-to walk (L5)', function () {
    $src = qaHrRealPath('packages/hr/src');

    expect(qaHrMoveLock($src))->toBe([])
        ->and(qaHrHoldLive($src))->toBe([])
        ->and(qaHrChainLock($src))->toBe([]);
});

it('keeps the employees table, every other package and every banned surface out of HR (B1 to B3)', function () {
    $src = qaHrRealPath('packages/hr/src');

    expect(qaHrEmployeesTable($src))->toBe([])
        ->and(qaHrForeignTables(qaHrRealPath('packages')))->toBe([])
        ->and(qaHrBannedTokens($src))->toBe([]);

    // Logging is allowed on purpose: the two document handlers that read stored bytes log an error line.
    $code = qaHrCode($src);

    foreach (['Features/AddEmployeeDocument/AddEmployeeDocumentHandler.php', 'Features/DownloadEmployeeDocument/DownloadEmployeeDocumentHandler.php'] as $relative) {
        expect($code[$relative])->toContain('LoggerInterface')
            ->and(qaHrBannedTokens($src))->not->toContain($relative);
    }
});

it('references no token, claim or credential and renders nothing inline (B4, B5)', function () {
    $src = qaHrRealPath('packages/hr/src');

    expect(qaHrTokenClasses($src))->toBe([])
        ->and(qaHrInlineRendering($src))->toBe([]);

    // The download names its disposition, and it is the attachment one.
    expect(qaHrCode($src)['Features/DownloadEmployeeDocument/DownloadEmployeeDocumentResult.php'])->toContain("'attachment'");
});

it('anchors every start-anchored regex with \\z and leaves the contracts pure (B6, B7)', function () {
    $src = qaHrRealPath('packages/hr/src');

    expect(qaHrRegexAnchors($src))->toBe([])
        ->and(qaHrContractsPure(qaHrRealPath('packages/contracts/src/Hr')))->toBe([]);

    // The scan saw regexes: there is at least one start-anchored literal in HR for the rule to judge.
    $anchored = 0;

    foreach (qaHrCode($src) as $code) {
        $anchored += preg_match_all('/\'\/\\\\A/', $code);
    }

    expect($anchored)->toBeGreaterThan(3);
});

// ---- the red-first controls: each rule reports a planted violation, and only that ----

it('reports a scratch ->first() in a write handler, and not the same read in a gateway (L1)', function () {
    $handler = "<?php\nfinal class CreateScratchHandler\n{\n    public function handle(): void\n    {\n        \$row = \$this->tenant->get()->table('departments')->first();\n    }\n}\n";

    expect(qaHrPlanted(['Features/CreateScratch/CreateScratchHandler.php' => $handler], qaHrReadsInWriteSlices(...)))->toBe(['Features/CreateScratch/CreateScratchHandler.php'])
        // The same text in a read slice is not a write slice's read.
        ->and(qaHrPlanted(['Features/GetScratch/GetScratchHandler.php' => $handler], qaHrReadsInWriteSlices(...)))->toBe([])
        // A write handler that reads through a gateway is clean.
        ->and(qaHrPlanted(['Features/CreateScratch/CreateScratchHandler.php' => "<?php\nfinal class CreateScratchHandler\n{\n    public function handle(): void\n    {\n        \$row = \$this->rows->liveForUpdate('x');\n    }\n}\n"], qaHrReadsInWriteSlices(...)))->toBe([]);
});

it('reports a Rows read with no lock and an Unlocked method that locks (L2)', function () {
    $unlocked = "<?php\nfinal class ScratchRows\n{\n    public function one(string \$id): ?object\n    {\n        return \$this->query()->where('id', \$id)->first();\n    }\n}\n";
    $liar = "<?php\nfinal class ScratchRows\n{\n    public function oneUnlocked(string \$id): ?object\n    {\n        return \$this->query()->where('id', \$id)->lockForUpdate()->first();\n    }\n}\n";
    $clean = "<?php\nfinal class ScratchRows\n{\n    public function oneUnlocked(string \$id): ?object\n    {\n        return \$this->query()->where('id', \$id)->first();\n    }\n\n    public function oneLocked(string \$id): ?object\n    {\n        return \$this->query()->where('id', \$id)->sharedLock()->first();\n    }\n}\n";

    expect(qaHrPlanted(['Scratch/ScratchRows.php' => $unlocked], qaHrRowsLocks(...)))->toBe(['Scratch/ScratchRows.php::one reads without a lock and is not named Unlocked'])
        ->and(qaHrPlanted(['Scratch/ScratchRows.php' => $liar], qaHrRowsLocks(...)))->toBe(['Scratch/ScratchRows.php::oneUnlocked is named Unlocked and locks'])
        ->and(qaHrPlanted(['Scratch/ScratchRows.php' => $clean], qaHrRowsLocks(...)))->toBe([]);
});

it('reports a department move that skips the whole-table lock, takes it late, or reads a part of the table (L3, mutation M7)', function () {
    $rows = "<?php\nfinal class DepartmentRows\n{\n    public function allForUpdate(): array\n    {\n        return \$this->query()->orderBy('id')->lockForUpdate()->get()->all();\n    }\n}\n";
    $handler = static fn (string $body): string => "<?php\nfinal class MoveDepartmentHandler\n{\n    public function handle(): void\n    {\n{$body}\n    }\n}\n";

    $plant = static fn (string $body, ?string $rowsSource = null): array => qaHrPlanted([
        'Features/MoveDepartment/MoveDepartmentHandler.php' => $handler($body),
        'Departments/DepartmentRows.php' => $rowsSource ?? $rows,
    ], qaHrMoveLock(...));

    expect($plant('        $all = $this->rows->allForUpdate();'."\n".'        $this->rows->update($id, []);'))->toBe([])
        ->and($plant('        $this->rows->update($id, []);'))->toBe(['MoveDepartmentHandler never takes the whole-table lock (->allForUpdate)'])
        ->and($plant('        $this->rows->update($id, []);'."\n".'        $all = $this->rows->allForUpdate();'))->toBe(['MoveDepartmentHandler writes before it takes the whole-table lock'])
        ->and($plant('        $all = $this->rows->allForUpdate();', "<?php\nfinal class DepartmentRows\n{\n    public function allForUpdate(): array\n    {\n        return \$this->query()->orderBy('id')->get()->all();\n    }\n}\n"))->toBe(['DepartmentRows::allForUpdate is not a locking read'])
        ->and($plant('        $all = $this->rows->allForUpdate();', "<?php\nfinal class DepartmentRows\n{\n    public function allForUpdate(): array\n    {\n        return \$this->query()->whereNull('deleted_at')->lockForUpdate()->get()->all();\n    }\n}\n"))->toBe(['DepartmentRows::allForUpdate carries a predicate, so it is not the whole table']);
});

it('reports a write that sets an employee reference without holding the live employee, and a collaborator that lost its hold (L4, L5)', function () {
    $references = "<?php\nfinal class DepartmentReferences\n{\n    public function assertHead(string \$id): void\n    {\n        \$this->employees->holdLive(\$id);\n    }\n}\n";
    $chain = "<?php\nfinal class ReportsToChain\n{\n    public function assertAcceptable(string \$e, string \$m): void\n    {\n        \$this->employees->holdLive(\$m);\n        while (\$m !== null) {\n            \$m = \$this->tenant->get()->table('employee_profiles')->lockForUpdate()->value('reports_to_employee_id');\n        }\n    }\n}\n";
    $bare = "<?php\nfinal class CreateScratchHandler\n{\n    public function handle(): void\n    {\n        \$this->rows->insert(['manager_employee_id' => \$this->command->managerEmployeeId]);\n    }\n}\n";
    $held = "<?php\nfinal class CreateScratchHandler\n{\n    public function handle(): void\n    {\n        \$this->references->assertHead(\$this->command->managerEmployeeId);\n        \$this->rows->insert(['manager_employee_id' => \$this->command->managerEmployeeId]);\n    }\n}\n";

    $base = ['Departments/DepartmentReferences.php' => $references, 'Profiles/ReportsToChain.php' => $chain];

    expect(qaHrPlanted($base + ['Features/CreateScratch/CreateScratchHandler.php' => $held], qaHrHoldLive(...)))->toBe([])
        ->and(qaHrPlanted($base + ['Features/CreateScratch/CreateScratchHandler.php' => $bare], qaHrHoldLive(...)))->toBe(['Features/CreateScratch/CreateScratchHandler.php sets an employee reference and never holds the live employee'])
        ->and(qaHrPlanted(['Departments/DepartmentReferences.php' => str_replace('holdLive', 'isLive', $references), 'Profiles/ReportsToChain.php' => $chain], qaHrHoldLive(...)))->toBe(['Departments/DepartmentReferences.php::assertHead does not call holdLive'])
        // L5: the chain read without the lock, and with it.
        ->and(qaHrPlanted(['Profiles/ReportsToChain.php' => $chain], qaHrChainLock(...)))->toBe([])
        ->and(qaHrPlanted(['Profiles/ReportsToChain.php' => str_replace('->lockForUpdate()', '', $chain)], qaHrChainLock(...)))->toBe(['ReportsToChain::assertAcceptable does not read each link with lockForUpdate']);
});

it('reports table(employees) in HR and table(employee_profiles) in another package (B1, B2)', function () {
    $reader = static fn (string $table): string => "<?php\nfinal class ScratchReader\n{\n    public function read(): int\n    {\n        return \$this->db->table('{$table}')->count();\n    }\n}\n";

    expect(qaHrPlanted(['Scratch/ScratchReader.php' => $reader('employees')], qaHrEmployeesTable(...)))->toBe(['Scratch/ScratchReader.php'])
        ->and(qaHrPlanted(['Scratch/ScratchReader.php' => "<?php\nreturn 'select id from employees where 1';\n"], qaHrEmployeesTable(...)))->toBe(['Scratch/ScratchReader.php'])
        ->and(qaHrPlanted(['Scratch/ScratchReader.php' => $reader('employee_profiles')], qaHrEmployeesTable(...)))->toBe([]);

    // Another package's src: the planted tree has hr (exempt) and sales (not).
    $packages = static fn (string $table): array => [
        'sales/src/Scratch/ScratchReader.php' => $reader($table),
        'hr/src/Scratch/ScratchReader.php' => $reader($table),
    ];

    expect(qaHrPlanted($packages('employee_profiles'), qaHrForeignTables(...)))->toBe(['sales/src/Scratch/ScratchReader.php'])
        ->and(qaHrPlanted($packages('employee_documents'), qaHrForeignTables(...)))->toBe(['sales/src/Scratch/ScratchReader.php'])
        ->and(qaHrPlanted(['access/src/Scratch/ScratchReader.php' => "<?php\nreturn 'select * from departments';\n"], qaHrForeignTables(...)))->toBe(['access/src/Scratch/ScratchReader.php'])
        ->and(qaHrPlanted($packages('products'), qaHrForeignTables(...)))->toBe([]);
});

it('reports each banned surface and a profile read that does not name its columns (B3)', function () {
    $profiles = static fn (string $select): string => "<?php\nfinal class ProfileRows\n{\n    public function oneUnlocked(array \$columns): ?object\n    {\n        return \$this->query(){$select}->first();\n    }\n}\n";

    foreach (['Route::get', 'Cache::get', 'Storage::put', 'Http::get', 'curl_init', 'fsockopen', 'dispatch(', 'HookGateway', "select('*')", '->select()'] as $token) {
        $planted = qaHrPlanted(['Scratch/ScratchSurface.php' => "<?php\nfinal class ScratchSurface\n{\n    public function run(): void\n    {\n        \$x = {$token};\n    }\n}\n", 'Profiles/ProfileRows.php' => $profiles('->select($columns)')], qaHrBannedTokens(...));

        expect($planted)->toHaveCount(1, $token)
            ->and($planted[0])->toContain('Scratch/ScratchSurface.php');
    }

    expect(qaHrPlanted(['Profiles/ProfileRows.php' => $profiles('->select($columns)')], qaHrBannedTokens(...)))->toBe([])
        ->and(qaHrPlanted(['Profiles/ProfileRows.php' => $profiles("->select('*')")], qaHrBannedTokens(...)))->toHaveCount(2)
        ->and(qaHrPlanted(['Profiles/ProfileRows.php' => $profiles('')], qaHrBannedTokens(...)))->toBe(['Profiles/ProfileRows.php::oneUnlocked reads a row without a column list'])
        ->and(qaHrPlanted(['Profiles/ProfileRows.php' => $profiles("->select(['nic'])")], qaHrBannedTokens(...)))->toBe(["Profiles/ProfileRows.php::oneUnlocked selects something other than the caller's column list"])
        // Logging is not banned.
        ->and(qaHrPlanted(['Scratch/Logs.php' => "<?php\nfinal class Logs\n{\n    public function __construct(private \\Psr\\Log\\LoggerInterface \$log) {}\n}\n", 'Profiles/ProfileRows.php' => $profiles('->select($columns)')], qaHrBannedTokens(...)))->toBe([]);
});

it('reports a token class, an inline rendering and an unanchored regex (B4, B5, B6)', function () {
    $file = static fn (string $body): string => "<?php\nfinal class Scratch\n{\n    public function run(): void\n    {\n        {$body}\n    }\n}\n";

    foreach (['$x = TokenClaims::class;', '$x = \\Flexipos\\Auth\\Tokens\\Anything::class;', '$x = "refresh_token";'] as $body) {
        expect(qaHrPlanted(['Scratch/Scratch.php' => $file($body)], qaHrTokenClasses(...)))->toHaveCount(1, $body);
    }

    foreach (['return new Response();', 'return view("x");', '$d = "inline";'] as $body) {
        expect(qaHrPlanted(['Scratch/Scratch.php' => $file($body)], qaHrInlineRendering(...)))->toHaveCount(1, $body);
    }

    expect(qaHrPlanted(['Scratch/Scratch.php' => $file('$x = 1;')], qaHrTokenClasses(...)))->toBe([])
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file('$x = "attachment";')], qaHrInlineRendering(...)))->toBe([])
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file("preg_match('/\\A[a-z]+\\z/', \$x);")], qaHrRegexAnchors(...)))->toBe([])
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file("preg_match('/\\A[a-z]+/', \$x);")], qaHrRegexAnchors(...)))->toHaveCount(1)
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file("preg_match('/^[a-z]+\$/', \$x);")], qaHrRegexAnchors(...)))->toHaveCount(1)
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file("preg_match('/[a-z]+\$/', \$x);")], qaHrRegexAnchors(...)))->toHaveCount(1)
        // A regex that anchors nothing is not this rule's business.
        ->and(qaHrPlanted(['Scratch/Scratch.php' => $file("preg_match('//u', \$x);")], qaHrRegexAnchors(...)))->toBe([]);
});

it('reports a contract that imports an implementation or calls a facade (B7)', function () {
    $contract = static fn (string $use, string $body): string => "<?php\nnamespace Flexipos\\Contracts\\Hr;\n{$use}\ninterface Scratch\n{\n    {$body}\n}\n";

    expect(qaHrPlanted(['Scratch.php' => $contract('use Flexipos\\Contracts\\Access\\EmployeeIdentities;', 'public function run(): void;')], qaHrContractsPure(...)))->toBe([])
        ->and(qaHrPlanted(['Scratch.php' => $contract('use Flexipos\\Hr\\Profiles\\ProfileRows;', 'public function run(): void;')], qaHrContractsPure(...)))->toHaveCount(1)
        ->and(qaHrPlanted(['Scratch.php' => $contract('use Illuminate\\Support\\Facades\\DB;', 'public function run(): void;')], qaHrContractsPure(...)))->toHaveCount(1)
        ->and(qaHrPlanted(['Scratch.php' => $contract('', 'public const X = config("a");')], qaHrContractsPure(...)))->toHaveCount(1);
});
