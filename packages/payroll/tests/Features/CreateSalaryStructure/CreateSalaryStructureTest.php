<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\CreateSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Features\CreateSalaryStructure\CreateSalaryStructure;
use Flexipos\Payroll\Features\CreateSalaryStructure\CreateSalaryStructureHandler;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Support\TenantConnection;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F1 - CreateSalaryStructure (AC-18, AC-72, AC-73, AC-81)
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

it('creates a structure with no lines, no source, active, and writes one audit row without the description (AC-18, AC-67)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::structureBody(['code' => 'cashier', 'description' => '  sentinel-structure-description  ']);

    $result = PayrollOps::createStructure($body, $actor);

    expect($result->replayed)->toBeFalse()
        ->and($result->view->toArray())->toBe([
            'structure_id' => $body['structure_id'], 'code' => 'CASHIER', 'name' => 'Cashier pay',
            'description' => 'sentinel-structure-description', 'cloned_from_id' => null, 'is_active' => true, 'assignment_count' => 0,
            'created_by' => $actor, 'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null, 'lines' => [],
        ])
        ->and(PayrollSeed::count('salary_structure_components'))->toBe(0);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_created')
        ->and($audit[0]['subject_type'])->toBe('salary_structure')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'CASHIER', 'name' => 'Cashier pay'])
        ->and(json_encode($audit[0]))->not->toContain('sentinel-structure-description');
});

it('stores a blank description as null and refuses a 501-character one (AC-18)', function () {
    $actor = PayrollWorld::definer();

    expect(PayrollOps::createStructure(PayrollOps::structureBody(['description' => '   ']), $actor)->view->description)->toBeNull()
        ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'X2', 'description' => str_repeat('d', 501)]), $actor)))->toBe(['validation', 'description', []])
        ->and(PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'X3', 'description' => str_repeat('d', 500)]), $actor)->view->description)->toBe(str_repeat('d', 500));
});

it('refuses every other key, naming all of them (AC-18)', function () {
    $body = PayrollOps::structureBody(['lines' => [], 'components' => [], 'currency' => 'LKR', 'pay_frequency' => 'monthly', 'is_default' => true, 'is_active' => true, 'id' => 'x']);

    try {
        PayrollOps::createStructure($body, PayrollWorld::definer());
        $message = null;
    } catch (PayrollRefused $e) {
        $message = $e->getMessage();
    }

    expect($message)->toBe('These fields are not accepted here: lines, components, currency, pay_frequency, is_default, is_active, id.')
        ->and(PayrollSeed::count('salary_structures'))->toBe(0);
});

it('judges the checks in order: unknown keys, structure_id, code, name, description, then the code holder (AC-18)', function () {
    $actor = PayrollWorld::definer();
    $good = PayrollOps::structureBody();
    $cases = [
        'unknown before id' => [[...$good, 'structure_id' => 'x', 'extra' => 1], ['unknown_field', 'extra']],
        'id before code' => [[...$good, 'structure_id' => 'x', 'code' => ''], ['validation', 'structure_id']],
        'code before name' => [[...$good, 'code' => '', 'name' => ''], ['invalid_code', 'code']],
        'name before description' => [[...$good, 'name' => '', 'description' => 5], ['validation', 'name']],
    ];

    foreach ($cases as $label => [$body, $expected]) {
        $refusal = PayrollOps::refusal(fn () => PayrollOps::createStructure($body, $actor));

        expect([$refusal[0] ?? null, $refusal[1] ?? null])->toBe($expected, $label);
    }
});

it('refuses a code held by a live or soft-deleted structure in any case, and lets a component hold the same code (AC-18)', function () {
    $actor = PayrollWorld::definer();
    $live = PayrollSeed::structure('LIVE');
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::component('SHARED');

    expect(PayrollOps::refusal(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'Live']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $live]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'gone']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $gone]])
        ->and(PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'shared']), $actor)->replayed)->toBeFalse();
});

