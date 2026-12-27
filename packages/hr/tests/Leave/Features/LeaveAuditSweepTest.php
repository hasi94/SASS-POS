<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveScenario;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-63: the audit sweep
|--------------------------------------------------------------------------
|
| Every operation is enumerated from the package's own `Leave/Features`
| directory and run once in its success shape (the scenario's script, as an
| actor holding every key, against a fresh set of targets). It writes one row of
| the action it declares, or **none** for a read. A refusal writes none, and so
| do a replay and an update that changes nothing. The twelve actions of the spec
| are written out here in full and compared with `LeaveAuditActions::ALL`, which
| is built from the handlers' own constants, so a handler cannot add an action
| without this file seeing it.
|
| **Mutation control.** A scratch handler naming `leave_xyz` is reported by the
| sweep's rule, and the writer itself refuses it (the catalogue check), so an
| undeclared action fails twice.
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
 * The spec's closed list (D-28, AC-63), written out in full.
 *
 * @return list<string>
 */
function leaveAsSpecActions(): array
{
    return [
        'leave_type_created', 'leave_type_updated', 'leave_type_deactivated', 'leave_type_reactivated', 'leave_type_deleted',
        'leave_entitlement_granted', 'leave_balance_adjusted',
        'leave_requested', 'leave_approved', 'leave_rejected', 'leave_cancelled', 'leave_revoked',
    ];
}

/**
 * What is wrong with these operations' declared actions.
 *
 * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}>  $operations
 * @param  list<string>  $declared
 * @return list<string>
 */
function leaveAsUndeclaredActions(array $operations, array $declared): array
{
    $problems = [];

    foreach ($operations as $operation) {
        foreach ($operation['actions'] as $action) {
            if (! in_array($action, $declared, true)) {
                $problems[] = "{$operation['slice']} writes the undeclared action [{$action}]";
            }
        }
    }

    return $problems;
}

it('declares exactly the spec\'s twelve actions, printed, from the handlers\' own constants (AC-63, D-28)', function () {
    $declared = LeaveAuditActions::ALL;
    $spec = leaveAsSpecActions();

    foreach ($declared as $action) {
        fwrite(STDOUT, "\n".$action);
    }

    fwrite(STDOUT, "\n".count($declared)." actions\n");

    sort($declared);
    sort($spec);

    expect($spec)->toHaveCount(12)
        ->and($declared)->toBe($spec)
        ->and(LeaveAuditActions::MODULE)->toBe('hr')
        ->and(leaveAsUndeclaredActions(LeaveOperations::all(), $spec))->toBe([])
        // They are in addition to HR's own, with no name shared.
        ->and(array_intersect($spec, HrAuditActions::ALL))->toBe([]);
});

