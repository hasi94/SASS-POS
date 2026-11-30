<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\ListLeaveTypes;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - ListLeaveTypes (AC-19)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<array-key, mixed>  $filters
 */
function leaveLtList(array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListLeaveTypesHandler::class)->handle(
        new ListLeaveTypes($filters, $size, $cursor, $actor ?? LeaveSeed::actor('lister'.uniqid(), [LeavePermissions::VIEW])),
    );
}

/**
 * @return list<string>
 */
function leaveLtCodes(Page $page): array
{
    return array_map(static fn (array $item): string => (string) $item['code'], $page->items);
}

it('lists live types ordered by code, with the fields of AC-19 and no more', function () {
    LeaveSeed::type('LT-B', ['name' => 'Beta', 'is_paid' => false, 'counts_as' => 'calendar_day', 'annual_entitlement' => '12.5000', 'max_consecutive_days' => 7]);
    LeaveSeed::type('LT-A', ['name' => 'Alpha']);
    LeaveSeed::type('LT-GONE', ['deleted_at' => LeaveSeed::NOW]);

    $page = leaveLtList();

    expect(leaveLtCodes($page))->toBe(['LT-A', 'LT-B'])
        ->and($page->nextCursor)->toBeNull()
        ->and(array_keys($page->items[0]))->toBe([
            'id', 'code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance',
            'annual_entitlement', 'max_consecutive_days', 'is_active',
        ])
        ->and($page->items[1])->toMatchArray([
            'code' => 'LT-B', 'name' => 'Beta', 'is_paid' => false, 'requires_balance' => true, 'counts_as' => 'calendar_day',
            'allows_half_day' => true, 'allows_negative_balance' => false, 'annual_entitlement' => '12.5000',
            'max_consecutive_days' => 7, 'is_active' => true,
        ]);
});

it('lists nothing when nothing exists, and an inactive type still appears (AC-19)', function () {
    expect(leaveLtList()->items)->toBe([]);

    LeaveSeed::type('LT-OFF', ['is_active' => false]);

    expect(leaveLtCodes(leaveLtList()))->toBe(['LT-OFF']);
});

it('filters on is_active and on a case-insensitive name contains, with wildcards taken literally (AC-19)', function () {
    LeaveSeed::type('LT-1', ['name' => 'Annual leave']);
    LeaveSeed::type('LT-2', ['name' => 'Sick LEAVE', 'is_active' => false]);
    LeaveSeed::type('LT-3', ['name' => '100% paid']);
    LeaveSeed::type('LT-4', ['name' => 'under_score']);

    expect(leaveLtCodes(leaveLtList(['is_active' => true])))->toBe(['LT-1', 'LT-3', 'LT-4'])
        ->and(leaveLtCodes(leaveLtList(['is_active' => false])))->toBe(['LT-2'])
        ->and(leaveLtCodes(leaveLtList(['name' => 'leave'])))->toBe(['LT-1', 'LT-2'])
        ->and(leaveLtCodes(leaveLtList(['name' => 'LEAVE', 'is_active' => true])))->toBe(['LT-1'])
        ->and(leaveLtCodes(leaveLtList(['name' => '%'])))->toBe(['LT-3'])
        ->and(leaveLtCodes(leaveLtList(['name' => '_'])))->toBe(['LT-4'])
        ->and(leaveLtList(['name' => 'nothing like this'])->items)->toBe([]);
});

it('refuses a malformed filter and an unknown one, naming it (AC-19)', function (array $filters, string $field) {
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveLtList($filters));

    expect($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue("named [{$refused->field}] not [{$field}]");
})->with([
    'is_active as a string' => [['is_active' => 'true'], 'is_active'],
    'name not a string' => [['name' => 7], 'name'],
    'name over 150' => [['name' => str_repeat('n', 151)], 'name'],
    'unknown filter' => [['code' => 'LT-1'], 'code'],
]);

it('pages by code then id, with an opaque cursor that carries on exactly where the page stopped (AC-19)', function () {
    foreach (['LT-1', 'LT-2', 'LT-3', 'LT-4', 'LT-5'] as $code) {
        LeaveSeed::type($code);
    }

    $first = leaveLtList([], 2);
    $second = leaveLtList([], 2, $first->nextCursor);
    $third = leaveLtList([], 2, $second->nextCursor);

    expect(leaveLtCodes($first))->toBe(['LT-1', 'LT-2'])
        ->and($first->nextCursor)->not->toBeNull()
        ->and(leaveLtCodes($second))->toBe(['LT-3', 'LT-4'])
        ->and(leaveLtCodes($third))->toBe(['LT-5'])
        ->and($third->nextCursor)->toBeNull();

    // A page exactly the size of what is left has no next cursor.
    expect(leaveLtList([], 5)->nextCursor)->toBeNull();
});

it('accepts a page size of 1 and of 200, and refuses 0, 201, a string and a float, never clamping (AC-19)', function () {
    LeaveSeed::type('LT-1');
    LeaveSeed::type('LT-2');

    expect(leaveLtList([], 1)->items)->toHaveCount(1)
        ->and(leaveLtList([], 200)->items)->toHaveCount(2);

    foreach ([0, 201, -1, '50', 2.5, true] as $bad) {
        $refused = HrRefusals::capture(fn () => leaveLtList([], $bad));

        expect([var_export($bad, true) => $refused->reason])->toBe([var_export($bad, true) => HrRefusal::PageSizeInvalid]);
    }
});

it('refuses a malformed, a foreign and a half cursor as cursor_invalid (AC-19)', function () {
    LeaveSeed::type('LT-1');
    LeaveSeed::type('LT-2');

    foreach (['garbage', '', 7, Cursor::encode('shifts', ['LT-1', '01HZZZZZZZZZZZZZZZZZZZZZZZ']), Cursor::encode(ListLeaveTypesHandler::LIST, ['LT-1'])] as $bad) {
        $refused = HrRefusals::capture(fn () => leaveLtList([], 1, $bad));

        expect([var_export($bad, true) => $refused->reason])->toBe([var_export($bad, true) => HrRefusal::CursorInvalid]);
    }
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    LeaveSeed::type('LT-1');

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveLtList([], null, null, LeaveSeed::actor('manager', [LeavePermissions::MANAGE_TYPES])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::VIEW])
        ->and(HrSeed::audit())->toBe([]);
});

it('writes no audit row and changes nothing (AC-63)', function () {
    LeaveSeed::type('LT-1');
    $before = LeaveSeed::snapshot('leave_types');

    leaveLtList();

    expect(LeaveSeed::snapshot('leave_types'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});
