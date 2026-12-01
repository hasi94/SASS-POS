<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveType;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalances;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalancesHandler;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequest;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequestHandler;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveType;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntries;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntriesHandler;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequests;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequestsHandler;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeave;
use Flexipos\Hr\Leave\Features\RequestLeave\RequestLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;
use TypeError;

/*
|--------------------------------------------------------------------------
| T-044 QA - authorization before any read, with malformed bodies, and two tenants (AC-2, AC-10, AC-11)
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
 * Every operation as a closure taking an actor id and one malformed value that is placed in every slot the operation reads.
 *
 * @return array<string, callable(?string, mixed): mixed>
 */
function qa44aOperations(): array
{
    $ulid = static fn () => strtoupper((string) Str::ulid());
    $fields = static fn (mixed $g): array => ['employee_id' => $g, 'leave_type_id' => $g, 'branch_id' => $g, 'period_year' => $g, 'days' => $g, 'note' => $g, 'from_date' => $g, 'to_date' => $g, 'id' => $g, 'code' => $g, 'name' => $g, 'reason' => $g, 'is_half_day' => $g, 'half_day_period' => $g, 'is_active' => $g, 'surprise' => $g];

    return [
        'CreateLeaveType' => fn ($a, $g) => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType($fields($g), $a)),
        'UpdateLeaveType' => fn ($a, $g) => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($ulid(), $fields($g), $a)),
        'DeactivateLeaveType' => fn ($a, $g) => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType(is_string($g) ? $g : $ulid(), $a)),
        'ReactivateLeaveType' => fn ($a, $g) => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType(is_string($g) ? $g : $ulid(), $a)),
        'DeleteLeaveType' => fn ($a, $g) => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType(is_string($g) ? $g : $ulid(), $a)),
        'GetLeaveType' => fn ($a, $g) => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType(is_string($g) ? $g : $ulid(), $a)),
        'ListLeaveTypes' => fn ($a, $g) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes(is_array($g) ? $g : ['name' => $g], $g, $g, $a)),
        'GrantLeaveEntitlement' => fn ($a, $g) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement($fields($g), $a)),
        'AdjustLeaveBalance' => fn ($a, $g) => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance($fields($g), $a)),
        'GetLeaveBalances' => fn ($a, $g) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($g, $g, $g, $g, $a)),
        'ListLeaveLedgerEntries' => fn ($a, $g) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($g, is_array($g) ? $g : ['kind' => $g], $g, $g, $a)),
        'RequestLeave' => fn ($a, $g) => app(RequestLeaveHandler::class)->handle(new RequestLeave($fields($g), $a)),
        'ListLeaveRequests' => fn ($a, $g) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests(is_array($g) ? $g : ['status' => $g], $g, $g, $a)),
        'GetLeaveRequest' => fn ($a, $g) => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($g, $a)),
        'ApproveLeave' => fn ($a, $g) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($g, $g, $a)),
        'RejectLeave' => fn ($a, $g) => app(RejectLeaveHandler::class)->handle(new RejectLeave($g, $g, $g, $a)),
        'CancelLeave' => fn ($a, $g) => app(CancelLeaveHandler::class)->handle(new CancelLeave($g, $g, $g, $a)),
        'RevokeLeave' => fn ($a, $g) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave($g, $g, $g, $a)),
    ];
}

it('names every operation of the directory in the malformed-body sweep, so a new slice cannot be skipped (AC-10, AC-11)', function () {
    $operations = array_map(fn (array $o) => $o['slice'], LeaveOperations::all());
    $mine = array_keys(qa44aOperations());
    sort($mine);

    expect(count($operations))->toBe(18)->and($mine)->toBe($operations);
});

it('refuses every operation not_permitted before any leave table is read or written, whatever malformed value fills its slots (AC-11)', function () {
    $w = World::make();
    $log = LeaveQueryLog::attach();
    $before = World::counts();
    $garbage = [null, '', 'x', 'null', 0, -1, 1.5, true, false, [], ['a' => 1], [[]], str_repeat('Z', 5000), "\0", strtolower((string) Str::ulid()), strtoupper((string) Str::ulid())];
    $keysOf = [];

    foreach (LeaveOperations::all() as $operation) {
        $keysOf[$operation['slice']] = LeaveOperations::keysOf($operation);
    }

    $bad = [];
    $examined = 0;

    foreach (qa44aOperations() as $slice => $call) {
        // An actor holding every key except the operation's own (both of the two-key operations).
        $actor = LeaveSeed::actor('qa-sweep-'.strtolower($slice).uniqid(), array_values(array_diff(LeaveSeed::allKeys(), $keysOf[$slice])));

        foreach ([$actor, LeaveSeed::nobody('qa-nobody-'.strtolower($slice).uniqid()), null, 'NOTANID', strtoupper((string) Str::ulid())] as $who) {
            foreach ($garbage as $g) {
                $log->entries = [];
                $examined++;

                try {
                    $log->during(fn () => $call($who, $g));
                    $bad[] = "{$slice} succeeded for actor ".json_encode($who).' with '.json_encode($g);

                    continue;
                } catch (HrRefused $refused) {
                    if ($refused->reason !== HrRefusal::NotPermitted) {
                        $bad[] = "{$slice} gave {$refused->reason->value} for actor ".json_encode($who).' with '.json_encode($g);
                    }
                } catch (TypeError $e) {
                    $bad[] = "{$slice} raised a TypeError for ".json_encode($g).': '.$e->getMessage();
                }

                /** @var list<array{connection: string, sql: string, caller: string}> $seen */
                $seen = $log->entries;

                foreach ($seen as $entry) {
                    if (LeaveQueryLog::touchesLeaveTable($entry['sql'])) {
                        $bad[] = "{$slice} read a leave table before refusing: ".$entry['sql'];

                        break;
                    }
                }
            }
        }
    }

    expect($examined)->toBeGreaterThan(1000)->and($bad)->toBe([], implode("\n", array_slice($bad, 0, 10)))
        ->and(World::counts())->toBe($before);
});

