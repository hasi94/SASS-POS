<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Tests\Qa\Support\QaVectors;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use PHPUnit\Framework\SkippedWithMessageException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-048 - the whole vector set under a comma-decimal locale and two far
| apart time zones (AC-78, core half), and a creator who was deleted later
| (AC-84, definitions half).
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

it('gives byte-identical results for every vector under a comma-decimal locale and under time zones a day apart (AC-78)', function () {
    $vectors = QaVectors::all();
    $baseline = [];

    foreach ($vectors as $index => $vector) {
        try {
            $baseline[$index] = (new SalaryCalculator)->calculate(QaVectors::input($vector))->toArray();
        } catch (PayrollRefused $refused) {
            $baseline[$index] = 'refused '.$refused->field;
        }
    }

    $zone = date_default_timezone_get();
    $locale = setlocale(LC_ALL, '0');
    setlocale(LC_ALL, 'German_Germany.1252', 'de_DE.UTF-8', 'de_DE', 'French_France.1252', 'fr_FR.UTF-8');
    // The decimal point the process now uses: a comma means a comma-decimal locale really took effect.
    $proved = localeconv()['decimal_point'] === ',';

    try {
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $name) {
            date_default_timezone_set($name);

            foreach ($vectors as $index => $vector) {
                try {
                    $got = (new SalaryCalculator)->calculate(QaVectors::input($vector))->toArray();
                } catch (PayrollRefused $refused) {
                    $got = 'refused '.$refused->field;
                }

                expect($got)->toBe($baseline[$index], $name.' vector '.$index);
            }
        }

    } finally {
        date_default_timezone_set($zone);
        setlocale(LC_ALL, $locale === false ? 'C' : $locale);
    }

    expect(count($baseline))->toBeGreaterThan(300);

    if (! $proved) {
        throw new SkippedWithMessageException('NOT VERIFIED: no comma-decimal locale took effect on this machine; only the two time zones were exercised.');
    }
});

it('still returns every row, and its creator, after the creator was soft-deleted (AC-84)', function () {
    $creator = PayrollWorld::actor('creator-to-delete', ['payroll.structures.manage']);
    $reader = PayrollWorld::reader();
    $source = PayrollSeed::structure('SRC');

    $component = PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'MADE-BY']), $creator)->view;
    $structure = PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'MADE-BY-S']), $creator)->view;
    $clone = PayrollOps::cloneStructure([...PayrollOps::structureBody(['code' => 'CLONE-BY']), 'source_structure_id' => $source], $creator)->view;

    PayrollSeed::connection()->table('employees')->where('id', $creator)->update(['deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::getComponent($component->componentId, $reader)->createdBy)->toBe($creator)
        ->and(PayrollOps::getStructure($structure->structureId, $reader)->createdBy)->toBe($creator)
        ->and(PayrollOps::getStructure($clone->structureId, $reader)->createdBy)->toBe($creator)
        ->and(array_map(static fn ($item) => $item->code, PayrollOps::listComponents([], null, null, null, $reader)->items))->toBe(['MADE-BY'])
        ->and(array_map(static fn ($item) => $item->code, PayrollOps::listStructures([], null, null, null, $reader)->items))->toBe(['CLONE-BY', 'MADE-BY-S', 'SRC']);

    // The deleted creator can no longer act, and the replay of their own create is refused for the key first.
    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component->componentId, ['name' => 'x'], $creator)))->toBe(['not_permitted', null, []]);

    // Another holder of the key still edits the rows the deleted creator made.
    $other = PayrollWorld::definer();

    expect(PayrollOps::updateComponent($component->componentId, ['name' => 'Renamed by another'], $other)->createdBy)->toBe($creator);
});
