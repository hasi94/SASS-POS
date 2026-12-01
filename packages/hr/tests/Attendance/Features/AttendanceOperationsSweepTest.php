<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Registry\PermissionRegistry;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceOperations;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 10 - AC-10, the attendance operations sweep
|--------------------------------------------------------------------------
|
| Enumerates the operations from the package's own `Attendance/Features`
| directory, prints each with the key (or the two keys) it checks, and asserts
| every key is in the registry and every operation names one. Exactly two
| operations name two keys (D-45): the clock event and the clock-status read.
|
| Its mutation controls feed the rule a scratch operation with no key and one
| naming `hr.nope.view`: both are reported, and the real set reports nothing.
| The contract methods of section K are not operations and are listed apart.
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
function attRegisteredKeys(): array
{
    /** @var PermissionRegistry $registry */
    $registry = app(PermissionRegistry::class);

    return $registry->keys();
}

it('prints every operation with its key or keys, and every key is registered (AC-10)', function () {
    $operations = AttendanceOperations::all();

    foreach ($operations as $operation) {
        fwrite(STDOUT, sprintf("\n%-24s %s", $operation['slice'], implode('  +  ', AttendanceOperations::keysOf($operation)) ?: '(none)'));
    }

    fwrite(STDOUT, "\n".count($operations)." attendance operations\n");

    expect($operations)->not->toBe([])
        ->and(AttendanceOperations::violations($operations, attRegisteredKeys()))->toBe([]);

    foreach ($operations as $operation) {
        foreach (AttendanceOperations::keysOf($operation) as $key) {
            expect(AttendancePermissions::KEYS)->toContain($key);
        }
    }
});

it('lets exactly the clock event and the clock-status read name two keys, and prints both (AC-10, D-45)', function () {
    $two = [];

    foreach (AttendanceOperations::all() as $operation) {
        if (count(AttendanceOperations::keysOf($operation)) > 1) {
            $two[$operation['slice']] = AttendanceOperations::keysOf($operation);
        }
    }

    foreach ($two as $slice => $keys) {
        fwrite(STDOUT, sprintf("\n%-24s %s", $slice, implode('  +  ', $keys)));
    }

    fwrite(STDOUT, "\n");

    $allowed = ['RecordClockEvent', 'GetClockStatus'];

    expect(array_diff(array_keys($two), $allowed))->toBe([]);
});

it('reports a scratch operation with no key and one naming an unregistered key (the mutation controls)', function () {
    $noKey = AttendanceOperations::describe('ScratchNoKey', new class
    {
        public const NOTHING = 'hr.shifts.view';
    });

    $unregistered = AttendanceOperations::describe('ScratchNope', new class
    {
        public const PERMISSION = 'hr.nope.view';
    });

    $second = AttendanceOperations::describe('ScratchSecond', new class
    {
        public const PERMISSION = 'hr.shifts.view';

        public const PERMISSION_OTHERS = 'hr.nope.others';
    });

    $problems = AttendanceOperations::violations([$noKey, $unregistered, $second], attRegisteredKeys());

    expect($problems)->toHaveCount(3)
        ->and($problems[0])->toContain('ScratchNoKey')
        ->and($problems[1])->toContain('hr.nope.view')
        ->and($problems[2])->toContain('hr.nope.others');

    // The same rule over the real set plus the scratch trio still reports exactly the scratch trio.
    expect(AttendanceOperations::violations([...AttendanceOperations::all(), $noKey, $unregistered, $second], attRegisteredKeys()))->toHaveCount(3);
});

it('keeps every handler action inside the declared attendance audit actions, and lists the ones no handler owns (AC-72)', function () {
    $actions = [];

    foreach (AttendanceOperations::all() as $operation) {
        foreach ($operation['actions'] as $action) {
            $actions[] = $action;
        }
    }

    // The four actions written by the overtime reactor and the payroll lock are not operations of their own.
    $unowned = array_values(array_diff(AttendanceAuditActions::ALL, $actions));

    fwrite(STDOUT, "\nhandler actions: ".implode(', ', $actions)."\nactions with no handler of their own: ".implode(', ', $unowned)."\n");

    expect(array_diff($actions, AttendanceAuditActions::ALL))->toBe([])
        ->and($actions)->toBe(array_values(array_unique($actions)))
        ->and(array_diff($unowned, ['overtime_reopened', 'overtime_cancelled', 'attendance_days_locked', 'attendance_days_unlocked']))->toBe([]);
});

it('lists the payroll contract methods apart from the operations (AC-10, section K)', function () {
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(PayrollAttendance::class))->getMethods(),
    );

    sort($methods);

    fwrite(STDOUT, "\ncontract methods (not operations): ".implode(', ', $methods)."\n");

    $slices = array_map(static fn (array $operation): string => $operation['slice'], AttendanceOperations::all());

    expect($methods)->toBe(['days', 'lock', 'readiness', 'totals', 'unlock'])
        ->and(array_intersect(array_map('ucfirst', $methods), $slices))->toBe([]);
});
