<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: one transaction (AC-43, AC-64)
|--------------------------------------------------------------------------
|
| The request row, its day rows, its hold, the balance row and the audit row are
| written together or not at all. The forced failure arrives after all of them.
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

it('persists no request, no day row, no ledger entry, no balance change and no audit row when the audit write fails after them (AC-43, AC-64)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $before = World::counts();
    $balance = LeaveSeed::snapshot('leave_balances');

    expect(fn () => HrFailingAudit::during(fn () => World::request($w, ['reason' => 'Medical appointment at the clinic'])))->toThrow(RuntimeException::class)
        ->and(World::counts())->toBe($before)
        ->and(LeaveSeed::snapshot('leave_balances'))->toBe($balance);

    // The control: without the forced failure everything persists.
    World::request($w, ['reason' => 'Medical appointment at the clinic']);

    expect(World::counts())->toBe(['leave_requests' => 1, 'leave_request_days' => 2, 'leave_ledger_entries' => 2, 'leave_balances' => 1, 'audit_logs' => 1])
        ->and(World::figures($w['employee'], $w['type'])['pending'])->toBe(2.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('leaves a type without a balance with no ledger and no balance row after a failure too (AC-43, AC-39)', function () {
    $w = World::make(['requires_balance' => false]);

    expect(fn () => HrFailingAudit::during(fn () => World::request($w)))->toThrow(RuntimeException::class)
        ->and(World::counts())->toBe(['leave_requests' => 0, 'leave_request_days' => 0, 'leave_ledger_entries' => 0, 'leave_balances' => 0, 'audit_logs' => 0]);
});
