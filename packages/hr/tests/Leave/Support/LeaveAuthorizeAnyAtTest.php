<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 3 - Authorize::requireAnyAt (Ruling 3, AC-11, D-43)
|--------------------------------------------------------------------------
|
| The first stage of a cancellation: either key at the stated branch passes;
| neither refuses naming the first key and nothing finer; no branch refuses
| (a branch-scoped key asked with no branch is refused for every holder); a
| null actor refuses; a holder at another branch refuses.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function leaveAuthorize(): Authorize
{
    return app(Authorize::class);
}

/** The six leave keys as `permissions` rows, the way the registry sync would have written them. */
function leaveRegisterLeavePermissions(): void
{
    foreach (LeavePermissions::declarations() as $declaration) {
        HrSeed::connection()->table('permissions')->insertOrIgnore([
            'key' => $declaration->key, 'module' => $declaration->module, 'group' => $declaration->group,
            'description' => $declaration->description, 'is_branch_scoped' => $declaration->isBranchScoped,
        ]);
    }
}

/**
 * @param  list<string>  $keys
 */
function leaveAnyAtRefusal(?string $actor, array $keys, ?string $branch): ?HrRefused
{
    try {
        leaveAuthorize()->requireAnyAt($actor, $keys, $branch);

        return null;
    } catch (HrRefused $refused) {
        return $refused;
    }
}

it('passes an actor holding either key at the branch, each on its own (AC-11)', function () {
    leaveRegisterLeavePermissions();
    $x = AccessSeed::branch();
    $keys = [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS];
    $own = AccessSeed::actorHolding('own', [LeavePermissions::REQUEST], $x);
    $others = AccessSeed::actorHolding('others', [LeavePermissions::REQUEST_OTHERS], $x);
    $both = AccessSeed::actorHolding('both', $keys, $x);

    foreach ([$own, $others, $both] as $actor) {
        expect(leaveAnyAtRefusal($actor, $keys, $x))->toBeNull();
    }
});

it('refuses an actor holding neither key, naming the first key and nothing finer (AC-11)', function () {
    leaveRegisterLeavePermissions();
    $x = AccessSeed::branch();
    $keys = [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS];
    $viewer = AccessSeed::actorHolding('viewer', [LeavePermissions::VIEW, LeavePermissions::APPROVE], $x);
    $nobody = AccessSeed::actorHolding('nobody', []);

    foreach ([$viewer, $nobody] as $actor) {
        $refusal = leaveAnyAtRefusal($actor, $keys, $x);

        expect($refusal)->not->toBeNull()
            ->and($refusal->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refusal->context)->toBe(['permission' => LeavePermissions::REQUEST])
            ->and($refusal->getMessage())->toBe('The permission ['.LeavePermissions::REQUEST.'] is required.');
    }

    // The order of the list decides which key is named, and nothing else is told.
    $reversed = leaveAnyAtRefusal($nobody, array_reverse($keys), $x);

    expect($reversed)->not->toBeNull()
        ->and($reversed->context)->toBe(['permission' => LeavePermissions::REQUEST_OTHERS]);
});

it('refuses a holder at another branch, and refuses every holder when no branch is stated (AC-11)', function () {
    leaveRegisterLeavePermissions();
    $x = AccessSeed::branch();
    $y = AccessSeed::branch();
    $keys = [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS];
    $atX = AccessSeed::actorHolding('at-x', [LeavePermissions::REQUEST], $x);
    $everywhere = AccessSeed::actorHolding('everywhere', [LeavePermissions::REQUEST_OTHERS]);

    expect(leaveAnyAtRefusal($atX, $keys, $x))->toBeNull()
        ->and(leaveAnyAtRefusal($atX, $keys, $y))->not->toBeNull()
        // A company-wide grant satisfies any branch, and still not "no branch".
        ->and(leaveAnyAtRefusal($everywhere, $keys, $y))->toBeNull()
        ->and(leaveAnyAtRefusal($atX, $keys, null))->not->toBeNull()
        ->and(leaveAnyAtRefusal($everywhere, $keys, null))->not->toBeNull();
});

it('refuses a null actor, even at a branch where somebody holds a key (AC-11)', function () {
    leaveRegisterLeavePermissions();
    $x = AccessSeed::branch();
    AccessSeed::actorHolding('at-x', [LeavePermissions::REQUEST], $x);

    $refusal = leaveAnyAtRefusal(null, [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS], $x);

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe(HrRefusal::NotPermitted);
});

it('is satisfied by one key alone when the list holds one key (AC-11)', function () {
    leaveRegisterLeavePermissions();
    $x = AccessSeed::branch();
    $approver = AccessSeed::actorHolding('approver', [LeavePermissions::APPROVE], $x);

    expect(leaveAnyAtRefusal($approver, [LeavePermissions::APPROVE], $x))->toBeNull()
        ->and(leaveAnyAtRefusal($approver, [LeavePermissions::REQUEST], $x))->not->toBeNull();
});
