<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - ledger arithmetic through the real operations (AC-20, AC-21 to AC-24, AC-38, AC-39, AC-53)
|--------------------------------------------------------------------------
|
| Every figure below is tracked by a model kept in the test, in whole half days,
| and compared with the stored balance row after every operation. The developer's
| ledger check is run as well, and one raw-SQL recompute of the triple is written
| here so that the answer does not depend on either production or the helper.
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
 * A request world plus an approver and an admin, with nothing funded.
 *
 * @param  array<string, mixed>  $type
 * @return array<string, string>
 */
function qa44lWorld(array $type = []): array
{
    $w = World::make($type);
    $tag = uniqid();
    $w['approver'] = LeaveSeed::actor('ql-approver'.$tag, [LeavePermissions::APPROVE], $w['branch']);
    $w['admin'] = LeaveSeed::actor('ql-admin'.$tag, [LeavePermissions::MANAGE_BALANCES, LeavePermissions::VIEW]);

    return $w;
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $fields
 */
function qa44lGrant(array $w, array $fields = [], ?string $actor = null, ?string $type = null): mixed
{
    return app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(array_merge([
        'employee_id' => $w['employee'], 'leave_type_id' => $type ?? $w['type'], 'period_year' => 2026,
    ], $fields), $actor ?? $w['admin']));
}

/**
 * @param  array<string, string>  $w
 */
function qa44lAdjust(array $w, string $days, ?string $type = null, string $note = 'Correction by hand'): mixed
{
    return app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance([
        'employee_id' => $w['employee'], 'leave_type_id' => $type ?? $w['type'], 'period_year' => 2026,
        'days' => $days, 'note' => $note,
    ], $w['admin']));
}

/**
 * @return array{entitled: int, adjusted: int, taken: int, pending: int, available: int}
 */
function qa44lModel(): array
{
    return ['entitled' => 0, 'adjusted' => 0, 'taken' => 0, 'pending' => 0, 'available' => 0];
}

/**
 * The stored row against the model (whole half days), the developer's check and a raw recompute written here.
 *
 * @param  array{entitled: int, adjusted: int, taken: int, pending: int, available: int}  $m
 * @param  array<string, string>  $w
 */
function qa44lCheck(array $m, array $w, string $label, ?string $type = null): void
{
    $type ??= $w['type'];
    $row = World::figures($w['employee'], $type);

    expect($row)->not->toBeNull("{$label}: no balance row");

    foreach ($m as $figure => $halves) {
        expect((int) round($row[$figure] * 2))->toBe($halves, "{$label}: {$figure}");
    }

    expect($m['available'])->toBe($m['entitled'] + $m['adjusted'] - $m['taken'] - $m['pending'], "{$label}: model identity");
    expect(LeaveLedgerCheck::mismatches())->toBe([], "{$label}: the developer's recompute");

    // The raw recompute: each figure by one aggregate over the ledger, rounded to halves.
    $sum = static function (array $kinds) use ($w, $type): int {
        return (int) round(((float) LeaveSeed::connection()->table('leave_ledger_entries')
            ->where('employee_id', $w['employee'])->where('leave_type_id', $type)->where('period_year', 2026)
            ->whereIn('kind', $kinds)->sum('days')) * 2);
    };

    expect($sum(['entitlement']))->toBe($m['entitled'], "{$label}: raw entitled")
        ->and($sum(['adjustment']))->toBe($m['adjusted'], "{$label}: raw adjusted")
        ->and(-$sum(['take', 'restore']))->toBe($m['taken'], "{$label}: raw taken")
        ->and(-$sum(['hold', 'release']))->toBe($m['pending'], "{$label}: raw pending")
        ->and($sum(['entitlement', 'adjustment', 'hold', 'release', 'take', 'restore']))->toBe($m['available'], "{$label}: raw available");
}

