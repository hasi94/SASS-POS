<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step G4 - tenant isolation (AC-85, AC-4)
|--------------------------------------------------------------------------
|
| The same component and structure ids and codes are seeded in tenants A and B
| with different lines. Each operation in A reads and writes A's rows and leaves
| B's row for row as they were; the same read against B returns B's figures. No
| statement names a tenant or a database: the database is the boundary.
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
 * The same ids and codes in whichever tenant is entered, with the figure the tenant is given.
 *
 * @return array{string, string}
 */
function ptenSeed(string $amount): array
{
    $component = PayrollSeed::component('MEAL', ['id' => str_pad('0PT3NC0MP', 26, '0')]);
    $structure = PayrollSeed::structure('OFFICE', ['id' => str_pad('0PT3NSTRCT', 26, '0')]);
    PayrollSeed::line($structure, $component, ['amount' => $amount]);

    return [$component, $structure];
}

it('reads A\'s figures in A and B\'s in B, and an operation in A leaves B row for row as it was (AC-85)', function () {
    [$component, $structure] = ptenSeed('1000.0000');
    $definerA = PayrollWorld::definer();
    $readerA = PayrollWorld::reader();

    expect(PayrollOps::getStructure($structure, $readerA)->lines[0]->amount)->toBe('1000.0000');

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();
    ptenSeed('2000.0000');
    $before = PayrollWorld::snapshot();
    $readerB = PayrollSeed::actor('reader-b', ['payroll.structures.view']);

    expect(PayrollOps::getStructure($structure, $readerB)->lines[0]->amount)->toBe('2000.0000');

    AccessTenantFixture::switchTo('tenant-a');
    PayrollSeed::fixClock();

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $component, 'amount' => '1234.5']]], $definerA);
    PayrollOps::updateStructure($structure, ['name' => 'Changed in A'], $definerA);
    PayrollOps::deactivateComponent($component, $definerA);

    expect(PayrollOps::getStructure($structure, $readerA)->lines[0]->amount)->toBe('1234.5000');

    $captured = PayrollWorld::capture(fn () => PayrollOps::listStructures([], null, null, null, $readerA));

    foreach ($captured['statements'] as $sql) {
        expect(preg_match('/\b(tenant|master|information_schema)\b|flexipos_/i', $sql))->toBe(0, $sql);
    }

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();

    expect(PayrollWorld::snapshot())->toBe($before)
        ->and(PayrollOps::getStructure($structure, $readerB)->lines[0]->amount)->toBe('2000.0000')
        ->and(PayrollOps::getStructure($structure, $readerB)->name)->toBe('Structure OFFICE')
        ->and(PayrollOps::getComponent($component, $readerB)->isActive)->toBeTrue();
});
