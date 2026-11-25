<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Departments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartment;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartmentHandler;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartment;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartment;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartmentHandler;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartment;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 10 - AC-30, a department write is one transaction
|--------------------------------------------------------------------------
|
| The handler seam: the audit trail is replaced by a decorator that writes
| the real row and THEN throws, so the change and the audit row have both
| been made when the failure arrives. Neither may persist. The control is
| the same operation through the same decorator without the throw: both
| persist, so the red half is not a decorator that breaks everything.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Seed what the named write needs and return the write, as a call on an
 * actor.
 *
 * @return callable(string): mixed
 */
function atomicWrite(string $name): callable
{
    return match ($name) {
        'CreateDepartment' => fn (string $a) => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => 'N1', 'name' => 'New'], $a)),
        'UpdateDepartment' => (function (): callable {
            $id = HrSeed::department('D1');

            return fn (string $a) => app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($id, ['name' => 'Changed'], $a));
        })(),
        'MoveDepartment' => (function (): callable {
            $id = HrSeed::department('D1');
            $to = HrSeed::department('D2');

            return fn (string $a) => app(MoveDepartmentHandler::class)->handle(new MoveDepartment($id, $to, $a));
        })(),
        'DeactivateDepartment' => (function (): callable {
            $id = HrSeed::department('D1');

            return fn (string $a) => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $a));
        })(),
        'ReactivateDepartment' => (function (): callable {
            $id = HrSeed::department('D1', ['is_active' => false]);

            return fn (string $a) => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($id, $a));
        })(),
        'DeleteDepartment' => (function (): callable {
            $id = HrSeed::department('D1');

            return fn (string $a) => app(DeleteDepartmentHandler::class)->handle(new DeleteDepartment($id, $a));
        })(),
        default => throw new \InvalidArgumentException($name),
    };
}

/**
 * Replace the audit trail with one that records for real, then optionally
 * throws.
 */
function atomicAudit(bool $throwAfter): void
{
    $real = app(AuditTrail::class);

    app()->bind(AuditTrail::class, fn () => new class($real, $throwAfter) implements AuditTrail
    {
        public function __construct(private readonly AuditTrail $inner, private readonly bool $throwAfter) {}

        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);

            if ($this->throwAfter) {
                throw new RuntimeException('forced failure after the change and the audit row');
            }
        }
    });
}

$writes = ['CreateDepartment', 'UpdateDepartment', 'MoveDepartment', 'DeactivateDepartment', 'ReactivateDepartment', 'DeleteDepartment'];

it('persists neither the change nor the audit row when the write fails after both (AC-30)', function (string $name) {
    $actor = HrSeed::actor('writer', HrPermissions::DEPARTMENTS_MANAGE);
    $write = atomicWrite($name);
    $before = HrSeed::snapshot('departments');

    atomicAudit(true);

    expect(fn () => $write($actor))->toThrow(RuntimeException::class, 'forced failure');

    expect(HrSeed::snapshot('departments'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
})->with($writes);

it('persists both when the same write is not failed (the control of AC-30)', function (string $name) {
    $actor = HrSeed::actor('writer', HrPermissions::DEPARTMENTS_MANAGE);
    $write = atomicWrite($name);
    $before = HrSeed::snapshot('departments');

    atomicAudit(false);

    $write($actor);

    expect(HrSeed::snapshot('departments'))->not->toBe($before)
        ->and(HrSeed::audit())->toHaveCount(1);
})->with($writes);
