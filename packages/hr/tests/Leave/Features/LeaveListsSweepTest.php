<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntries;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntriesHandler;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequests;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequestsHandler;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-66: the list sweep
|--------------------------------------------------------------------------
|
| Every list operation, enumerated from the directory and printed, refuses a
| page size of 0, 201 and -1 `page_size_invalid`, a malformed cursor, a cursor
| that belongs to another list and a cursor of the wrong length
| `cursor_invalid`, and (where it has a date window) a window of 367 days
| `range_invalid` and a reversed one `date_order`. The bounds themselves (1 and
| 200, and 366 days) are not refused: the control that each refusal is the bound
| and not a blanket.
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
 * The three lists: the handler, the parts of its cursor's key and whether it has a window.
 *
 * @return array<string, array{handler: class-string, parts: int, window: bool}>
 */
function leaveLsLists(): array
{
    return [
        'ListLeaveTypes' => ['handler' => ListLeaveTypesHandler::class, 'parts' => 2, 'window' => false],
        'ListLeaveRequests' => ['handler' => ListLeaveRequestsHandler::class, 'parts' => 2, 'window' => true],
        'ListLeaveLedgerEntries' => ['handler' => ListLeaveLedgerEntriesHandler::class, 'parts' => 2, 'window' => false],
    ];
}

/**
 * One call of a list operation with the given page size, cursor and (for the list that has one) date window.
 *
 * @param  array<string, string>  $w
 * @param  array<string, string>  $window
 */
function leaveLsCall(string $slice, array $w, mixed $size, mixed $cursor, array $window = []): mixed
{
    $a = $w['admin'];

    return match ($slice) {
        'ListLeaveTypes' => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], $size, $cursor, $a)),
        'ListLeaveRequests' => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests($window, $size, $cursor, $a)),
        'ListLeaveLedgerEntries' => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($w['employee'], [], $size, $cursor, $a)),
        default => throw new LogicException("There is no list call for [{$slice}]: add it here."),
    };
}

/**
 * The reason a call was refused, or null when it was not.
 *
 * @param  callable(): mixed  $call
 */
function leaveLsRefusal(callable $call): ?HrRefusal
{
    try {
        $call();
    } catch (HrRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('enumerates the three lists from the directory, and gives each its own cursor name (AC-66)', function () {
    $lists = array_values(array_filter(
        array_map(static fn (array $operation): string => $operation['slice'], LeaveOperations::all()),
        static fn (string $slice): bool => str_starts_with($slice, 'List'),
    ));

    fwrite(STDOUT, "\n".count($lists).' lists: '.implode(', ', $lists)."\n");

    $names = array_map(static fn (array $list): string => (string) constant($list['handler'].'::LIST'), leaveLsLists());

    expect($lists)->toHaveCount(3)
        ->and($lists)->toEqualCanonicalizing(array_keys(leaveLsLists()))
        ->and(array_unique($names))->toHaveCount(3);
});

it('refuses page size 0, 201 and -1, a malformed, foreign and long cursor, on every list (AC-66)', function (string $slice) {
    $w = ['admin' => LeaveSeed::admin(), 'employee' => LeaveMatrix::targets()['employee']];
    $list = leaveLsLists()[$slice];
    $own = (string) constant($list['handler'].'::LIST');
    $foreign = array_values(array_filter(array_map(static fn (array $other): string => (string) constant($other['handler'].'::LIST'), leaveLsLists()), static fn (string $name): bool => $name !== $own))[0];

    foreach ([0, 201, -1] as $size) {
        expect(leaveLsRefusal(fn () => leaveLsCall($slice, $w, $size, null)))->toBe(HrRefusal::PageSizeInvalid, "{$slice} page size {$size}");
    }

    foreach (['not-a-cursor', '!!!', ''] as $cursor) {
        expect(leaveLsRefusal(fn () => leaveLsCall($slice, $w, 10, $cursor)))->toBe(HrRefusal::CursorInvalid, "{$slice} cursor [{$cursor}]");
    }

    // A cursor another list issued, and one of this list's name with the wrong number of parts.
    expect(leaveLsRefusal(fn () => leaveLsCall($slice, $w, 10, Cursor::encode($foreign, array_fill(0, $list['parts'], 'x')))))->toBe(HrRefusal::CursorInvalid, "{$slice} foreign cursor")
        ->and(leaveLsRefusal(fn () => leaveLsCall($slice, $w, 10, Cursor::encode($own, array_fill(0, $list['parts'] + 1, 'x')))))->toBe(HrRefusal::CursorInvalid, "{$slice} long cursor");

    // The control: the bounds themselves are accepted, so the refusals above are the bound.
    foreach ([1, 200] as $size) {
        expect(leaveLsRefusal(fn () => leaveLsCall($slice, $w, $size, null)))->toBeNull("{$slice} page size {$size}");
    }
})->with(fn () => array_keys(leaveLsLists()));

it('refuses a window of 367 days and a reversed one on every list that has a window, and accepts 366 (AC-66)', function (string $slice) {
    $w = ['admin' => LeaveSeed::admin(), 'employee' => LeaveMatrix::targets()['employee']];

    expect(leaveLsRefusal(fn () => leaveLsCall($slice, $w, null, null, ['from' => '2026-01-01', 'to' => '2027-01-02'])))->toBe(HrRefusal::RangeInvalid, $slice)
        ->and(leaveLsRefusal(fn () => leaveLsCall($slice, $w, null, null, ['from' => '2026-03-05', 'to' => '2026-03-04'])))->toBe(HrRefusal::DateOrder, $slice)
        // The control: 366 days is the longest window.
        ->and(leaveLsRefusal(fn () => leaveLsCall($slice, $w, null, null, ['from' => '2026-01-01', 'to' => '2027-01-01'])))->toBeNull($slice);
})->with(fn () => array_keys(array_filter(leaveLsLists(), static fn (array $list): bool => $list['window'])));