it('keeps the balance row equal to an independent model through every transition, each twice and in mixed orders (AC-20, AC-53)', function () {
    $w = qa44lWorld();
    $m = qa44lModel();

    // Grant 10, adjust +2, -1.5 twice (a note is needed for every adjustment).
    qa44lGrant($w, ['days' => '10']);
    $m['entitled'] += 20;
    $m['available'] += 20;
    qa44lCheck($m, $w, 'grant');

    qa44lAdjust($w, '2');
    $m['adjusted'] += 4;
    $m['available'] += 4;
    qa44lAdjust($w, '-1.5');
    qa44lAdjust($w, '-1.5');
    $m['adjusted'] -= 6;
    $m['available'] -= 6;
    qa44lCheck($m, $w, 'adjusts');
    // 10 + 2 - 3 = 9 available.
    expect($m['available'])->toBe(18);

    // Submit A (Mon-Tue, 2), B (Wed-Thu, 2), C (a half day).
    $a = LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-08']);
    $m['pending'] += 4;
    $m['available'] -= 4;
    qa44lCheck($m, $w, 'submit A');

    $b = LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-10']);
    $m['pending'] += 4;
    $m['available'] -= 4;
    qa44lCheck($m, $w, 'submit B');

    $c = World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'is_half_day' => true, 'half_day_period' => 'morning'])->id;
    $m['pending'] += 1;
    $m['available'] -= 1;
    qa44lCheck($m, $w, 'submit C');

    // Approve A, reject B, cancel C while pending.
    LeaveDecisionWorld::approve($a, $w);
    $m['pending'] -= 4;
    $m['taken'] += 4;
    qa44lCheck($m, $w, 'approve A');

    LeaveDecisionWorld::reject($b, $w);
    $m['pending'] -= 4;
    $m['available'] += 4;
    qa44lCheck($m, $w, 'reject B');

    LeaveDecisionWorld::cancel($c, $w);
    $m['pending'] -= 1;
    $m['available'] += 1;
    qa44lCheck($m, $w, 'cancel C pending');

    // The rejected dates are free again: request them as D, approve, cancel the approved leave before it starts.
    $d = LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-10']);
    $m['pending'] += 4;
    $m['available'] -= 4;
    LeaveDecisionWorld::approve($d, $w);
    $m['pending'] -= 4;
    $m['taken'] += 4;
    qa44lCheck($m, $w, 'approve D');

    LeaveDecisionWorld::cancel($d, $w);
    $m['taken'] -= 4;
    $m['available'] += 4;
    qa44lCheck($m, $w, 'cancel D approved');

    // The cancelled dates again, twice over: approve then revoke, then once more approve then revoke.
    for ($round = 1; $round <= 2; $round++) {
        $e = LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-16']);
        $m['pending'] += 4;
        $m['available'] -= 4;
        qa44lCheck($m, $w, "submit E{$round}");

        LeaveDecisionWorld::approve($e, $w);
        $m['pending'] -= 4;
        $m['taken'] += 4;
        qa44lCheck($m, $w, "approve E{$round}");

        LeaveDecisionWorld::revoke($e, $w);
        $m['taken'] -= 4;
        $m['available'] += 4;
        qa44lCheck($m, $w, "revoke E{$round}");
    }

    // A reject then a cancel-pending twice over on the same dates.
    for ($round = 1; $round <= 2; $round++) {
        $f = LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-17', 'to_date' => '2026-12-18']);
        $m['pending'] += 4;
        $m['available'] -= 4;
        $round === 1 ? LeaveDecisionWorld::reject($f, $w) : LeaveDecisionWorld::cancel($f, $w);
        $m['pending'] -= 4;
        $m['available'] += 4;
        qa44lCheck($m, $w, "reject or cancel F{$round}");
    }

    // A second grant and an over-spending adjustment are refused and change nothing.
    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => qa44lGrant($w, ['days' => '5']));
    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => qa44lAdjust($w, '-8'));
    qa44lCheck($m, $w, 'refusals change nothing');

    // The negative adjustment that leaves exactly zero succeeds (9 available - 1 taken: A holds 2; 18 - 4 = 14 halves).
    qa44lAdjust($w, '-7');
    $m['adjusted'] -= 14;
    $m['available'] -= 14;
    qa44lCheck($m, $w, 'down to exactly zero');
    expect($m['available'])->toBe(0);

    // The ledger counts by kind: a hold for every submit, a release for every end of a hold, a take and a restore.
    $kinds = LeaveSeed::connection()->table('leave_ledger_entries')->where('employee_id', $w['employee'])->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->all();
    ksort($kinds);
    expect(array_map('intval', $kinds))->toBe([
        'adjustment' => 4, 'entitlement' => 1, 'hold' => 8, 'release' => 8, 'restore' => 3, 'take' => 4,
    ]);
});

it('treats an adjustment of zero, a third-of-a-day and an over-366 amount as validation and writes nothing (AC-23)', function () {
    $w = qa44lWorld();
    qa44lGrant($w, ['days' => '5']);
    $before = World::counts();

    foreach (['0', '0.0', '0.3', '1.25', '366.5', '-366.5', '367', '-367', 'abc', ''] as $days) {
        $refused = HrRefusals::capture(fn () => qa44lAdjust($w, $days));
        expect($refused->reason)->toBe(HrRefusal::Validation, "days [{$days}]")
            ->and(LeaveSeed::names($refused, 'days'))->toBeTrue("days [{$days}] names days");
    }

    expect(World::counts())->toBe($before);

    // The bounds themselves are accepted: -366 is refused for balance, +366 accepted.
    qa44lAdjust($w, '366');
    qa44lAdjust($w, '-366');
    $m = qa44lModel();
    $m['entitled'] = 10;
    $m['adjusted'] = 0;
    $m['available'] = 10;
    qa44lCheck($m, $w, 'bounds');
});

