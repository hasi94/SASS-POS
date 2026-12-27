<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| QA: the salary tables are never written by a raw statement (AC-4)
|--------------------------------------------------------------------------
|
| The host source rule refuses query-builder write verbs and the spellings
| `insert into`, `replace into`, `update ... set`, `delete from` and
| `truncate table`. A raw `insert ignore into` or `insert or replace into`
| run through `statement()` matches none of them, and `insert ignore` would
| swallow the revision collision the one retry depends on (T-050 R-7). The
| payroll package needs no raw statement at all, so none is allowed.
*/

/**
 * @param  array<string, string>  $files  relative path => code
 * @return list<string> the files that run or spell a raw write
 */
function qsalrOffenders(array $files): array
{
    return array_keys(array_filter($files, static fn (string $code): bool => preg_match('/(->|::)\s*(statement|unprepared|affectingStatement|getPdo|getRawPdo)\s*\(/', $code) === 1
        || preg_match('/\b(insert|replace)\s+((or\s+)?(ignore|replace|abort|rollback|fail|low_priority|delayed)\s+)*into\b/i', $code) === 1));
}

/**
 * @return array<string, string>
 */
function qsalrSources(): array
{
    $root = dirname(__DIR__, 2).'/src';
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
        }
    }

    ksort($files);

    return $files;
}

it('QA finds no raw statement in any payroll source file (AC-4)', function () {
    $files = qsalrSources();

    fwrite(STDOUT, "\npayroll source files examined for raw statements: ".count($files)."\n");

    expect(count($files))->toBeGreaterThan(50)
        ->and($files)->toHaveKeys(['Salaries/SalaryAssignmentWriter.php', 'Salaries/SalaryOverrideWriter.php'])
        ->and(qsalrOffenders($files))->toBe([]);
});

it('QA reports each spelling of a raw write (control)', function (string $code) {
    expect(qsalrOffenders(['Scratch.php' => '<?php '.$code]))->toBe(['Scratch.php']);
})->with([
    'insert ignore' => ['$q = "insert ignore into employee_salary_assignments (id) values (?)";'],
    'insert or ignore' => ['$q = "INSERT OR IGNORE INTO employee_salary_components select 1";'],
    'insert or replace' => ['$q = "insert or replace into employee_salary_components select 1";'],
    'replace into' => ['$q = "replace into employee_salary_assignments values (1)";'],
    'statement()' => ['$connection->statement($sql);'],
    'unprepared()' => ['DB::unprepared($sql);'],
    'the PDO handle' => ['$connection->getPdo()->exec($sql);'],
]);
