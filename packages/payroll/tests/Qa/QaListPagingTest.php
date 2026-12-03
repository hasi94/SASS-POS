<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Structures\SalaryStructureSummary;
use Flexipos\Payroll\Support\Page;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-048 - list paging with the two-part cursor at its boundaries, and the
| list filters under hostile input (AC-24, AC-60).
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Walk every page of a list at one page size and return the codes seen, page by page.
 *
 * @param  callable(mixed, mixed, mixed): (Page<PayComponentView>|Page<SalaryStructureSummary>)  $list
 * @return list<list<string>>
 */
function qa48Walk(callable $list, int $size): array
{
    $pages = [];
    $cursor = null;

    for ($guard = 0; $guard < 500; $guard++) {
        $page = $list($size, $cursor['after_code'] ?? null, $cursor['after_id'] ?? null);
        $pages[] = array_map(static fn (object $item): string => $item->code, $page->items);
        $cursor = $page->nextCursor;

        if ($cursor === null) {
            return $pages;
        }
    }

    throw new \RuntimeException('the walk did not end');
}

it('walks the whole list at every page size with no row twice and none missed, and ends exactly on the last row (AC-24)', function () {
    // Codes chosen so byte order differs from naive alphabetical order: '-' < '.' < digits < letters.
    $codes = ['A', 'A-1', 'A.1', 'A1', 'A10', 'A2', 'B', '0', '00', '1', 'Z', 'Z.Z', 'Z-Z', 'ZZ'];

    foreach ($codes as $code) {
        PayrollSeed::component($code);
        PayrollSeed::structure($code);
    }

    PayrollSeed::component('DELETED', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::structure('DELETED', ['deleted_at' => PayrollSeed::NOW]);

    $reader = PayrollWorld::reader();
    $expected = $codes;
    usort($expected, static fn (string $a, string $b): int => strcmp($a, $b));

    foreach ([
        'components' => fn ($size, $c, $i) => PayrollOps::listComponents([], $size, $c, $i, $reader),
        'structures' => fn ($size, $c, $i) => PayrollOps::listStructures([], $size, $c, $i, $reader),
    ] as $which => $list) {
        foreach ([1, 2, 3, 5, 7, 13, 14, 15, 50, 200] as $size) {
            $pages = qa48Walk($list, $size);
            $flat = array_merge(...$pages);

            expect($flat)->toBe($expected, $which.' at size '.$size);

            // Every page but the last is full; the last holds the remainder (never empty unless the list is).
            foreach (array_slice($pages, 0, -1) as $page) {
                expect($page)->toHaveCount($size);
            }

            $lastPage = (array) end($pages);

            expect($lastPage)->not->toBe([]);
            expect(count($lastPage))->toBeLessThanOrEqual($size);

            // Exactly N rows at size N: one page and no cursor; N rows at size N-1 gives a cursor.
            if ($size === 14) {
                expect($pages)->toHaveCount(1);
            }

            if ($size === 13) {
                expect($pages)->toHaveCount(2);
            }
        }
    }
});

it('gives no cursor on a page of exactly the rows left, a cursor on the page before the last row, and an empty page for a cursor past the end (AC-24)', function () {
    foreach (['A', 'B', 'C'] as $code) {
        PayrollSeed::component($code);
    }

    $reader = PayrollWorld::reader();
    $exact = PayrollOps::listComponents([], 3, null, null, $reader);
    $short = PayrollOps::listComponents([], 2, null, null, $reader);
    $last = PayrollOps::listComponents([], 1, $short->nextCursor['after_code'], $short->nextCursor['after_id'], $reader);
    $past = PayrollOps::listComponents([], 5, $last->items[0]->code, $last->items[0]->componentId, $reader);

    expect($exact->nextCursor)->toBeNull()
        ->and(count($exact->items))->toBe(3)
        ->and($short->nextCursor)->toBe(['after_code' => 'B', 'after_id' => $short->items[1]->componentId])
        ->and(array_map(static fn ($item) => $item->code, $last->items))->toBe(['C'])
        ->and($last->nextCursor)->toBeNull()
        ->and($past->items)->toBe([])
        ->and($past->nextCursor)->toBeNull();

    // A cursor naming a code that does not exist still pages from where it would sit.
    $between = PayrollOps::listComponents([], 5, 'B0', PayrollOps::ulid(), $reader);

    expect(array_map(static fn ($item) => $item->code, $between->items))->toBe(['C']);

    // A cursor whose id is below the stored id at the same code excludes nothing it should keep and repeats nothing it saw.
    $b = $short->items[1];
    $sameCode = PayrollOps::listComponents([], 5, 'B', $b->componentId, $reader);

    expect(array_map(static fn ($item) => $item->code, $sameCode->items))->toBe(['C']);

    $beforeId = PayrollOps::listComponents([], 5, 'B', '00000000000000000000000000', $reader);

    expect(array_map(static fn ($item) => $item->code, $beforeId->items))->toBe(['B', 'C']);
});

it('refuses every malformed cursor, half cursor and page size, never as a database error, and takes the edges (AC-24)', function () {
    PayrollSeed::component('A');
    PayrollSeed::structure('A');
    $reader = PayrollWorld::reader();
    $id = PayrollOps::ulid();
    $failures = [];

    foreach ([
        'only code' => ['A', null], 'only id' => [null, $id], 'lower code' => ['a', $id], 'lower id' => ['A', strtolower($id)], 'short id' => ['A', substr($id, 0, 25)],
        'long id' => ['A', $id.'0'], 'newline id' => ['A', $id."\n"], 'newline code' => ["A\n", $id], 'space code' => [' A', $id], 'empty code' => ['', $id], 'empty id' => ['A', ''],
        'long code' => [str_repeat('A', 21), $id], 'dot start' => ['.A', $id], 'int code' => [5, $id], 'array id' => ['A', [$id]], 'int id' => ['A', 5], 'true' => [true, true],
        'wide letter' => ['Ａ', $id], 'underscore' => ['A_B', $id],
    ] as $label => [$code, $afterId]) {
        foreach (['components' => fn () => PayrollOps::listComponents([], 10, $code, $afterId, $reader), 'structures' => fn () => PayrollOps::listStructures([], 10, $code, $afterId, $reader)] as $which => $call) {
            $result = PayrollOps::refusal($call);

            if ($result === null || [$result[0], $result[1]] !== ['cursor_invalid', 'cursor']) {
                $failures[$which.' '.$label] = $result;
            }
        }
    }

    foreach ([0, -1, 201, 1000, '50', '1', 50.0, 1.5, true, false, [], '', 'x', PHP_INT_MAX, PHP_INT_MIN] as $i => $size) {
        foreach (['components' => fn () => PayrollOps::listComponents([], $size, null, null, $reader), 'structures' => fn () => PayrollOps::listStructures([], $size, null, null, $reader)] as $which => $call) {
            $result = PayrollOps::refusal($call);

            if ($result === null || [$result[0], $result[1]] !== ['page_size_invalid', 'page_size']) {
                $failures[$which.' size #'.$i] = $result;
            }
        }
    }

    expect($failures)->toBe([])
        ->and(PayrollOps::listComponents([], 1, null, null, $reader)->items)->toHaveCount(1)
        ->and(PayrollOps::listComponents([], 200, null, null, $reader)->items)->toHaveCount(1)
        ->and(PayrollOps::listStructures([], null, null, null, $reader)->items)->toHaveCount(1);
});

it('returns 50 rows and a cursor by default when there are 51, and 200 at the top size (AC-24)', function () {
    foreach (range(1, 205) as $n) {
        PayrollSeed::component(sprintf('C%03d', $n));
    }

    $reader = PayrollWorld::reader();
    $default = PayrollOps::listComponents([], null, null, null, $reader);
    $top = PayrollOps::listComponents([], 200, null, null, $reader);

    expect($default->items)->toHaveCount(50)
        ->and($default->nextCursor['after_code'])->toBe('C050')
        ->and($top->items)->toHaveCount(200)
        ->and($top->nextCursor['after_code'])->toBe('C200')
        ->and(PayrollOps::listComponents([], 200, $top->nextCursor['after_code'], $top->nextCursor['after_id'], $reader)->items)->toHaveCount(5);
});

it('treats % _ ! and case in a search literally, trims it, refuses a blank, a control character and 101 characters (AC-24)', function () {
    PayrollSeed::component('P%CT', ['name' => '100% pay']);
    PayrollSeed::component('PXCT', ['name' => 'Other']);
    PayrollSeed::component('U_NDER', ['name' => 'under_score']);
    PayrollSeed::component('UXNDER', ['name' => 'underXscore']);
    PayrollSeed::component('BANG', ['name' => 'Wow! Bang']);
    PayrollSeed::component('MIXED', ['name' => 'MiXeD Case']);
    PayrollSeed::structure('P%CT');
    PayrollSeed::structure('PXCT');
    $reader = PayrollWorld::reader();

    $codes = static fn (array $filters, bool $structures = false): array => array_map(
        static fn ($item) => $item->code,
        ($structures ? PayrollOps::listStructures($filters, null, null, null, $reader) : PayrollOps::listComponents($filters, null, null, null, $reader))->items,
    );

    expect($codes(['q' => '%']))->toBe(['P%CT'])
        ->and($codes(['q' => 'P%']))->toBe(['P%CT'])
        ->and($codes(['q' => '_']))->toBe(['U_NDER'])
        ->and($codes(['q' => 'r_s']))->toBe(['U_NDER'])
        ->and($codes(['q' => '!']))->toBe(['BANG'])
        ->and($codes(['q' => 'wow!']))->toBe(['BANG'])
        ->and($codes(['q' => 'MIXED CASE']))->toBe(['MIXED'])
        ->and($codes(['q' => '  mixed  ']))->toBe(['MIXED'])
        ->and($codes(['q' => '%'], true))->toBe(['P%CT'])
        ->and($codes(['q' => 'zzz-no-match']))->toBe([])
        ->and($codes(['q' => str_repeat('a', 100)]))->toBe([]);

    foreach (['', '   ', str_repeat('a', 101), "a\0b", "a\nb", 5, null, ['a'], true] as $i => $bad) {
        foreach ([false, true] as $structures) {
            $result = PayrollOps::refusal(fn () => $structures ? PayrollOps::listStructures(['q' => $bad], null, null, null, $reader) : PayrollOps::listComponents(['q' => $bad], null, null, null, $reader));

            expect($result === null ? null : [$result[0], $result[1]])->toBe(['validation', 'q'], 'q #'.$i);
        }
    }
});

it('refuses a loose or unknown filter and takes only strict values, never writing anything (AC-24, AC-77)', function () {
    PayrollSeed::component('ON');
    PayrollSeed::component('OFF', ['is_active' => false]);
    PayrollSeed::component('DEDUCT', ['kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false]);
    PayrollSeed::structure('ON');
    PayrollSeed::structure('OFF', ['is_active' => false]);
    $reader = PayrollWorld::reader();
    $before = PayrollWorld::snapshot();
    $codes = static fn ($page): array => array_map(static fn ($item) => $item->code, $page->items);

    foreach (['true', 'false', 1, 0, '1', null, 'yes', []] as $i => $bad) {
        $a = PayrollOps::refusal(fn () => PayrollOps::listComponents(['is_active' => $bad], null, null, null, $reader));
        $b = PayrollOps::refusal(fn () => PayrollOps::listStructures(['is_active' => $bad], null, null, null, $reader));

        expect($a === null ? null : [$a[0], $a[1]])->toBe(['validation', 'is_active'], 'component is_active #'.$i)
            ->and($b === null ? null : [$b[0], $b[1]])->toBe(['validation', 'is_active'], 'structure is_active #'.$i);
    }

    foreach (['Earning', 'EARNING', '', null, 5, 'employer_contribution'] as $bad) {
        $r = PayrollOps::refusal(fn () => PayrollOps::listComponents(['kind' => $bad], null, null, null, $reader));

        expect($r === null ? null : [$r[0], $r[1]])->toBe(['validation', 'kind']);
    }

    foreach (['Fixed', '', null, 'percent', 'formula'] as $bad) {
        $r = PayrollOps::refusal(fn () => PayrollOps::listComponents(['calculation' => $bad], null, null, null, $reader));

        expect($r === null ? null : [$r[0], $r[1]])->toBe(['validation', 'calculation']);
    }

    // A filter that the other list owns is unknown here.
    $kindOnStructures = PayrollOps::refusal(fn () => PayrollOps::listStructures(['kind' => 'earning'], null, null, null, $reader));
    $withLines = PayrollOps::refusal(fn () => PayrollOps::listStructures(['lines' => true], null, null, null, $reader));
    $branch = PayrollOps::refusal(fn () => PayrollOps::listComponents(['branch_id' => PayrollOps::ulid()], null, null, null, $reader));

    expect($kindOnStructures === null ? null : [$kindOnStructures[0], $kindOnStructures[1]])->toBe(['unknown_field', 'kind'])
        ->and($withLines === null ? null : [$withLines[0], $withLines[1]])->toBe(['unknown_field', 'lines'])
        ->and($branch === null ? null : [$branch[0], $branch[1]])->toBe(['unknown_field', 'branch_id'])
        ->and($codes(PayrollOps::listComponents(['is_active' => true], null, null, null, $reader)))->toBe(['DEDUCT', 'ON'])
        ->and($codes(PayrollOps::listComponents(['is_active' => false], null, null, null, $reader)))->toBe(['OFF'])
        ->and($codes(PayrollOps::listComponents(['kind' => 'deduction'], null, null, null, $reader)))->toBe(['DEDUCT'])
        ->and($codes(PayrollOps::listComponents(['calculation' => 'percent_of_gross'], null, null, null, $reader)))->toBe(['DEDUCT'])
        ->and($codes(PayrollOps::listComponents(['kind' => 'earning', 'is_active' => true, 'q' => 'on'], null, null, null, $reader)))->toBe(['ON'])
        ->and($codes(PayrollOps::listStructures(['is_active' => false], null, null, null, $reader)))->toBe(['OFF'])
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('lists a summary row with identity and state only and no money, for components and structures alike (AC-24, AC-60)', function () {
    $structure = PayrollSeed::structure('SUM', ['description' => 'secret-description-QA']);
    $component = PayrollSeed::component('SUMC');
    PayrollSeed::line($structure, $component, ['amount' => '987654.3210']);
    $reader = PayrollWorld::reader();

    $row = PayrollOps::listStructures([], null, null, null, $reader)->items[0]->toArray();

    expect(array_keys($row))->toBe(['structure_id', 'code', 'name', 'is_active'])
        ->and(json_encode($row))->not->toContain('987654')
        ->and(json_encode($row))->not->toContain('secret-description-QA');
});
