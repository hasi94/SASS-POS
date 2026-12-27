<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Balances;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Balances\LeaveLedger;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| LeaveLedger: the only writer of the ledger and the balance row (T-044 plan
| step 8, Ruling 8; AC-20 mechanism, AC-43 ledger half)
|--------------------------------------------------------------------------
|
| `post` outside a transaction is a defect; the row is created on the first post
| and rewritten from the whole ledger on each; a failure after the entries
| leaves neither entries nor row; the independent recompute reports a balance
| changed without its entry and an entry written without its row (the two
| mutation controls of AC-20).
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

const LEAVE_LL_NOW = '2026-11-10 09:00:00.000';
const LEAVE_LL_LATER = '2026-11-10 09:30:00.000';

/**
 * An employee, an actor, a branch, a type and a request to post against.
 *
 * @return array{employee: string, actor: string, type: string, request: string, branch: string}
 */
function leaveLlWorld(): array
{
    $employee = LeaveSeed::employee('ll-employee');
    $actor = LeaveSeed::employee('ll-actor');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('LL');

    return ['employee' => $employee, 'actor' => $actor, 'type' => $type, 'branch' => $branch, 'request' => LeaveSeed::request($employee, $type, $branch)];
}

/**
 * Run `$work` inside a transaction on the tenant connection and commit.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function leaveLlInTransaction(Closure $work): mixed
{
    return app(TenantConnection::class)->get()->transaction($work);
}

/**
 * @return array<string, mixed>|null
 */
function leaveLlBalance(string $employee, string $type, int $year = 2026): ?array
{
    $row = LeaveSeed::connection()->table('leave_balances')
        ->where('employee_id', $employee)->where('leave_type_id', $type)->where('period_year', $year)->first();

    return $row === null ? null : (array) $row;
}

function leaveLlGrant(LeaveLedger $ledger, string $employee, string $type, string $actor, int $halves = 40, string $now = LEAVE_LL_NOW): void
{
    leaveLlInTransaction(fn () => $ledger->post($employee, $type, 2026, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves($halves), null)], $actor, $now));
}

it('refuses to post outside a transaction, as a defect, and writes nothing', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    expect(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null)], $w['actor'], LEAVE_LL_NOW))
        ->toThrow(LogicException::class)
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(0)
        ->and(LeaveSeed::count('leave_balances'))->toBe(0);

    // Control: the same post inside a transaction writes.
    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});

it('creates the balance row on the first post, from the ledger, with the actor and the instant on the entry', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    $figures = leaveLlInTransaction(fn () => $ledger->post(
        $w['employee'], $w['type'], 2026,
        [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null)],
        $w['actor'], LEAVE_LL_NOW,
    ));

    $entry = (array) LeaveSeed::connection()->table('leave_ledger_entries')->first();
    $balance = leaveLlBalance($w['employee'], $w['type']);

    expect($figures->toColumns())->toBe(['entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000', 'available' => '20.0000'])
        ->and($entry['kind'])->toBe('entitlement')
        ->and((float) $entry['days'])->toBe(20.0)
        ->and($entry['employee_id'])->toBe($w['employee'])
        ->and($entry['created_by'])->toBe($w['actor'])
        ->and($entry['created_at'])->toBe(LEAVE_LL_NOW)
        ->and($entry['request_id'])->toBeNull()
        ->and(strlen((string) $entry['id']))->toBe(26)
        ->and($balance)->not->toBeNull()
        ->and((float) $balance['entitled'])->toBe(20.0)
        ->and((float) $balance['available'])->toBe(20.0)
        ->and($balance['created_at'])->toBe(LEAVE_LL_NOW)
        ->and($balance['updated_at'])->toBe(LEAVE_LL_NOW)
        ->and(strlen((string) $balance['id']))->toBe(26);
});

it('rewrites the same row from the whole ledger on each later post, keeping its id and creation time', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);
    $first = leaveLlBalance($w['employee'], $w['type']);

    // A hold of 3 days, then its approval (take and release in one post).
    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-6), $w['request'])], $w['actor'], LEAVE_LL_LATER));
    $held = leaveLlBalance($w['employee'], $w['type']);

    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [
        new Posting(LedgerKind::Take, LeaveDays::ofHalves(-6), $w['request']),
        new Posting(LedgerKind::Release, LeaveDays::ofHalves(6), $w['request']),
    ], $w['actor'], LEAVE_LL_LATER));
    $approved = leaveLlBalance($w['employee'], $w['type']);

    expect(LeaveSeed::count('leave_balances'))->toBe(1)
        ->and($held['id'])->toBe($first['id'])
        ->and($approved['id'])->toBe($first['id'])
        ->and($approved['created_at'])->toBe(LEAVE_LL_NOW)
        ->and($approved['updated_at'])->toBe(LEAVE_LL_LATER)
        ->and([(float) $held['pending'], (float) $held['available']])->toBe([3.0, 17.0])
        ->and([(float) $approved['taken'], (float) $approved['pending'], (float) $approved['available']])->toBe([3.0, 0.0, 17.0])
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(4);
});

