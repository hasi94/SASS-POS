<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DeleteDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\HrReferrer;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignation;
use Flexipos\Hr\Features\DeleteDesignation\DeleteDesignationHandler;
use Flexipos\Hr\Features\GetDesignation\GetDesignation;
use Flexipos\Hr\Features\GetDesignation\GetDesignationHandler;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\FakeHrReferrers;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - DeleteDesignation (AC-37, AC-86, AC-87, D-46)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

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

function deleteDesignationActor(): string
{
    return HrSeed::actor('deleter-'.uniqid(), ...HrPermissions::KEYS);
}

function deleteDesignation(string $id, string $actor): void
{
    app(DeleteDesignationHandler::class)->handle(new DeleteDesignation($id, $actor));
}

it('soft-deletes a designation with no referrer, keeps the code reserved and hides it from reads (AC-37)', function () {
    $actor = deleteDesignationActor();
    $id = HrSeed::designation('G1');
    HrSeed::designation('G2');

    deleteDesignation($id, $actor);

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('designations', $id)['deleted_at'])->not->toBeNull()
        ->and($audit['action'])->toBe('designation_deleted')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before']['deleted_at'])->toBeNull()
        ->and(array_column(app(ListDesignationsHandler::class)->handle(new ListDesignations([], null, null, $actor))->items, 'code'))->toBe(['G2']);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetDesignationHandler::class)->handle(new GetDesignation($id, $actor)));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => app(CreateDesignationHandler::class)->handle(new CreateDesignation(['code' => 'g1', 'name' => 'again', 'level' => 1], $actor)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => deleteDesignation($id, $actor));

    // No second audit row, and no row was ever hard-deleted (AC-87).
    expect(HrSeed::audit())->toHaveCount(1)
        ->and(HrSeed::connection()->table('designations')->count())->toBe(2);
});

it('refuses while a live profile holds it, and succeeds after the last profile moves away (AC-37, D-46)', function () {
    $actor = deleteDesignationActor();
    $id = HrSeed::designation('G1');
    $live = HrSeed::employee('live-worker');
    $gone = HrSeed::employee('gone-worker', ['deleted_at' => HrSeed::NOW]);
    HrSeed::profile($live, ['designation_id' => $id]);
    HrSeed::profile($gone, ['designation_id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => deleteDesignation($id, $actor));

    // One live profile is counted; the retained one is not.
    expect($refused->context['referrers'])->toBe(['employee_profiles' => 1])
        ->and(HrSeed::row('designations', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    HrSeed::connection()->table('employee_profiles')->where('employee_id', $live)->update(['designation_id' => null]);

    deleteDesignation($id, $actor);

    expect(HrSeed::row('designations', $id)['deleted_at'])->not->toBeNull();
});

it('does not let a retained profile of a soft-deleted employee alone block the delete (D-46)', function () {
    $actor = deleteDesignationActor();
    $id = HrSeed::designation('G1');
    HrSeed::profile(HrSeed::employee('gone-worker', ['deleted_at' => HrSeed::NOW]), ['designation_id' => $id]);

    deleteDesignation($id, $actor);

    expect(HrSeed::row('designations', $id)['deleted_at'])->not->toBeNull();
});

it('still refuses a deactivated designation that has a live profile (AC-37)', function () {
    $actor = deleteDesignationActor();
    $id = HrSeed::designation('G1', ['is_active' => false]);
    HrSeed::profile(HrSeed::employee('worker'), ['designation_id' => $id]);

    HrRefusals::expect(HrRefusal::InUse, fn () => deleteDesignation($id, $actor));
});

it('refuses when a bound referrer port reports a record, and proceeds with none bound (AC-86)', function () {
    $actor = deleteDesignationActor();
    $id = HrSeed::designation('G1');
    $other = HrSeed::designation('G2');

    FakeHrReferrers::bind();
    FakeHrReferrers::$designations[$id] = [new HrReferrer('payroll_grades.designation_id', 2)];

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => deleteDesignation($id, $actor));

    expect($refused->context['referrers'])->toBe(['payroll_grades.designation_id' => 2])
        ->and(HrSeed::row('designations', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    deleteDesignation($other, $actor);

    expect(HrSeed::row('designations', $other)['deleted_at'])->not->toBeNull();
});

it('deletes with no referrer port declared at all, the none default (AC-86)', function () {
    $id = HrSeed::designation('G1');

    deleteDesignation($id, deleteDesignationActor());

    expect(HrSeed::row('designations', $id)['deleted_at'])->not->toBeNull();
});

it('refuses a malformed id and finds nothing for an unknown one', function () {
    $actor = deleteDesignationActor();

    HrRefusals::expect(HrRefusal::Validation, fn () => deleteDesignation('nope', $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => deleteDesignation(strtoupper((string) Str::ulid()), $actor));
});
