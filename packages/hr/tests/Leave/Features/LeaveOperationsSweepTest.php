<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Registry\PermissionRegistry;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 9 - AC-10, the leave operations sweep
|--------------------------------------------------------------------------
|
| Enumerates the operations from the package's own `Leave/Features` directory,
| prints each with the key (or the two keys) it checks, and asserts every key is
| in the registry and every operation names one. Exactly three operations name
| two keys (the request, the cancellation and the balance read), and the test
| prints both keys of each; none of them exists yet, and the set the test allows
| is what arrives with them.
|
| Its mutation controls feed the rule a scratch operation with no key and one
| naming `hr.nope.view`: both are reported, and the real set reports nothing.
| The contract methods are not operations and are listed apart.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return list<string>
 */
function leaveRegisteredKeys(): array
{
    /** @var PermissionRegistry $registry */
    $registry = app(PermissionRegistry::class);

    return $registry->keys();
}

it('prints every operation with its key or keys, and every key is registered (AC-10)', function () {
    $operations = LeaveOperations::all();

    foreach ($operations as $operation) {
        fwrite(STDOUT, sprintf("\n%-24s %s", $operation['slice'], implode('  +  ', LeaveOperations::keysOf($operation)) ?: '(none)'));
    }

    fwrite(STDOUT, "\n".count($operations)." leave operations\n");

    expect($operations)->not->toBe([])
        ->and(LeaveOperations::violations($operations, leaveRegisteredKeys()))->toBe([]);

    foreach ($operations as $operation) {
        foreach (LeaveOperations::keysOf($operation) as $key) {
            expect(LeavePermissions::KEYS)->toContain($key);
        }
    }
});

it('lets exactly the request, the cancellation and the balance read name two keys, and prints them (AC-10)', function () {
    $two = [];

    foreach (LeaveOperations::all() as $operation) {
        if (count(LeaveOperations::keysOf($operation)) > 1) {
            $two[$operation['slice']] = LeaveOperations::keysOf($operation);
        }
    }

    foreach ($two as $slice => $keys) {
        fwrite(STDOUT, sprintf("\n%-24s %s", $slice, implode('  +  ', $keys)));
    }

    fwrite(STDOUT, "\n");

    $allowed = ['RequestLeave', 'CancelLeave', 'GetLeaveBalances'];

    expect(array_diff(array_keys($two), $allowed))->toBe([]);

    // Each of the three names the own key first and the key for another employee second, once it exists.
    foreach ($two as $slice => $keys) {
        expect([$slice => $keys[0]])->toBe([$slice => LeavePermissions::REQUEST]);
    }
});

it('reports a scratch operation with no key and one naming an unregistered key (the mutation controls)', function () {
    $noKey = LeaveOperations::describe('ScratchNoKey', new class
    {
        public const NOTHING = 'hr.leave.view';
    });

    $unregistered = LeaveOperations::describe('ScratchNope', new class
    {
        public const PERMISSION = 'hr.nope.view';
    });

    $second = LeaveOperations::describe('ScratchSecond', new class
    {
        public const PERMISSION = 'hr.leave.view';

        public const PERMISSION_OTHERS = 'hr.nope.others';
    });

    $problems = LeaveOperations::violations([$noKey, $unregistered, $second], leaveRegisteredKeys());

    expect($problems)->toHaveCount(3)
        ->and($problems[0])->toContain('ScratchNoKey')
        ->and($problems[1])->toContain('hr.nope.view')
        ->and($problems[2])->toContain('hr.nope.others');

    // The same rule over the real set plus the scratch trio still reports exactly the scratch trio.
    expect(LeaveOperations::violations([...LeaveOperations::all(), $noKey, $unregistered, $second], leaveRegisteredKeys()))->toHaveCount(3);
});

it('keeps every handler action inside the declared leave audit actions, none duplicated and none unowned (AC-63)', function () {
    $actions = [];

    foreach (LeaveOperations::all() as $operation) {
        foreach ($operation['actions'] as $action) {
            $actions[] = $action;
        }
    }

    sort($actions);
    $declared = LeaveAuditActions::ALL;
    sort($declared);

    fwrite(STDOUT, "\nhandler actions: ".implode(', ', $actions)."\n");

    expect(array_diff($actions, LeaveAuditActions::ALL))->toBe([])
        ->and($actions)->toBe(array_values(array_unique($actions)))
        // Every declared action belongs to a handler that exists: the list grows with each slice and never ahead of one.
        ->and($declared)->toBe($actions);
});

it('has each handler declare the refusals it can raise, as a list of HrRefusal cases (the feed of the AC-68 sweep)', function () {
    foreach (LeaveOperations::all() as $operation) {
        expect([$operation['slice'] => $operation['refusals'] !== []])->toBe([$operation['slice'] => true]);
    }
});

it('lists the payroll contract methods apart from the operations (AC-10)', function () {
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(PayrollLeave::class))->getMethods(),
    );

    sort($methods);

    fwrite(STDOUT, "\ncontract methods (not operations): ".implode(', ', $methods)."\n");

    $slices = array_map(static fn (array $operation): string => $operation['slice'], LeaveOperations::all());

    expect($methods)->toBe(['days', 'readiness', 'totals'])
        ->and(array_intersect(array_map('ucfirst', $methods), $slices))->toBe([]);
});
