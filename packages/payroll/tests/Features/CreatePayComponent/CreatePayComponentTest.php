<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\CreatePayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Features\CreatePayComponent\CreatePayComponent;
use Flexipos\Payroll\Features\CreatePayComponent\CreatePayComponentHandler;
use Flexipos\Payroll\Support\TenantConnection;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E1 - CreatePayComponent (AC-10 to AC-14, AC-72, AC-73, AC-74,
| AC-75, AC-81)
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

it('creates the row, returns the stored view and writes one audit row and nothing else (AC-10, AC-66, AC-67)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::componentBody(['code' => ' x'.'y']);
    $body['code'] = 'epf-8';
    $body['kind'] = 'deduction';
    $body['calculation'] = 'percent_of_basic';
    $body['is_taxable'] = false;

    $result = PayrollOps::createComponent($body, $actor);

    expect($result->replayed)->toBeFalse()
        ->and($result->view->toArray())->toBe([
            'component_id' => $body['component_id'], 'code' => 'EPF-8', 'name' => 'Transport allowance', 'kind' => 'deduction',
            'calculation' => 'percent_of_basic', 'is_taxable' => false, 'is_active' => true, 'created_by' => $actor,
            'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null,
        ]);

    $row = PayrollSeed::row('pay_components', $body['component_id']);

    expect($row)->toMatchArray(['code' => 'EPF-8', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => 0, 'is_active' => 1, 'created_by' => $actor, 'deleted_at' => null]);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('pay_component_created')
        ->and($audit[0]['subject_type'])->toBe('pay_component')
        ->and($audit[0]['subject_id'])->toBe($body['component_id'])
        ->and($audit[0]['actor_id'])->toBe($actor)
        ->and(json_decode((string) $audit[0]['before'], true))->toBeNull()
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'EPF-8', 'name' => 'Transport allowance', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false])
        ->and(PayrollSeed::count('salary_structures'))->toBe(0)
        ->and(PayrollSeed::count('salary_structure_components'))->toBe(0);
});

it('refuses every key outside the six, naming all of them together (AC-10, AC-71)', function () {
    $body = PayrollOps::componentBody([
        'percent' => '5', 'amount' => '1', 'account_id' => 'x', 'category' => 'x', 'formula' => 'x', 'currency' => 'LKR',
        'sequence' => 1, 'is_active' => true, 'id' => 'x', 'created_by' => 'x', 'employer_contribution' => true,
    ]);

    try {
        PayrollOps::createComponent($body, PayrollWorld::definer());
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason->value)->toBe('unknown_field')
        ->and($refusal?->getMessage())->toBe('These fields are not accepted here: percent, amount, account_id, category, formula, currency, sequence, is_active, id, created_by, employer_contribution.')
        ->and(PayrollSeed::count('pay_components'))->toBe(0);
});

it('refuses the documented but unbuilt kinds and methods as validation naming the field (AC-12)', function () {
    $actor = PayrollWorld::definer();

    foreach (['employer_contribution', 'informational', 'Earning', '', null, 5] as $kind) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['kind' => $kind]), $actor)))->toBe(['validation', 'kind', []]);
    }

    foreach (['formula', 'per_day', 'per_hour', 'from_attendance', 'from_commission', 'manual', 'Fixed', null] as $calculation) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['calculation' => $calculation]), $actor)))->toBe(['validation', 'calculation', []]);
    }

    foreach (['true', 1, null] as $taxable) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['is_taxable' => $taxable]), $actor)))->toBe(['validation', 'is_taxable', []]);
    }

    $missing = PayrollOps::componentBody();
    unset($missing['is_taxable']);

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent($missing, $actor)))->toBe(['validation', 'is_taxable', []])
        ->and(PayrollSeed::count('pay_components'))->toBe(0);
});

it('refuses a blank, over-long or non-text name and accepts two components with one name (AC-12)', function () {
    $actor = PayrollWorld::definer();

    foreach (['', '   ', str_repeat('n', 151), 5, null] as $name) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['name' => $name]), $actor)))->toBe(['validation', 'name', []]);
    }

    PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'A1', 'name' => 'Same']), $actor);
    PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'A2', 'name' => 'Same']), $actor);

    expect(PayrollSeed::count('pay_components'))->toBe(2);
});