it('writes one declared row for each operation that changes something, none for a read, and none for a refusal (AC-63)', function (string $slice) {
    $operation = array_values(array_filter(LeaveOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];
    $script = LeaveScenario::scripts()[$slice];

    $actor = LeaveSeed::admin();
    $targets = LeaveMatrix::targets();

    // A refusal first: it writes nothing.
    $before = LeaveSeed::count('audit_logs');

    [, $refusal] = $script['refusal'];

    expect(fn () => $refusal($actor, $targets))->toThrow(HrRefused::class)
        ->and(LeaveSeed::count('audit_logs'))->toBe($before);

    // The success shape.
    $mark = (int) LeaveSeed::connection()->table('audit_logs')->max('id');

    $script['success']($actor, $targets);

    $rows = LeaveSeed::connection()->table('audit_logs')->where('id', '>', $mark)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    $actions = array_column($rows, 'action');

    fwrite(STDOUT, sprintf("\n%-24s %d row(s) %s", $slice, count($rows), implode(', ', $actions)));

    foreach ($rows as $row) {
        expect($row['module'])->toBe(LeaveAuditActions::MODULE)
            ->and($row['action'])->toBeIn(leaveAsSpecActions())
            ->and($row['actor_type'])->toBe('employee')
            ->and($row['actor_id'])->toBe($actor)
            ->and($row['subject_type'])->toBeIn([LeaveAuditActions::SUBJECT_TYPE, LeaveAuditActions::SUBJECT_REQUEST, LeaveAuditActions::SUBJECT_LEDGER_ENTRY])
            ->and((string) $row['subject_id'])->not->toBe('');
    }

    if ($operation['actions'] === []) {
        // A read: no row at all.
        expect($rows)->toBe([], "{$slice} writes no audit row");

        return;
    }

    expect($actions)->toBe([$operation['actions'][0]], "{$slice} writes its own action once and nothing else");
})->with(fn () => array_map(static fn (array $operation): string => $operation['slice'], LeaveOperations::all()));

it('gives a grant and an adjustment the new ledger entry as their subject, and a decision the request (AC-63, D-51)', function () {
    $actor = LeaveSeed::admin();
    $targets = LeaveMatrix::targets();

    foreach (['GrantLeaveEntitlement' => 'leave_ledger_entry', 'AdjustLeaveBalance' => 'leave_ledger_entry', 'RequestLeave' => 'leave_request', 'ApproveLeave' => 'leave_request', 'CreateLeaveType' => 'leave_type'] as $slice => $subject) {
        $mark = (int) LeaveSeed::connection()->table('audit_logs')->max('id');

        LeaveScenario::scripts()[$slice]['success']($actor, $targets);

        $row = LeaveSeed::connection()->table('audit_logs')->where('id', '>', $mark)->orderByDesc('id')->first();

        expect($row->subject_type)->toBe($subject);

        if ($subject === 'leave_ledger_entry') {
            expect(LeaveSeed::row('leave_ledger_entries', (string) $row->subject_id))->not->toBeNull();
        }
    }
});

it('writes no audit row for a replay, and none for an update that changes nothing (AC-63)', function () {
    $w = LeaveRequestWorld::make();
    LeaveRequestWorld::fund($w['employee'], $w['type'], '5.0000');
    $type = LeaveSeed::type('AS-1');
    $manager = LeaveSeed::admin('as-manager');

    $id = strtoupper((string) Str::ulid());
    LeaveRequestWorld::request($w, ['id' => $id]);

    $before = LeaveSeed::count('audit_logs');

    expect(LeaveRequestWorld::request($w, ['id' => $id])->replayed)->toBeTrue()
        ->and(LeaveSeed::count('audit_logs'))->toBe($before);

    app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($type, ['name' => 'Type AS-1'], $manager));

    expect(LeaveSeed::count('audit_logs'))->toBe($before);
});

it('writes nothing for a decision that is refused (AC-63)', function () {
    $w = World::make();
    $id = World::pending($w);
    $before = LeaveSeed::count('audit_logs');

    foreach ([
        fn () => World::approve($id, $w, $w['employee']),
        fn () => World::revoke($id, $w),
        fn () => World::cancel($id, $w, null, $w['approver']),
    ] as $refused) {
        expect($refused)->toThrow(HrRefused::class);
    }

    expect(LeaveSeed::count('audit_logs'))->toBe($before);
});

it('reports a scratch handler writing an undeclared action, and the writer refuses it (the mutation control)', function () {
    $scratch = LeaveOperations::describe('ScratchXyz', new class
    {
        public const PERMISSION = 'hr.leave.view';

        public const ACTION = 'leave_xyz';
    });

    $real = LeaveOperations::all();

    expect(leaveAsUndeclaredActions([...$real, $scratch], leaveAsSpecActions()))->toBe(['ScratchXyz writes the undeclared action [leave_xyz]'])
        ->and(leaveAsUndeclaredActions($real, leaveAsSpecActions()))->toBe([]);

    // And the writer itself refuses it, so it could never have been recorded.
    $actor = LeaveSeed::admin('scratch-admin');
    $before = LeaveSeed::count('audit_logs');

    expect(fn () => app(AuditTrail::class)->record('hr', $actor, 'leave_xyz', 'leave_request', $actor, null, ['x' => 1]))
        ->toThrow(LogicException::class, 'leave_xyz')
        ->and(LeaveSeed::count('audit_logs'))->toBe($before);
});
