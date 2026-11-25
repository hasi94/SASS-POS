<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Registry\PermissionRegistry;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrOperations;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 9 - AC-13, the operations sweep
|--------------------------------------------------------------------------
|
| Enumerates the operations from the package's own `Features` directory,
| prints each with the one key it checks, and asserts every key is in the
| registry. Its mutation controls feed the rule a scratch operation with no
| key and one naming `hr.nope.view`: both are reported, and the real set
| reports nothing.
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
function hrRegisteredKeys(): array
{
    /** @var PermissionRegistry $registry */
    $registry = app(PermissionRegistry::class);

    return $registry->keys();
}

it('prints every operation with its one key, and every key is registered (AC-13)', function () {
    $operations = HrOperations::all();

    foreach ($operations as $operation) {
        fwrite(STDOUT, sprintf("\n%-24s %s", $operation['slice'], $operation['permission'] ?? '(none)'));
    }

    fwrite(STDOUT, "\n".count($operations)." operations\n");

    expect($operations)->not->toBe([])
        ->and(HrOperations::violations($operations, hrRegisteredKeys()))->toBe([]);

    foreach ($operations as $operation) {
        expect(HrPermissions::KEYS)->toContain($operation['permission']);
    }
});

it('reports a scratch operation with no key and one naming an unregistered key (the mutation controls)', function () {
    $noKey = HrOperations::describe('ScratchNoKey', new class
    {
        public const NOTHING = 'hr.departments.view';
    });

    $unregistered = HrOperations::describe('ScratchNope', new class
    {
        public const PERMISSION = 'hr.nope.view';
    });

    $problems = HrOperations::violations([$noKey, $unregistered], hrRegisteredKeys());

    expect($problems)->toHaveCount(2)
        ->and($problems[0])->toContain('ScratchNoKey')
        ->and($problems[1])->toContain('hr.nope.view');

    // And the same rule over a real handler plus the scratch pair still
    // reports exactly the scratch pair.
    $real = HrOperations::describe('CreateDepartment', CreateDepartmentHandler::class);

    expect(HrOperations::violations([$real, $noKey, $unregistered], hrRegisteredKeys()))->toHaveCount(2);
});

it('lists every HR audit action under module hr with its handler constant', function () {
    $actions = [];

    foreach (HrOperations::all() as $operation) {
        foreach ($operation['actions'] as $action) {
            $actions[] = $action;
        }
    }

    sort($actions);
    $declared = HrAuditActions::ALL;
    sort($declared);

    expect($actions)->toBe($declared)
        ->and($actions)->toBe(array_values(array_unique($actions)));
});