it('replays after a rename and a deactivation in the present state, and conflicts on another code (AC-72, AC-73)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::structureBody();
    PayrollOps::createStructure($body, $actor);
    PayrollOps::updateStructure($body['structure_id'], ['name' => 'Renamed'], $actor);
    PayrollOps::deactivateStructure($body['structure_id'], $actor);

    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::createStructure([...$body, 'name' => 'Whatever'], $actor));

    expect($captured['result']->replayed)->toBeTrue()
        ->and($captured['result']->view->name)->toBe('Renamed')
        ->and($captured['result']->view->isActive)->toBeFalse()
        ->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before)
        ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure([...$body, 'code' => 'OTHER'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []]);

    foreach (range(1, 10) as $ignored) {
        PayrollOps::createStructure($body, $actor);
    }

    expect(PayrollSeed::count('salary_structures'))->toBe(1)
        ->and(PayrollWorld::auditRows())->toHaveCount(3);
});

it('never replays a clone: a stored row with a source under the id is an idempotency conflict (AC-72.a)', function () {
    $actor = PayrollWorld::definer();
    $source = PayrollSeed::structure('SRC');
    $clone = PayrollSeed::structure('COPY', ['cloned_from_id' => $source]);

    expect(PayrollOps::refusal(fn () => PayrollOps::createStructure(['structure_id' => $clone, 'code' => 'copy', 'name' => 'Copy'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []]);
});

it('answers the winner when its look misses once or twice, never as a database error (AC-81)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::structureBody();
    PayrollOps::createStructure($body, $actor);

    foreach ([1, 2] as $misses) {
        app()->instance(SalaryStructureRows::class, new class(app(TenantConnection::class), $misses) extends SalaryStructureRows
        {
            private int $idLooks = 0;

            private int $codeLooks = 0;

            public function __construct(TenantConnection $tenant, private readonly int $idMisses)
            {
                parent::__construct($tenant);
            }

            public function byIdUnlocked(string $id): ?object
            {
                return ++$this->idLooks <= $this->idMisses ? null : parent::byIdUnlocked($id);
            }

            public function byCodeUnlocked(string $code): ?object
            {
                return ++$this->codeLooks <= 1 ? null : parent::byCodeUnlocked($code);
            }
        });

        expect(app(CreateSalaryStructureHandler::class)->handle(new CreateSalaryStructure($body, $actor))->replayed)->toBeTrue('misses '.$misses);
    }

    app()->instance(SalaryStructureRows::class, new class(app(TenantConnection::class)) extends SalaryStructureRows
    {
        private int $codeLooks = 0;

        public function byCodeUnlocked(string $code): ?object
        {
            return ++$this->codeLooks <= 1 ? null : parent::byCodeUnlocked($code);
        }
    });

    expect(PayrollOps::refusal(fn () => app(CreateSalaryStructureHandler::class)->handle(new CreateSalaryStructure(PayrollOps::structureBody(['code' => 'cashier']), $actor))))
        ->toBe(['code_in_use', 'code', ['holder_id' => $body['structure_id']]])
        ->and(PayrollSeed::count('salary_structures'))->toBe(1);
});

it('refuses a caller without the key before it reads the body, and leaves nothing when the audit write fails (AC-64, AC-74)', function () {
    foreach ([null, 'not-a-ulid', PayrollWorld::nobody(), PayrollWorld::reader()] as $actor) {
        $captured = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::createStructure(['junk' => 1], $actor)));

        expect($captured['result'])->toBe(['not_permitted', null, []])
            ->and($captured['begins'])->toBe(0);
    }

    $before = PayrollWorld::snapshot();

    expect(fn () => PayrollWorld::withFailingAudit(fn () => PayrollOps::createStructure(PayrollOps::structureBody(), PayrollWorld::definer())))->toThrow(\RuntimeException::class)
        ->and(PayrollWorld::snapshot())->toBe($before);
});