it('applies the combination rules of AC-13, each with its control', function () {
    $actor = PayrollWorld::definer();

    foreach (['percent_of_gross', 'percent_of_taxable_gross'] as $method) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['calculation' => $method]), $actor)))->toBe(['base_not_allowed', 'calculation', []]);
    }

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['kind' => 'deduction', 'calculation' => 'fixed', 'is_taxable' => true]), $actor)))->toBe(['validation', 'is_taxable', []])
        ->and(PayrollSeed::count('pay_components'))->toBe(0);

    // The controls: the same earning as percent_of_basic, and a deduction on taxable gross that is not taxable.
    PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'OK1', 'calculation' => 'percent_of_basic']), $actor);
    PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'OK2', 'kind' => 'deduction', 'calculation' => 'percent_of_taxable_gross', 'is_taxable' => false]), $actor);

    expect(PayrollSeed::count('pay_components'))->toBe(2);
});

it('refuses a code held by a live or a soft-deleted component in any letter case, naming the holder (AC-11)', function () {
    $actor = PayrollWorld::definer();
    $live = PayrollSeed::component('LIVE');
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'live']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $live]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'Gone']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $gone]]);

    // A structure's code is another namespace.
    PayrollSeed::structure('SHARED');
    PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'shared']), $actor);

    expect(PayrollSeed::count('pay_components'))->toBe(3);
});

it('answers a replay in the present state with nothing written, after a rename, a deactivation and a deletion (AC-72)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::componentBody();
    PayrollOps::createComponent($body, $actor);

    PayrollOps::updateComponent($body['component_id'], ['name' => 'Renamed'], $actor);
    PayrollOps::deactivateComponent($body['component_id'], $actor);
    PayrollOps::deleteComponent($body['component_id'], $actor);

    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::createComponent($body, $actor));
    $result = $captured['result'];

    expect($result->replayed)->toBeTrue()
        ->and($result->view->name)->toBe('Renamed')
        ->and($result->view->isActive)->toBeFalse()
        ->and($result->view->deletedAt)->not->toBeNull()
        ->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('refuses a replay that differs in the code, kind, calculation or taxable flag, and replays when only the name differs (AC-73)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::componentBody();
    PayrollOps::createComponent($body, $actor);

    foreach ([['code' => 'OTHER'], ['kind' => 'deduction', 'is_taxable' => false], ['calculation' => 'percent_of_basic'], ['is_taxable' => false]] as $change) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent([...$body, ...$change], $actor)))->toBe(['idempotency_conflict', 'component_id', []]);
    }

    expect(PayrollOps::createComponent([...$body, 'name' => 'A different name'], $actor)->replayed)->toBeTrue()
        ->and(PayrollSeed::count('pay_components'))->toBe(1);
});

it('leaves one row and one audit row after ten sends of one request, and two rows for two ids of equal content (AC-72)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::componentBody();

    foreach (range(1, 10) as $send) {
        expect(PayrollOps::createComponent($body, $actor)->replayed)->toBe($send > 1);
    }

    expect(PayrollSeed::count('pay_components'))->toBe(1)
        ->and(PayrollWorld::auditRows())->toHaveCount(1);

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent([...$body, 'component_id' => PayrollOps::ulid()], $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $body['component_id']]]);
});

it('refuses a caller without the key before it reads the body, with no statement and no field (AC-64, AC-70, AC-81)', function () {
    $malformed = ['nonsense' => ['x']];

    foreach ([null, 'not-a-ulid', PayrollWorld::nobody(), PayrollWorld::reader(), PayrollWorld::salaryManager()] as $actor) {
        $captured = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::createComponent($malformed, $actor)));

        expect($captured['result'])->toBe(['not_permitted', null, []])
            ->and($captured['begins'])->toBe(0);

        if ($actor === null || $actor === 'not-a-ulid') {
            expect($captured['statements'])->toBe([]);
        }
    }
});

