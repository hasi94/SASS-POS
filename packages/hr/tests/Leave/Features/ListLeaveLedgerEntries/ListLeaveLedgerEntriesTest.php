<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\ListLeaveLedgerEntries;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntries;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntriesHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 11 - ListLeaveLedgerEntries (AC-26, AC-66)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock('2026-11-20 09:00:00.000');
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
function leaveLlList(mixed $employee, array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListLeaveLedgerEntriesHandler::class)->handle(
        new ListLeaveLedgerEntries($employee, $filters, $size, $cursor, $actor ?? LeaveSeed::actor('lister'.uniqid(), [LeavePermissions::VIEW])),
    );
}

/**
 * @return list<string>
 */
function leaveLlIds(Page $page): array
{
    return array_map(static fn (array $item): string => (string) $item['id'], $page->items);
}

it('lists an employee\'s entries ordered by creation time then id, with the fields of AC-26 and the note (AC-26)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $type = LeaveSeed::type('LL-A');
    $actor = LeaveSeed::employee('ll-actor');

    $late = LeaveSeed::entry($employee, $type, 'adjustment', '1.5000', ['created_at' => '2026-11-10 10:00:00.000', 'note' => 'a typed note', 'created_by' => $actor]);
    $early = LeaveSeed::entry($employee, $type, 'entitlement', '20.0000', ['created_at' => '2026-11-10 09:00:00.000']);
    $request = LeaveSeed::request($employee, $type, LeaveSeed::branch());
    $hold = LeaveSeed::entry($employee, $type, 'hold', '-2.0000', ['created_at' => '2026-11-10 11:00:00.000', 'request_id' => $request]);
    LeaveSeed::entry(LeaveSeed::employee('ll-other'), $type, 'entitlement', '9.0000');

    $page = leaveLlList($employee);

    expect(leaveLlIds($page))->toBe([$early, $late, $hold])
        ->and($page->nextCursor)->toBeNull()
        ->and(array_keys($page->items[0]))->toBe(['id', 'leave_type_id', 'period_year', 'kind', 'days', 'request_id', 'note', 'created_by', 'created_at'])
        ->and($page->items[1])->toBe([
            'id' => $late, 'leave_type_id' => $type, 'period_year' => 2026, 'kind' => 'adjustment', 'days' => '1.5000',
            'request_id' => null, 'note' => 'a typed note', 'created_by' => $actor, 'created_at' => '2026-11-10 10:00:00.000',
        ])
        ->and($page->items[2]['request_id'])->toBe($request)
        ->and($page->items[2]['days'])->toBe('-2.0000');
});

it('breaks a tie on the creation time by id (AC-26)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $type = LeaveSeed::type('LL-A');

    $first = LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');
    $second = LeaveSeed::entry($employee, $type, 'adjustment', '2.0000');
    $third = LeaveSeed::entry($employee, $type, 'adjustment', '3.0000');

    expect(leaveLlIds(leaveLlList($employee)))->toBe([$first, $second, $third]);
});

it('filters on type, year and kind, alone and together (AC-26)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $a = LeaveSeed::type('LL-A');
    $b = LeaveSeed::type('LL-B');

    $e1 = LeaveSeed::entry($employee, $a, 'entitlement', '10.0000', ['period_year' => 2026, 'created_at' => '2026-01-01 00:00:00.000']);
    $e2 = LeaveSeed::entry($employee, $a, 'entitlement', '10.0000', ['period_year' => 2027, 'created_at' => '2026-01-02 00:00:00.000']);
    $e3 = LeaveSeed::entry($employee, $b, 'adjustment', '1.0000', ['period_year' => 2026, 'created_at' => '2026-01-03 00:00:00.000']);

    expect(leaveLlIds(leaveLlList($employee, ['leave_type_id' => $a])))->toBe([$e1, $e2])
        ->and(leaveLlIds(leaveLlList($employee, ['period_year' => 2026])))->toBe([$e1, $e3])
        ->and(leaveLlIds(leaveLlList($employee, ['kind' => 'adjustment'])))->toBe([$e3])
        ->and(leaveLlIds(leaveLlList($employee, ['leave_type_id' => $a, 'period_year' => 2027, 'kind' => 'entitlement'])))->toBe([$e2])
        ->and(leaveLlList($employee, ['kind' => 'restore'])->items)->toBe([]);
});