it('rewrites a drifted row from the ledger instead of adjusting it from its own value, and never reads the row for a figure', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);

    // Plant a wrong cache: nobody could have written this through the ledger.
    LeaveSeed::connection()->table('leave_balances')->where('employee_id', $w['employee'])->update(['available' => '999.0000', 'entitled' => '999.0000']);

    // figures() ignores the stored row entirely.
    expect($ledger->figures($w['employee'], $w['type'], 2026)->toColumns()['available'])->toBe('20.0000');

    // The next post replaces the drift: a missed delta cannot persist past the next post.
    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Adjustment, LeaveDays::ofHalves(2), null, 'a note')], $w['actor'], LEAVE_LL_LATER));

    $balance = leaveLlBalance($w['employee'], $w['type']);

    expect([(float) $balance['entitled'], (float) $balance['adjusted'], (float) $balance['available']])->toBe([20.0, 1.0, 21.0]);
});

it('writes nothing, and creates no balance row, when there is nothing to post (a type without a balance)', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    $figures = leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [], $w['actor'], LEAVE_LL_NOW));

    expect($figures->toColumns()['available'])->toBe('0.0000')
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(0)
        ->and(LeaveSeed::count('leave_balances'))->toBe(0);

    // Still a defect outside a transaction, whatever it carries.
    expect(fn () => $ledger->post($w['employee'], $w['type'], 2026, [], $w['actor'], LEAVE_LL_NOW))->toThrow(LogicException::class);
});

it('keeps one triple\'s figures apart from another\'s: another year, another type, another employee', function () {
    $w = leaveLlWorld();
    $other = LeaveSeed::employee('ll-other');
    $otherType = LeaveSeed::type('LL2');
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor'], 40);
    leaveLlGrant($ledger, $other, $w['type'], $w['actor'], 10);
    leaveLlGrant($ledger, $w['employee'], $otherType, $w['actor'], 6);
    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2027, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(4), null)], $w['actor'], LEAVE_LL_NOW));

    expect($ledger->figures($w['employee'], $w['type'], 2026)->toColumns()['available'])->toBe('20.0000')
        ->and($ledger->figures($other, $w['type'], 2026)->toColumns()['available'])->toBe('5.0000')
        ->and($ledger->figures($w['employee'], $otherType, 2026)->toColumns()['available'])->toBe('3.0000')
        ->and($ledger->figures($w['employee'], $w['type'], 2027)->toColumns()['available'])->toBe('2.0000')
        ->and(LeaveSeed::count('leave_balances'))->toBe(4);
});

it('leaves neither entries nor row when the caller fails after the post (AC-43 ledger half)', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    $thrown = null;

    try {
        leaveLlInTransaction(function () use ($ledger, $w): void {
            $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null)], $w['actor'], LEAVE_LL_NOW);

            throw new RuntimeException('forced failure after the post');
        });
    } catch (RuntimeException $failure) {
        $thrown = $failure;
    }

    expect($thrown)->not->toBeNull()
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(0)
        ->and(LeaveSeed::count('leave_balances'))->toBe(0);

    // Control: without the failure both persist.
    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1)
        ->and(LeaveSeed::count('leave_balances'))->toBe(1);
});

it('leaves no entry when the balance row itself fails to write', function () {
    $w = leaveLlWorld();
    $failing = new class(app(TenantConnection::class)) extends BalanceRows
    {
        public function insert(array $row): void
        {
            throw new RuntimeException('the balance row could not be written');
        }
    };
    $ledger = new LeaveLedger(app(TenantConnection::class), app(LedgerRows::class), $failing);

    expect(fn () => leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null)], $w['actor'], LEAVE_LL_NOW)))
        ->toThrow(RuntimeException::class)
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(0)
        ->and(LeaveSeed::count('leave_balances'))->toBe(0);
});

it('refuses a second entitlement for the triple and a second entry of one kind for a request, rolling the whole post back', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);
    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-2), $w['request'])], $w['actor'], LEAVE_LL_NOW));
    $before = LeaveSeed::snapshot('leave_balances');
    $entries = LeaveSeed::count('leave_ledger_entries');

    expect(fn () => leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(10), null)], $w['actor'], LEAVE_LL_LATER)))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-2), $w['request'])], $w['actor'], LEAVE_LL_LATER)))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe($entries)
        ->and(LeaveSeed::snapshot('leave_balances'))->toBe($before);
});

it('carries a request id on the entries of a request and a note only on an adjustment', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, [
        new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null),
        new Posting(LedgerKind::Adjustment, LeaveDays::ofHalves(-1), null, 'a correction'),
        new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-2), $w['request']),
    ], $w['actor'], LEAVE_LL_NOW));

    $rows = LeaveSeed::connection()->table('leave_ledger_entries')->orderBy('kind')->get()->all();
    $byKind = [];

    foreach ($rows as $row) {
        $byKind[(string) $row->kind] = [$row->request_id, $row->note];
    }

    expect($byKind)->toBe([
        'adjustment' => [null, 'a correction'],
        'entitlement' => [null, null],
        'hold' => [$w['request'], null],
    ]);
});