it('refuses a platform user with no employee row in the shop, on every operation (AC-11)', function () {
    $ghost = strtoupper((string) Str::ulid());
    $bad = [];

    foreach (qa44aOperations() as $slice => $call) {
        try {
            $call($ghost, strtoupper((string) Str::ulid()));
            $bad[] = "{$slice} succeeded";
        } catch (HrRefused $refused) {
            if ($refused->reason !== HrRefusal::NotPermitted) {
                $bad[] = "{$slice} gave {$refused->reason->value}";
            }
        }
    }

    expect($bad)->toBe([]);
});

it('passes the permission check for a holder of only that key, on every operation that has one key (AC-11)', function () {
    $passed = [];
    $problems = [];

    foreach (LeaveOperations::all() as $operation) {
        $slice = $operation['slice'];
        $keys = LeaveOperations::keysOf($operation);
        $call = qa44aOperations()[$slice];
        $only = LeaveSeed::actor('qa-only-'.strtolower($slice).uniqid(), $keys);

        try {
            $call($only, strtoupper((string) Str::ulid()));
        } catch (HrRefused $refused) {
            if ($refused->reason === HrRefusal::NotPermitted && count($keys) === 1 && ! in_array($slice, ['RequestLeave', 'ApproveLeave', 'RejectLeave', 'RevokeLeave', 'CancelLeave', 'GetLeaveBalances'], true)) {
                $problems[] = "{$slice} refused its own key holder as not_permitted";
            }
        } catch (\Throwable $e) {
            // Any other failure is past the permission check, which is all this case proves.
        }

        $passed[] = $slice;
    }

    expect($problems)->toBe([])->and($passed)->toHaveCount(18);
});

it('keeps two tenants apart: the same caller-supplied request id in A and B never replays, conflicts or decides across them (AC-2, AC-41, AC-42)', function () {
    $id = strtoupper((string) Str::ulid());

    $a = World::make();
    World::fund($a['employee'], $a['type'], '10.0000');
    $first = World::request($a, ['id' => $id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $approverA = LeaveSeed::actor('qa-apA'.uniqid(), [LeavePermissions::APPROVE], $a['branch']);

    AccessTenantFixture::switchTo('tenant-b');
    LeaveSeed::fixClock();
    $b = World::make();
    World::fund($b['employee'], $b['type'], '10.0000');
    $approverB = LeaveSeed::actor('qa-apB'.uniqid(), [LeavePermissions::APPROVE], $b['branch']);

    // In B the id is new: a different payload is a fresh request, not a conflict and not a replay.
    $second = World::request($b, ['id' => $id, 'from_date' => '2026-12-08', 'to_date' => '2026-12-09']);
    expect($second->replayed)->toBeFalse()->and($second->days)->toBe('2.0000')->and($second->id)->toBe($id);

    // A's approver cannot decide B's request and the reverse: the actor does not exist in the other tenant.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($id, $b['branch'], $approverA)));
    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($id, $b['branch'], $approverB));
    expect(LeaveSeed::row('leave_requests', $id)['status'])->toBe('approved')
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    // Back in A: untouched, still pending, and its own replay still answers its own payload.
    AccessTenantFixture::switchTo('tenant-a');
    LeaveSeed::fixClock();
    expect(LeaveSeed::row('leave_requests', $id)['status'])->toBe('pending')
        ->and((string) LeaveSeed::row('leave_requests', $id)['from_date'])->toContain('2026-12-07');
    $replay = World::request($a, ['id' => $id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    expect($replay->replayed)->toBeTrue()->and($replay->days)->toBe($first->days)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::request($a, ['id' => $id, 'from_date' => '2026-12-08', 'to_date' => '2026-12-09']));
});

it('never lets an id of one tenant read, change or list anything in the other (AC-2, AC-45)', function () {
    $a = Decide::make();
    $requestA = Decide::pending($a);
    $viewerA = LeaveSeed::actor('qa-vwA'.uniqid(), [LeavePermissions::VIEW]);

    AccessTenantFixture::switchTo('tenant-b');
    LeaveSeed::fixClock();
    $b = Decide::make();
    $viewerB = LeaveSeed::actor('qa-vwB'.uniqid(), [LeavePermissions::VIEW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($requestA, $viewerB)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($a['employee'], [], null, null, $viewerB)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($a['employee'], null, null, null, $viewerB)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($requestA, $b['branch'], $b['approver'])));
    expect(app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], null, null, $viewerB))->items)->toBe([])
        ->and(json_encode(app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], null, null, $viewerB))->items))->not->toContain($a['type']);

    AccessTenantFixture::switchTo('tenant-a');
    LeaveSeed::fixClock();
    expect(LeaveSeed::row('leave_requests', $requestA)['status'])->toBe('pending')
        ->and(app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], null, null, $viewerA))->items)->toHaveCount(1);
});
