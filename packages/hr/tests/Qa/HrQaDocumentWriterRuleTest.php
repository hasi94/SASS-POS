<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 QA round 2 - W-1 mitigation, pinned statically
|--------------------------------------------------------------------------
|
| The `is_confidential` column default stays as shipped (lead ruling). The
| mitigation is that exactly one production path writes the table and it
| always names the column. This test scans every production source tree for a
| second writer, and a planted control proves the rule catches one.
*/

uses(TestCase::class);

/**
 * Production PHP sources, comments stripped, keyed by path relative to the repository.
 *
 * @return array<string, string>
 */
function qaProductionSources(): array
{
    $root = dirname(__DIR__, 4);
    $sources = [];

    foreach (['packages/*/src', 'modules/*/src', 'modules/host/app'] as $glob) {
        foreach (glob($root.'/'.$glob, GLOB_ONLYDIR) ?: [] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1)] = qaStripComments((string) file_get_contents($file->getPathname()));
                }
            }
        }
    }

    return $sources;
}

function qaStripComments(string $code): string
{
    $out = '';

    foreach (token_get_all($code) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

/**
 * What is wrong with these sources: a writer of the documents table other
 * than the add handler, or an add handler insert that does not name `is_confidential`.
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function qaDocumentWriterViolations(array $sources): array
{
    $allowedAdder = 'packages/hr/src/Features/AddEmployeeDocument/AddEmployeeDocumentHandler.php';
    $gateway = 'packages/hr/src/Documents/DocumentRows.php';
    $problems = [];

    foreach ($sources as $path => $code) {
        // Any mention of the table name outside its gateway and the migration-free width notes.
        if ($path !== $gateway && ! str_ends_with($path, 'Support/Limits.php') && preg_match('/(?:table|from|into|join)\w*\(\s*[\'"]employee_documents[\'"]/i', $code) === 1) {
            $problems[] = "{$path} names the employee_documents table";
        }

        // A call of the gateway's insert from anywhere else.
        if ($path !== $allowedAdder && $path !== $gateway && preg_match('/\$\w+(?:\s*->\s*\w+)*\s*->\s*documents\s*->\s*insert\s*\(|\$documents\s*->\s*insert\s*\(|DocumentRows[^;]*->\s*insert\s*\(/', $code) === 1) {
            $problems[] = "{$path} inserts a document row";
        }
    }

    $adder = $sources[$allowedAdder] ?? null;

    if ($adder === null) {
        $problems[] = 'the add handler is missing from the scan';
    } elseif (preg_match('/->documents->insert\(\[(.*?)\]\);/s', $adder, $block) !== 1 || ! str_contains($block[1], "'is_confidential' =>")) {
        $problems[] = 'the add handler insert does not write is_confidential explicitly';
    }

    return $problems;
}

it('has exactly one production writer of employee documents and it always writes is_confidential (W-1)', function () {
    $sources = qaProductionSources();

    fwrite(STDOUT, "\nW-1 scan: ".count($sources)." production files\n");

    expect(count($sources))->toBeGreaterThan(300)
        ->and(qaDocumentWriterViolations($sources))->toBe([]);
});

it('catches a second writer, a raw table write and an insert without the column (W-1 planted controls)', function () {
    $sources = qaProductionSources();

    $second = $sources + ['packages/hr/src/Features/Planted/Planted.php' => '<?php $this->documents->insert([\'id\' => 1]);'];
    $raw = $sources + ['packages/hr/src/Planted/Raw.php' => '<?php DB::table("employee_documents")->insert([]);'];

    $adderPath = 'packages/hr/src/Features/AddEmployeeDocument/AddEmployeeDocumentHandler.php';
    $silent = $sources;
    $silent[$adderPath] = str_replace("'is_confidential' =>", "'is_confidential_x' =>", $sources[$adderPath]);

    expect(qaDocumentWriterViolations($second))->not->toBe([])
        ->and(qaDocumentWriterViolations($raw))->not->toBe([])
        ->and(qaDocumentWriterViolations($silent))->not->toBe([]);
});
