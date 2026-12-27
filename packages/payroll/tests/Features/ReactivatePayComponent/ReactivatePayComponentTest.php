<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ReactivatePayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E3 - ReactivatePayComponent (AC-16)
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

it('makes an inactive component active again and writes one audit row (AC-16)', function () {
    $component = PayrollSeed::component('MEAL', ['is_active' => false]);

    expect(PayrollOps::reactivateComponent($component, PayrollWorld::definer())->isActive)->toBeTrue();

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('pay_component_reactivated')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'MEAL', 'is_active' => true]);
});

it('refuses an active, unknown and soft-deleted component, and a malformed id first (AC-16)', function () {
    $actor = PayrollWorld::definer();
    $active = PayrollSeed::component('ON');
    $gone = PayrollSeed::component('GONE', ['is_active' => false, 'deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::reactivateComponent($active, $actor)))->toBe(['already_active', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateComponent(PayrollOps::ulid(), $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateComponent($gone, $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateComponent(12, $actor)))->toBe(['validation', 'component_id', []]);
});

it('round-trips with deactivate and needs the manage key (AC-16, AC-63)', function () {
    $component = PayrollSeed::component('MEAL');
    $actor = PayrollWorld::definer();

    PayrollOps::deactivateComponent($component, $actor);
    PayrollOps::reactivateComponent($component, $actor);

    expect(PayrollSeed::row('pay_components', $component)['is_active'])->toBe(1)
        ->and(PayrollWorld::auditRows())->toHaveCount(2)
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateComponent($component, PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});
