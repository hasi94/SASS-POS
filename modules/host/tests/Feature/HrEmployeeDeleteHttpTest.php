<?php

use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistry;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryHandler;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Auth\Features\IssueTokenPair\IssueTokenPair;
use Flexipos\Auth\Features\IssueTokenPair\IssueTokenPairHandler;
use Flexipos\Auth\Tokens\TokenClaims;
use Flexipos\Contracts\Access\EmployeeClaims;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Tenancy\Contracts\TenantDatabaseRepository;
use Flexipos\Kernel\Tenancy\Contracts\TenantMigrationTargetRepository;

use function Pest\Laravel\json;

/*
|--------------------------------------------------------------------------
| T-038 step 18 - the employee delete route says has_dependents and nothing
| more (AC-85, D-43)
|--------------------------------------------------------------------------
|
| Access's EXISTING delete route, through the real middleware, the real
| controller and the real HR provider. When the employee heads a live
| department the answer is 403 with a body EXACTLY equal to
| `{"error":"has_dependents"}`: no detail key, no kind, no id. The kind
| travels on the in-process refusal only, and `AccessRefusals::refused()` is
| unchanged.
|
| The control is the same request after the head is cleared: 200.
|
| The harness is a renamed copy of QaAccessHttpSurfaceTest's world (global
| function names in Pest files must be unique).
*/

require_once __DIR__.'/../../../../packages/auth/tests/Support/auth-fixture.php';
require_once __DIR__.'/../../../../packages/kernel/tests/Support/tenancy-fixture.php';

const HR_HTTP_CLOCK = '2026-11-10 10:00:00.000';

const HR_HTTP_KID = 'hr-http-key';

beforeEach(function () {
    authFixtureClockAt(HR_HTTP_CLOCK);
    authFixtureMigrateMaster();
    authFixtureInstallKey(HR_HTTP_KID);

    AccessTenantFixture::boot();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array<string, string>
 */
function hrHttpWorld(): array
{
    $userId = authFixtureUser('hr-owner@example.com');
    $tenantId = authFixtureTenant('hr-shop-a');

    authFixtureMembership($tenantId, $userId);

    $mapping = tenancyFixtureMapping();
    $record = $mapping['tenant-a'];
    $record['schema_version'] = AccessTenantFixture::topVersion();

    config()->set('tenancy.databases', [$tenantId => $record, 'tenant-a' => $record]);
    config()->set('tenancy.required_schema_version', AccessTenantFixture::topVersion());

    app()->forgetInstance(TenantDatabaseRepository::class);
    app()->forgetInstance(TenantMigrationTargetRepository::class);
    app()->forgetScopedInstances();

    hrHttpInTenant(function (): void {
        /** @var SyncPermissionRegistryHandler $sync */
        $sync = app(SyncPermissionRegistryHandler::class);
        $sync->handle(new SyncPermissionRegistry);
    });

    return ['user' => $userId, 'tenant' => $tenantId];
}

function hrHttpInTenant(callable $work): mixed
{
    AccessTenantFixture::switchTo('tenant-a');

    try {
        return $work();
    } finally {
        tenancy()->leave();
    }
}

function hrHttpToken(string $userId, string $tenantId, string $employeeId): string
{
    /** @var IssueTokenPairHandler $handler */
    $handler = app(IssueTokenPairHandler::class);

    return $handler->handle(new IssueTokenPair(
        tokenType: TokenClaims::TYPE_TENANT,
        userId: $userId,
        tenantId: $tenantId,
        employeeClaims: hrHttpInTenant(static fn (): EmployeeClaims => AccessSeed::tokenClaims($employeeId)),
    ))->accessToken;
}

it('answers 403 with exactly {"error":"has_dependents"} when the employee heads a live department, and 200 once the head is cleared (AC-85, D-43)', function () {
    $world = hrHttpWorld();

    [$actor, $target, $department] = hrHttpInTenant(static function (): array {
        $actor = AccessSeed::actorHolding('hr-http-actor', ['employees.manage']);
        $target = AccessSeed::employee('hr-http-head');

        return [$actor, $target, HrSeed::department('HD1', ['manager_employee_id' => $target])];
    });

    $headers = ['Authorization' => 'Bearer '.hrHttpToken($world['user'], $world['tenant'], $actor)];

    $refused = json('DELETE', '/api/v1/access/employees/'.$target, [], $headers);

    $refused->assertStatus(403);

    // The whole body, byte for byte: no detail key, no kind, no id.
    expect($refused->getContent())->toBe('{"error":"has_dependents"}')
        ->and($refused->json())->toBe(['error' => 'has_dependents']);

    $deletedAt = hrHttpInTenant(static fn () => AccessSeed::employeeRow($target)['deleted_at']);

    expect($deletedAt)->toBeNull();

    // The control: the same request after the head is cleared.
    hrHttpInTenant(static function () use ($department): void {
        HrSeed::connection()->table('departments')->where('id', $department)->update(['manager_employee_id' => null]);
    });

    json('DELETE', '/api/v1/access/employees/'.$target, [], $headers)->assertOk();

    expect(hrHttpInTenant(static fn () => AccessSeed::employeeRow($target)['deleted_at']))->not->toBeNull();
});