it('reports a balance changed without its ledger entry, by the independent recompute (AC-20 mutation control)', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);

    $clean = LeaveLedgerCheck::run(LeaveSeed::connection());

    expect($clean['triples'])->toHaveCount(1)
        ->and($clean['mismatches'])->toBe([]);

    // The scratch operation: a direct write of a wrong figure, with no entry to explain it.
    app(BalanceRows::class)->update((string) leaveLlBalance($w['employee'], $w['type'])['id'], ['available' => '25.0000']);

    $dirty = LeaveLedgerCheck::run(LeaveSeed::connection());

    expect($dirty['triples'])->toHaveCount(1)
        ->and($dirty['mismatches'])->not->toBe([])
        ->and(implode(' | ', $dirty['mismatches']))->toContain('available');
});

it('reports a ledger entry written without updating the balance row, and an entry with no row at all (AC-20 mutation control)', function () {
    $w = leaveLlWorld();
    $ledger = app(LeaveLedger::class);

    leaveLlGrant($ledger, $w['employee'], $w['type'], $w['actor']);

    // The scratch operation: a direct insert through the gateway, with no post.
    app(LedgerRows::class)->insert([
        'id' => strtoupper((string) Str::ulid()), 'employee_id' => $w['employee'], 'leave_type_id' => $w['type'],
        'period_year' => 2026, 'kind' => 'adjustment', 'days' => '2.0000', 'request_id' => null, 'note' => 'sneaked in',
        'created_by' => $w['actor'], 'created_at' => LEAVE_LL_NOW,
    ]);

    $stale = LeaveLedgerCheck::run(LeaveSeed::connection());

    expect($stale['mismatches'])->not->toBe([])
        ->and(implode(' | ', $stale['mismatches']))->toContain('adjusted');

    // And a triple with entries and no row.
    $other = LeaveSeed::employee('ll-no-row');
    LeaveSeed::entry($other, $w['type'], 'entitlement', '5.0000');

    $missing = LeaveLedgerCheck::run(LeaveSeed::connection());

    expect(implode(' | ', $missing['mismatches']))->toContain('no balance row')
        ->and($missing['triples'])->toHaveCount(2);
});

it('reports a balance row for a triple with no entries and a non-zero figure, and a row that breaks its own identity', function () {
    $w = leaveLlWorld();

    LeaveSeed::balance($w['employee'], $w['type'], ['available' => '3.0000']);

    $report = LeaveLedgerCheck::run(LeaveSeed::connection());

    expect($report['mismatches'])->not->toBe([])
        ->and(implode(' | ', $report['mismatches']))->toContain('available is 6 halves')
        ->and(implode(' | ', $report['mismatches']))->toContain('is not entitled + adjusted - taken - pending');
});

it('agrees with the ledger after a long mixed sequence of posts, over every triple it examined', function () {
    $w = leaveLlWorld();
    $second = LeaveSeed::request($w['employee'], $w['type'], $w['branch'], ['from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'days' => '1.0000']);
    $ledger = app(LeaveLedger::class);

    $steps = [
        [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(40), null)],
        [new Posting(LedgerKind::Adjustment, LeaveDays::ofHalves(3), null, 'extra')],
        [new Posting(LedgerKind::Adjustment, LeaveDays::ofHalves(-1), null, 'less')],
        [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-4), $w['request'])],
        [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-2), $second)],
        [new Posting(LedgerKind::Take, LeaveDays::ofHalves(-4), $w['request']), new Posting(LedgerKind::Release, LeaveDays::ofHalves(4), $w['request'])],
        [new Posting(LedgerKind::Release, LeaveDays::ofHalves(2), $second)],
        [new Posting(LedgerKind::Restore, LeaveDays::ofHalves(4), $w['request'])],
    ];

    foreach ($steps as $position => $postings) {
        leaveLlInTransaction(fn () => $ledger->post($w['employee'], $w['type'], 2026, $postings, $w['actor'], sprintf('2026-11-10 09:%02d:00.000', $position)));

        $report = LeaveLedgerCheck::run(LeaveSeed::connection());

        expect([$position => $report['mismatches']])->toBe([$position => []])
            ->and($report['triples'])->toHaveCount(1);
    }

    $balance = leaveLlBalance($w['employee'], $w['type']);

    // 20 + 1.5 - 0.5 = 21 after the adjustments; everything held was returned or restored.
    expect([(float) $balance['entitled'], (float) $balance['adjusted'], (float) $balance['taken'], (float) $balance['pending'], (float) $balance['available']])->toBe([20.0, 1.0, 0.0, 0.0, 21.0]);
});