it('refuses a malformed filter and an unknown one, naming it (AC-26)', function (array $filters, string $field) {
    $employee = LeaveSeed::employee('ll-employee');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveLlList($employee, $filters));

    expect(LeaveSeed::names($refused, $field))->toBeTrue("named [{$refused->field}] not [{$field}]");
})->with([
    'type not an id' => [['leave_type_id' => 'x'], 'leave_type_id'],
    'year as a string' => [['period_year' => '2026'], 'period_year'],
    'year 1999' => [['period_year' => 1999], 'period_year'],
    'kind unknown' => [['kind' => 'refund'], 'kind'],
    'unknown filter' => [['note' => 'abc'], 'note'],
]);

it('pages by creation time then id with a cursor that carries on where the page stopped, and a size of 1 and 200 are accepted (AC-26, AC-66)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $type = LeaveSeed::type('LL-A');
    $ids = [];

    foreach (range(1, 5) as $n) {
        $ids[] = LeaveSeed::entry($employee, $type, 'adjustment', '1.0000', ['created_at' => '2026-11-10 09:00:0'.$n.'.000']);
    }

    $first = leaveLlList($employee, [], 2);
    $second = leaveLlList($employee, [], 2, $first->nextCursor);
    $third = leaveLlList($employee, [], 2, $second->nextCursor);

    expect(leaveLlIds($first))->toBe([$ids[0], $ids[1]])
        ->and(leaveLlIds($second))->toBe([$ids[2], $ids[3]])
        ->and(leaveLlIds($third))->toBe([$ids[4]])
        ->and($third->nextCursor)->toBeNull()
        ->and(leaveLlList($employee, [], 5)->nextCursor)->toBeNull()
        ->and(leaveLlList($employee, [], 1)->items)->toHaveCount(1)
        ->and(leaveLlList($employee, [], 200)->items)->toHaveCount(5);
});

it('refuses a page size outside 1 to 200 and a malformed or foreign cursor, never clamping (AC-66)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $type = LeaveSeed::type('LL-A');

    LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');
    LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');

    foreach ([0, 201, -1, '50', 2.5, true] as $bad) {
        expect(HrRefusals::capture(fn () => leaveLlList($employee, [], $bad))->reason)->toBe(HrRefusal::PageSizeInvalid);
    }

    $cursor = leaveLlList($employee, [], 1)->nextCursor;
    $foreign = Cursor::encode('leave_types', ['LL-A', 'x']);

    foreach (['garbage', 7, $foreign, Cursor::encode(ListLeaveLedgerEntriesHandler::LIST, ['only-one'])] as $bad) {
        expect(HrRefusals::capture(fn () => leaveLlList($employee, [], null, $bad))->reason)->toBe(HrRefusal::CursorInvalid);
    }

    expect($cursor)->not->toBeNull();
});

it('answers not_found for an id that names no employee and validation for a malformed id (AC-26)', function () {
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveLlList('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveLlList('nope'));
});

it('lists the ledger of a soft-deleted employee: a leaver\'s history stays readable (AC-26, W-3)', function () {
    $leaver = LeaveSeed::employee('ll-leaver');
    $type = LeaveSeed::type('LL-LV');

    $entry = LeaveSeed::entry($leaver, $type, 'entitlement', '12.0000', ['created_at' => '2026-11-10 09:00:00.000']);
    LeaveSeed::connection()->table('employees')->where('id', $leaver)->update(['deleted_at' => LeaveSeed::NOW]);

    $page = leaveLlList($leaver);

    expect(leaveLlIds($page))->toBe([$entry])
        // Control: the same read of an id that names no employee at all is still not found.
        ->and(HrRefusals::capture(fn () => leaveLlList('01HZZZZZZZZZZZZZZZZZZZZZZZ'))->reason)->toBe(HrRefusal::NotFound);
});

it('lists an empty ledger as an empty page (AC-26)', function () {
    expect(leaveLlList(LeaveSeed::employee('ll-employee'))->items)->toBe([]);
});

it('refuses a caller without the view key before reading anything, and writes nothing (AC-11, AC-63)', function () {
    $employee = LeaveSeed::employee('ll-employee');
    $type = LeaveSeed::type('LL-A');

    LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');

    foreach ([LeaveSeed::actor('ll-manager', [LeavePermissions::MANAGE_BALANCES, LeavePermissions::REQUEST]), LeaveSeed::nobody(), null] as $actor) {
        $refused = HrRefusals::capture(fn () => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries('not-an-id', ['colour' => 'red'], 'x', 'y', $actor)));

        expect($refused->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refused->context)->toBe(['permission' => LeavePermissions::VIEW]);
    }

    expect(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});
