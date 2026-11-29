<?php

declare(strict_types=1);

namespace Flexipos\Organization\Tests\Support;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\BranchTimezones;
use Flexipos\Organization\Support\DatabaseBranchTimezones;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 step 4 - DatabaseBranchTimezones (plan Ruling 2, D-8, D-60)
|--------------------------------------------------------------------------
|
| The published read of a branch's IANA zone. What is proved here: every
| branch a row names (an inactive one and a soft-deleted one are answered, as
| their punches keep the business dates that zone gave them),
| the zone as stored (a malformed one is returned for the caller to refuse,
| never replaced), an unknown id omitted, duplicates collapsed, the empty list
| answering nothing, and each tenant answering its own zones.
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

function branchTimezones(): BranchTimezones
{
    return app(BranchTimezones::class);
}

function branchWithZone(string $zone, bool $active = true, ?string $deletedAt = null): string
{
    $id = OrganizationSeed::branch($active);

    OrganizationSeed::connection()->table('branches')->where('id', $id)->update(['timezone' => $zone, 'deleted_at' => $deletedAt]);

    return $id;
}

it('is the contract organization binds', function () {
    expect(branchTimezones())->toBeInstanceOf(DatabaseBranchTimezones::class);
});

it('answers the zone of each live branch, keyed by its id', function () {
    $colombo = branchWithZone('Asia/Colombo');
    $london = branchWithZone('Europe/London');

    expect(branchTimezones()->timezonesOf([$colombo, $london]))->toBe([
        $colombo => 'Asia/Colombo',
        $london => 'Europe/London',
    ]);
});

it('answers a soft-deleted and an inactive branch, and omits an unknown id', function () {
    $live = branchWithZone('Asia/Colombo');
    $inactive = branchWithZone('Asia/Kolkata', false);
    $deleted = branchWithZone('Europe/London', true, '2026-11-01 00:00:00.000');
    $unknown = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    $answer = branchTimezones()->timezonesOf([$live, $inactive, $deleted, $unknown]);

    expect($answer)->toBe([$live => 'Asia/Colombo', $inactive => 'Asia/Kolkata', $deleted => 'Europe/London'])
        ->and($answer)->not->toHaveKey($unknown);
});

it('collapses duplicates, answers nothing for an empty list, and does not fold case for the caller', function () {
    $id = branchWithZone('Asia/Colombo');

    expect(branchTimezones()->timezonesOf([$id, $id, $id]))->toBe([$id => 'Asia/Colombo'])
        ->and(branchTimezones()->timezonesOf([]))->toBe([])
        // The caller folds to upper case first; a lower-case id is not a branch.
        ->and(branchTimezones()->timezonesOf([strtolower($id)]))->toBe([]);
});

it('returns a zone as stored, even one nothing can parse, so the caller can fail closed', function () {
    $id = branchWithZone('Not/AZone');

    expect(branchTimezones()->timezonesOf([$id]))->toBe([$id => 'Not/AZone']);
});

it('answers each tenant its own zones', function () {
    AccessTenantFixture::switchTo('tenant-a');
    $inA = branchWithZone('Asia/Colombo');
    AccessTenantFixture::switchTo('tenant-b');
    $inB = branchWithZone('Europe/London');

    expect(branchTimezones()->timezonesOf([$inA, $inB]))->toBe([$inB => 'Europe/London']);

    AccessTenantFixture::switchTo('tenant-a');

    expect(branchTimezones()->timezonesOf([$inA, $inB]))->toBe([$inA => 'Asia/Colombo']);
});
