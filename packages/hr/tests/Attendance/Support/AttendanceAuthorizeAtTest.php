<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 5 - Authorize::requireAt and holdsAt (Ruling 3, D-5, D-44)
|--------------------------------------------------------------------------
|
| The branch-scoped check. What is proved here: a holder granted at branch X
| passes at X and is refused at Y; a company-wide grant passes at any branch;
| a branch-scoped key asked with no branch is refused (even for a company-wide
| holder: the resolver will not pick a branch for the caller); a company-wide
| key is satisfied by a company-wide grant at any branch; a null actor and an
| actor with nothing are refused; the existing `require` and `holds` still ask
| at no branch.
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

function attAuthorize(): Authorize
{
    return app(Authorize::class);
}

/** The ten attendance keys as `permissions` rows, the way the registry sync would have written them. */
function attRegisterAttendancePermissions(): void
{
    foreach (AttendancePermissions::declarations() as $declaration) {
        HrSeed::connection()->table('permissions')->insertOrIgnore([
            'key' => $declaration->key, 'module' => $declaration->module, 'group' => $declaration->group,
            'description' => $declaration->description, 'is_branch_scoped' => $declaration->isBranchScoped,
        ]);
    }
}

it('passes a holder granted at branch X at X, and refuses the same holder at Y (AC-11)', function () {
    attRegisterAttendancePermissions();
    $x = AccessSeed::branch();
    $y = AccessSeed::branch();
    $actor = AccessSeed::actorHolding('clerk', [AttendancePermissions::ATTENDANCE_CLOCK], $x);

    expect(attAuthorize()->holdsAt($actor, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toBeTrue()
        ->and(attAuthorize()->holdsAt($actor, AttendancePermissions::ATTENDANCE_CLOCK, $y))->toBeFalse();

    attAuthorize()->requireAt($actor, AttendancePermissions::ATTENDANCE_CLOCK, $x);

    try {
        attAuthorize()->requireAt($actor, AttendancePermissions::ATTENDANCE_CLOCK, $y);
        $refusal = null;
    } catch (HrRefused $refused) {
        $refusal = $refused;
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refusal->context)->toBe(['permission' => AttendancePermissions::ATTENDANCE_CLOCK]);
});

it('refuses a branch-scoped key asked with no branch, for a branch holder and a company-wide holder alike (AC-11)', function () {
    attRegisterAttendancePermissions();
    $x = AccessSeed::branch();
    $atX = AccessSeed::actorHolding('clerk', [AttendancePermissions::ATTENDANCE_CLOCK], $x);
    $everywhere = AccessSeed::actorHolding('manager', [AttendancePermissions::ATTENDANCE_CLOCK]);

    expect(attAuthorize()->holdsAt($atX, AttendancePermissions::ATTENDANCE_CLOCK, null))->toBeFalse()
        ->and(attAuthorize()->holdsAt($everywhere, AttendancePermissions::ATTENDANCE_CLOCK, null))->toBeFalse()
        // Control: the same company-wide holder passes once a branch is named.
        ->and(attAuthorize()->holdsAt($everywhere, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toBeTrue()
        // The plain check asks at no branch, so a scoped key is never held by it.
        ->and(attAuthorize()->holds($atX, AttendancePermissions::ATTENDANCE_CLOCK))->toBeFalse()
        ->and(attAuthorize()->holds($everywhere, AttendancePermissions::ATTENDANCE_CLOCK))->toBeFalse();

    expect(fn () => attAuthorize()->requireAt($everywhere, AttendancePermissions::ATTENDANCE_CLOCK, null))
        ->toThrow(HrRefused::class);
});

it('lets a company-wide grant satisfy any branch, and a company-wide key be asked at one (AC-11)', function () {
    attRegisterAttendancePermissions();
    $x = AccessSeed::branch();
    $y = AccessSeed::branch();
    $manager = AccessSeed::actorHolding('manager', [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, AttendancePermissions::SHIFTS_VIEW]);

    expect(attAuthorize()->holdsAt($manager, AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, $x))->toBeTrue()
        ->and(attAuthorize()->holdsAt($manager, AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, $y))->toBeTrue()
        ->and(attAuthorize()->holdsAt($manager, AttendancePermissions::SHIFTS_VIEW, $x))->toBeTrue()
        ->and(attAuthorize()->holds($manager, AttendancePermissions::SHIFTS_VIEW))->toBeTrue();
});

it('refuses a null actor, an actor holding nothing, and a key held by nobody (AC-11)', function () {
    attRegisterAttendancePermissions();
    $x = AccessSeed::branch();
    $nobody = AccessSeed::actorHolding('nobody', []);
    $other = AccessSeed::actorHolding('other', [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $x);

    expect(attAuthorize()->holdsAt(null, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toBeFalse()
        ->and(attAuthorize()->holdsAt($nobody, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toBeFalse()
        // Holding `clock_others` alone is not holding `clock`: each key is its own question.
        ->and(attAuthorize()->holdsAt($other, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toBeFalse()
        ->and(attAuthorize()->holdsAt($other, AttendancePermissions::ATTENDANCE_CLOCK_OTHERS, $x))->toBeTrue();

    expect(fn () => attAuthorize()->requireAt(null, AttendancePermissions::ATTENDANCE_CLOCK, $x))->toThrow(HrRefused::class)
        ->and(fn () => attAuthorize()->requireAt($nobody, AttendancePermissions::SHIFTS_VIEW, null))->toThrow(HrRefused::class);
});

it('names the key and nothing finer in the refusal', function () {
    attRegisterAttendancePermissions();
    $x = AccessSeed::branch();
    $actor = AccessSeed::actorHolding('nobody', []);

    try {
        attAuthorize()->requireAt($actor, AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME, $x);
        $message = '(no refusal)';
    } catch (HrRefused $refused) {
        $message = $refused->getMessage();
    }

    expect($message)->toBe('The permission ['.AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME.'] is required.')
        ->and($message)->not->toContain($x);
});
