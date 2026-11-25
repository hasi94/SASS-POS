<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\MoveDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartment;
use Flexipos\Hr\Features\MoveDepartment\MoveDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 10 - MoveDepartment (AC-18, AC-19, AC-23)
|--------------------------------------------------------------------------
|
| The depth and cycle rules are exercised through the handler, with real
| subtrees, because the pure rule's own test cannot see whether the handler
| hands it the whole table (the whole-table lock, `[ENGINE]`, is a source
| construction owed to plan step 24).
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

function moveDepartment(string $id, ?string $newParent, string $actor): void
{
    app(MoveDepartmentHandler::class)->handle(new MoveDepartment($id, $newParent, $actor));
}

/**
 * A chain of `$levels` departments, each under the last; returns the ids.
 *
 * @return list<string>
 */
function moveChain(string $prefix, int $levels, ?string $under = null): array
{
    $ids = [];
    $parent = $under;

    for ($level = 1; $level <= $levels; $level++) {
        $parent = HrSeed::department($prefix.$level, ['parent_id' => $parent]);
        $ids[] = $parent;
    }

    return $ids;
}

it('moves a department to a sibling, to the top level, and records old and new parent (AC-23)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);
    $a = HrSeed::department('A');
    $b = HrSeed::department('B');
    $child = HrSeed::department('C', ['parent_id' => $a]);

    moveDepartment($child, $b, $actor);

    $row = HrSeed::row('departments', $child);
    $audit = HrSeed::onlyAuditRow();

    expect($row['parent_id'])->toBe($b)
        ->and($row['updated_at'])->not->toBe(HrSeed::NOW)
        ->and($audit['action'])->toBe('department_moved')
        ->and($audit['before']['parent_id'])->toBe($a)
        ->and($audit['after']['parent_id'])->toBe($b)
        ->and($audit['changed_fields'])->toContain('parent_id');

    moveDepartment($child, null, $actor);

    expect(HrSeed::row('departments', $child)['parent_id'])->toBeNull();
});

it('treats a move to the current parent as a no-op with no audit row (AC-23)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);
    $a = HrSeed::department('A');
    $child = HrSeed::department('C', ['parent_id' => $a]);
    $top = HrSeed::department('T');
    $before = HrSeed::snapshot('departments');

    moveDepartment($child, $a, $actor);
    moveDepartment($top, null, $actor);

    expect(HrSeed::snapshot('departments'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses the parent in AC-19 order and changes nothing (AC-19)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);
    $a = HrSeed::department('A');
    $child = HrSeed::department('C', ['parent_id' => $a]);
    $grandchild = HrSeed::department('G', ['parent_id' => $child]);
    $inactive = HrSeed::department('I', ['is_active' => false]);
    $deleted = HrSeed::department('X', ['deleted_at' => HrSeed::NOW]);
    $before = HrSeed::snapshot('departments');

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => moveDepartment($a, strtoupper((string) Str::ulid()), $actor));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => moveDepartment($a, $deleted, $actor));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => moveDepartment($a, $inactive, $actor));
    HrRefusals::expect(HrRefusal::SelfReference, fn () => moveDepartment($a, $a, $actor));
    HrRefusals::expect(HrRefusal::Cycle, fn () => moveDepartment($a, $child, $actor));
    HrRefusals::expect(HrRefusal::Cycle, fn () => moveDepartment($a, $grandchild, $actor));

    expect(HrSeed::snapshot('departments'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('checks the depth against the deepest descendant of the moved subtree (AC-19, the M3 row through the handler)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);

    // Nine levels X1..X9, and a subtree S1 > S2 (height 2) of its own.
    $x = moveChain('X', 9);
    [$s1] = moveChain('S', 2);
    $before = HrSeed::snapshot('departments');

    // S1 alone would sit at level 10 under X9, but its child makes it 11.
    HrRefusals::expect(HrRefusal::DepthExceeded, fn () => moveDepartment($s1, $x[8], $actor));

    expect(HrSeed::snapshot('departments'))->toBe($before);

    // Exactly ten levels is accepted: under X8, S1 is level 9 and S2 level 10.
    moveDepartment($s1, $x[7], $actor);

    expect(HrSeed::row('departments', $s1)['parent_id'])->toBe($x[7]);
});

it('refuses a move that lands on a live sibling name, and frees a soft-deleted one (AC-18)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);
    $a = HrSeed::department('A');
    $b = HrSeed::department('B');
    $moving = HrSeed::department('M', ['name' => 'Sales', 'parent_id' => $a]);
    $blocker = HrSeed::department('S', ['name' => 'sales ', 'parent_id' => $b]);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => moveDepartment($moving, $b, $actor));

    HrSeed::connection()->table('departments')->where('id', $blocker)->update(['deleted_at' => HrSeed::NOW]);

    moveDepartment($moving, $b, $actor);

    expect(HrSeed::row('departments', $moving)['parent_id'])->toBe($b);
});

it('finds nothing for an unknown or soft-deleted department and refuses malformed ids (AC-23)', function () {
    $actor = HrSeed::actor('mover', HrPermissions::DEPARTMENTS_MANAGE);
    $deleted = HrSeed::department('D', ['deleted_at' => HrSeed::NOW]);
    $live = HrSeed::department('L');

    HrRefusals::expect(HrRefusal::NotFound, fn () => moveDepartment($deleted, null, $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => moveDepartment(strtoupper((string) Str::ulid()), $live, $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => moveDepartment('nope', null, $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => moveDepartment($live, 'nope', $actor));
});
