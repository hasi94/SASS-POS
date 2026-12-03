<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Payroll\Support\EmployeeRowLocks;
use LogicException;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| T-050 step I1 - EmployeeRowLocks (AC-79 construction half, plan Ruling 2)
|--------------------------------------------------------------------------
|
| Locks judge nothing: the helper takes the subject and the actor, drops
| repeats and nulls, sorts the ids as bytes (the upper-case ULID order of the
| engine's binary collation) and takes each row exclusively through access's
| published contract. It returns nothing and opens no transaction.
*/

/**
 * A contract double that records the ids it was asked to lock.
 */
final class ErlRecorder implements EmployeeStandings
{
    /** @var list<string> */
    public array $locked = [];

    public function standingOf(string $id): EmployeeStanding
    {
        return EmployeeStanding::Acting;
    }

    public function existsIncludingDeleted(string $id): bool
    {
        return true;
    }

    public function lockStandingOf(string $id): EmployeeStanding
    {
        $this->locked[] = $id;

        return EmployeeStanding::Acting;
    }
}

function erlRecorder(): ErlRecorder
{
    return new ErlRecorder;
}

it('locks a subject below the actor, then the actor, in ascending order (AC-79)', function () {
    $double = erlRecorder();

    (new EmployeeRowLocks($double))->lock('01AAAAAAAAAAAAAAAAAAAAAAAA', ['01BBBBBBBBBBBBBBBBBBBBBBBB']);

    expect($double->locked)->toBe(['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB']);
});

it('locks a subject above the actor with the actor first, still ascending (AC-79)', function () {
    $double = erlRecorder();

    (new EmployeeRowLocks($double))->lock('01BBBBBBBBBBBBBBBBBBBBBBBB', ['01AAAAAAAAAAAAAAAAAAAAAAAA']);

    expect($double->locked)->toBe(['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB']);
});

it('locks a repeated id once and skips a null', function () {
    $double = erlRecorder();

    (new EmployeeRowLocks($double))->lock('01BBBBBBBBBBBBBBBBBBBBBBBB', ['01BBBBBBBBBBBBBBBBBBBBBBBB', null]);

    expect($double->locked)->toBe(['01BBBBBBBBBBBBBBBBBBBBBBBB']);
});

it('records exactly what it was passed: upper case is the caller\'s duty, so nothing is folded here', function () {
    $double = erlRecorder();

    (new EmployeeRowLocks($double))->lock('01b', ['01A']);

    expect($double->locked)->toBe(['01A', '01b']);
});

it('opens no transaction: against the real contract outside one it throws (AC-79)', function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');

    try {
        $locks = new EmployeeRowLocks(app(EmployeeStandings::class));

        expect(fn () => $locks->lock(PayrollOps::ulid(), [PayrollOps::ulid()]))->toThrow(LogicException::class);
    } finally {
        AccessTenantFixture::forget();
        AccessTenantFixture::deleteRoot();
    }
});