it('judges the checks in AC-14 order: one request per adjacent pair reports the first (AC-14)', function () {
    $actor = PayrollWorld::definer();
    $good = PayrollOps::componentBody();
    $cases = [
        'unknown key before component_id' => [[...$good, 'component_id' => 'bad', 'extra' => 1], ['unknown_field', 'extra']],
        'component_id before code' => [[...$good, 'component_id' => 'bad', 'code' => ''], ['validation', 'component_id']],
        'code before name' => [[...$good, 'code' => '', 'name' => ''], ['invalid_code', 'code']],
        'name before kind' => [[...$good, 'name' => '', 'kind' => 'x'], ['validation', 'name']],
        'kind before calculation' => [[...$good, 'kind' => 'x', 'calculation' => 'x'], ['validation', 'kind']],
        'calculation before is_taxable' => [[...$good, 'calculation' => 'x', 'is_taxable' => 'x'], ['validation', 'calculation']],
        'is_taxable before the combination' => [[...$good, 'calculation' => 'percent_of_gross', 'is_taxable' => 'x'], ['validation', 'is_taxable']],
        'the combination before the replay' => [[...$good, 'calculation' => 'percent_of_gross'], ['base_not_allowed', 'calculation']],
    ];

    foreach ($cases as $label => [$body, $expected]) {
        $refusal = PayrollOps::refusal(fn () => PayrollOps::createComponent($body, $actor));

        expect([$refusal[0] ?? null, $refusal[1] ?? null])->toBe($expected, $label);
    }

    // The replay look-up comes before the state check: a stored id with another code is a conflict, not code_in_use.
    $held = PayrollSeed::component('HELD');
    $other = PayrollSeed::component('MINE');

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent([...$good, 'component_id' => $other, 'code' => 'held'], $actor)))->toBe(['idempotency_conflict', 'component_id', []])
        ->and($held)->not->toBe($other);
});

it('answers the winner when its own look misses once (the second look) and when it misses twice (the unique backstop), never as a database error (AC-81)', function () {
    $actor = PayrollWorld::definer();
    $body = PayrollOps::componentBody();
    PayrollOps::createComponent($body, $actor);

    foreach ([1, 2] as $misses) {
        app()->instance(PayComponentRows::class, new class(app(TenantConnection::class), $misses) extends PayComponentRows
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

        $result = app(CreatePayComponentHandler::class)->handle(new CreatePayComponent($body, $actor));

        expect($result->replayed)->toBeTrue('misses '.$misses)
            ->and(PayrollSeed::count('pay_components'))->toBe(1);
    }

    // The second look comes before the code look-up: with the code look-up honest (it would find the winner's code)
    // and the id look-up missing once, the request is still answered as the winner's replay (M20).
    app()->instance(PayComponentRows::class, new class(app(TenantConnection::class)) extends PayComponentRows
    {
        private int $idLooks = 0;

        public function byIdUnlocked(string $id): ?object
        {
            return ++$this->idLooks <= 1 ? null : parent::byIdUnlocked($id);
        }
    });

    expect(app(CreatePayComponentHandler::class)->handle(new CreatePayComponent($body, $actor))->replayed)->toBeTrue();

    // Two requests with one code under two ids: the second look-ups miss, the insert collides on the code, the backstop answers code_in_use.
    $other = PayrollOps::componentBody(['code' => 'transport']);
    app()->instance(PayComponentRows::class, new class(app(TenantConnection::class)) extends PayComponentRows
    {
        private int $codeLooks = 0;

        public function byCodeUnlocked(string $code): ?object
        {
            return ++$this->codeLooks <= 1 ? null : parent::byCodeUnlocked($code);
        }
    });

    expect(PayrollOps::refusal(fn () => app(CreatePayComponentHandler::class)->handle(new CreatePayComponent($other, $actor))))
        ->toBe(['code_in_use', 'code', ['holder_id' => $body['component_id']]]);
});

it('leaves no row when the audit write fails after the insert (AC-74)', function () {
    $actor = PayrollWorld::definer();
    $before = PayrollWorld::snapshot();

    expect(fn () => PayrollWorld::withFailingAudit(fn () => PayrollOps::createComponent(PayrollOps::componentBody(), $actor)))
        ->toThrow(RuntimeException::class)
        ->and(PayrollWorld::snapshot())->toBe($before);

    expect(PayrollOps::createComponent(PayrollOps::componentBody(), $actor)->replayed)->toBeFalse();
});