it('refuses a note of two characters or 501, accepts 3 and 500 after trimming, and never blanks one by padding (AC-23)', function () {
    $w = qa44lWorld();
    qa44lGrant($w, ['days' => '5']);

    foreach (['ab', '  ab  ', '   a   ', str_repeat('x', 501), ''] as $note) {
        $refused = HrRefusals::capture(fn () => qa44lAdjust($w, '1', null, $note));
        expect($refused->reason)->toBe(HrRefusal::Validation, 'note ['.strlen($note).']')
            ->and(LeaveSeed::names($refused, 'note'))->toBeTrue();
    }

    qa44lAdjust($w, '1', null, 'abc');
    qa44lAdjust($w, '1', null, str_repeat('y', 500));
    qa44lAdjust($w, '1', null, '  padded  ');
    expect(LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'adjustment')->orderBy('id')->pluck('note')->sort()->values()->all())
        ->toContain('padded', 'abc');
});

it('refuses granting or adjusting one own balance, whatever else the actor holds (AC-22, AC-24)', function () {
    $w = qa44lWorld();
    $self = LeaveSeed::actor('ql-self'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $other = ['employee' => $self, 'type' => $w['type'], 'admin' => $self];

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => qa44lGrant($other, ['days' => '3']));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => qa44lAdjust($other, '3'));
    expect(World::counts()['leave_ledger_entries'])->toBe(0)
        ->and(World::counts()['leave_balances'])->toBe(0);

    // The positive control: the same grant by a third person.
    qa44lGrant($w, ['days' => '3']);
    expect(World::counts()['leave_ledger_entries'])->toBe(1);
});

it('keeps one entitlement per employee, type and year and lets other triples and adjustments through (AC-4, AC-22)', function () {
    $w = qa44lWorld();
    $second = LeaveSeed::type('QL-2'.uniqid());
    $colleague = LeaveSeed::employee('ql-colleague'.uniqid());

    qa44lGrant($w, ['days' => '4']);
    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => qa44lGrant($w, ['days' => '4']));
    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => qa44lGrant($w, ['days' => '9']), 'a different amount');
    expect(World::counts()['leave_ledger_entries'])->toBe(1);

    // The other triples.
    qa44lGrant($w, ['days' => '4', 'period_year' => 2027]);
    qa44lGrant($w, ['days' => '4'], null, $second);
    qa44lGrant(['employee' => $colleague, 'type' => $w['type'], 'admin' => $w['admin']], ['days' => '4']);
    // And any number of adjustments for the triple.
    qa44lAdjust($w, '1');
    qa44lAdjust($w, '1');
    qa44lAdjust($w, '1');

    expect(LeaveLedgerCheck::mismatches())->toBe([])
        ->and(World::counts()['leave_balances'])->toBe(4);
});

it('grants the type default when days is omitted and refuses a default of zero as validation on days (AC-21, AC-22)', function () {
    $w = qa44lWorld();
    $withDefault = LeaveSeed::type('QL-D'.uniqid(), ['annual_entitlement' => '12.5000']);
    $without = LeaveSeed::type('QL-Z'.uniqid());

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => qa44lGrant($w, [], null, $without));
    expect(LeaveSeed::names($refused, 'days'))->toBeTrue();

    $result = qa44lGrant($w, [], null, $withDefault);
    expect($result->days)->toBe('12.5000');
    expect(World::figures($w['employee'], $withDefault)['available'])->toBe(12.5);
});

it('refuses the year and amount bounds of a grant exactly at the edge (AC-22)', function () {
    $w = qa44lWorld();

    // The clock is 2026: 2027 is allowed, 2028 is not, 2000 is allowed, 1999 is not.
    foreach ([['period_year' => 2028], ['period_year' => 1999], ['period_year' => null], ['period_year' => true], ['period_year' => [2026]]] as $fields) {
        $refused = HrRefusals::capture(fn () => qa44lGrant($w, ['days' => '1'] + $fields));
        expect($refused->reason)->toBe(HrRefusal::Validation, json_encode($fields))
            ->and(LeaveSeed::names($refused, 'period_year'))->toBeTrue(json_encode($fields).' names period_year');
    }

    foreach ([['days' => '366.5'], ['days' => '0'], ['days' => '-1'], ['days' => '0.25'], ['days' => 'x']] as $fields) {
        $refused = HrRefusals::capture(fn () => qa44lGrant($w, $fields));
        expect($refused->reason)->toBe(HrRefusal::Validation, json_encode($fields))
            ->and(LeaveSeed::names($refused, 'days'))->toBeTrue(json_encode($fields).' names days');
    }
});

it('accepts the years 2000 and the current UTC year plus one, and 366 days (AC-22)', function () {
    $w = qa44lWorld();

    qa44lGrant($w, ['days' => '366', 'period_year' => 2000]);
    qa44lGrant($w, ['days' => '0.5', 'period_year' => 2027]);
    expect(World::counts()['leave_ledger_entries'])->toBe(2);
});
