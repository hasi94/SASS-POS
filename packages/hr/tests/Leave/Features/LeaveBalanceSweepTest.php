<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-20: the balance is its ledger (sweep)
|--------------------------------------------------------------------------
|
| The scripted scenario of the criterion runs **through the handlers**: a grant,
| two adjustments, three requests submitted, one approved, one rejected, one
| cancelled while pending, an approved one cancelled before its start, an
| approved one revoked, and a negative-allowed overdraw. Every (employee, type,
| year) triple is then recomputed from the ledger by `LeaveLedgerCheck`, whose own
| query, own half-day arithmetic and own comparison do not touch the code that
| wrote the rows. The triples examined are printed and not none.
|
| **Mutation controls**, repeated over this scenario's tenant: a balance row
| changed with no ledger entry for it, and a ledger entry written with no balance
| update, are each reported.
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
 * Run the scenario of AC-20; every step goes through the real handlers.
 *
 * @return array{employee: string, type: string, negative: string}
 */
function leaveBsScenario(): array
{
    $w = World::make();
    $negative = LeaveSeed::type('BS-N'.uniqid(), ['counts_as' => 'calendar_day', 'allows_negative_balance' => true]);
    $admin = LeaveSeed::actor('bs-admin'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $approver = LeaveSeed::actor('bs-approver'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);
    $employee = $w['employee'];

    $request = fn (string $date, ?string $type = null, int $days = 1) => World::request($w, [
        'leave_type_id' => $type ?? $w['type'], 'from_date' => $date, 'to_date' => date('Y-m-d', (int) strtotime($date.' +'.($days - 1).' days')),
    ])->id;

    // A grant and two adjustments.
    app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $employee, 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => 10], $admin));
    app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $employee, 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => 2, 'note' => 'Worked a holiday'], $admin));
    app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $employee, 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => -0.5, 'note' => 'Half day owed'], $admin));

    // Three requests submitted: one approved, one rejected, one cancelled while pending.
    $approved = $request('2026-12-07');
    $rejected = $request('2026-12-08');
    $cancelled = $request('2026-12-09');

    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($approved, $w['branch'], $approver));
    app(RejectLeaveHandler::class)->handle(new RejectLeave($rejected, $w['branch'], 'Not this week.', $approver));
    app(CancelLeaveHandler::class)->handle(new CancelLeave($cancelled, $w['branch'], null, $employee));

    // An approved one cancelled before its start, and an approved one revoked.
    $early = $request('2026-12-14');
    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($early, $w['branch'], $approver));
    app(CancelLeaveHandler::class)->handle(new CancelLeave($early, $w['branch'], 'Plans changed.', $employee));

    $revoked = $request('2026-12-15', null, 2);
    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($revoked, $w['branch'], $approver));
    app(RevokeLeaveHandler::class)->handle(new RevokeLeave($revoked, $w['branch'], 'Cover is needed.', $approver));

    // A negative-allowed overdraw: two days against a balance of none.
    $request('2026-12-21', $negative, 2);

    return ['employee' => $employee, 'type' => $w['type'], 'negative' => $negative];
}

it('leaves every stored balance equal to the figures its own ledger gives, printed and not none (AC-20)', function () {
    $ids = leaveBsScenario();

    $report = LeaveLedgerCheck::run(LeaveSeed::connection());

    fwrite(STDOUT, "\ntriples examined: ".implode(', ', array_map(static fn (string $triple): string => str_replace('|', '/', $triple), $report['triples']))."\n");

    expect($report['triples'])->toHaveCount(2)
        ->and($report['mismatches'])->toBe([]);

    $row = fn (string $type): array => (array) LeaveSeed::connection()->table('leave_balances')->where('employee_id', $ids['employee'])->where('leave_type_id', $type)->first();

    // Ten granted, plus two and less a half adjusted. One approved day stays taken; the revoked, cancelled and rejected ones are back.
    expect((float) $row($ids['type'])['entitled'])->toBe(10.0)
        ->and((float) $row($ids['type'])['adjusted'])->toBe(1.5)
        ->and((float) $row($ids['type'])['taken'])->toBe(1.0)
        ->and((float) $row($ids['type'])['pending'])->toBe(0.0)
        ->and((float) $row($ids['type'])['available'])->toBe(10.5)
        ->and((float) $row($ids['negative'])['available'])->toBe(-2.0)
        ->and((float) $row($ids['negative'])['pending'])->toBe(2.0);
});

it('reports a balance row changed with no ledger entry for it (the first mutation control)', function () {
    $ids = leaveBsScenario();

    expect(LeaveLedgerCheck::mismatches())->toBe([]);

    $row = LeaveSeed::connection()->table('leave_balances')->where('employee_id', $ids['employee'])->where('leave_type_id', $ids['type'])->first();

    app(BalanceRows::class)->update((string) $row->id, ['available' => '99.0000']);

    $mismatches = LeaveLedgerCheck::mismatches();

    expect($mismatches)->not->toBe([])
        ->and(implode(' ', $mismatches))->toContain('available');
});

it('reports a ledger entry written with no balance update (the second mutation control)', function () {
    $ids = leaveBsScenario();

    expect(LeaveLedgerCheck::mismatches())->toBe([]);

    app(LedgerRows::class)->insert([
        'id' => strtoupper((string) Str::ulid()), 'employee_id' => $ids['employee'], 'leave_type_id' => $ids['type'], 'period_year' => 2026,
        'kind' => 'adjustment', 'days' => '3.0000', 'request_id' => null, 'note' => 'Written with no balance update',
        'created_by' => $ids['employee'], 'created_at' => LeaveSeed::NOW,
    ]);

    $mismatches = LeaveLedgerCheck::mismatches();

    expect($mismatches)->not->toBe([])
        ->and(implode(' ', $mismatches))->toContain('adjusted');
});
