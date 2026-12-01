<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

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
use Illuminate\Support\Str;

/**
 * One callable per slice for the leave authorization matrix (T-044 plan step 9,
 * AC-11): the `AttendanceMatrix`
 * shape. It **grows with each slice**, and the matrix test asserts its key set
 * equals the operations directory, so a slice added without a row here fails.
 *
 * Each callable takes the actor and a map of seeded targets and runs the slice
 * with a call that names a real target. **Every write callable also carries a
 * malformed twin**, {@see self::malformed()}: the same call with an unknown
 * field and a malformed id, which a caller without the key must be refused with
 * `not_permitted` before the body is looked at (lesson 5).
 */
final class LeaveMatrix
{
    /**
     * The targets with one adjusted for the holder of exactly the slice's key.
     * A cancellation is refused to a third person, so its holder of the one key is made the
     * requester of the request it cancels (filed for the target employee).
     *
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    public static function forHolder(array $targets, string $slice, string $holder): array
    {
        if ($slice === 'CancelLeave') {
            $targets['request'] = self::requestFor($targets, $targets['employee'], $targets['branch'], $holder);
        }

        return $targets;
    }

    /**
     * The targets for one actor's branch cells, made **before** the cell is recorded so the fixtures are not statements of
     * the run: a cancellation's requests are filed by that actor, who is then not a third person to them.
     *
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    public static function forBranchCell(array $targets, string $slice, string $actor): array
    {
        if ($slice === 'CancelLeave') {
            $targets['request'] = self::requestFor($targets, $targets['employee'], $targets['branch'], $actor);
            $targets['request_other'] = self::requestFor($targets, $targets['employee'], $targets['other'], $actor);
        }

        return $targets;
    }

    /**
     * The prepared request at the stated branch: the one at the second branch when that is the branch, else the first.
     *
     * @param  array<string, string>  $targets
     */
    public static function requestAt(array $targets, ?string $branch): string
    {
        return $branch === $targets['other'] ? $targets['request_other'] : $targets['request'];
    }

    /**
     * A pending request of an employee under the reference type, at the stated branch when it is one of the two
     * targets (so a decision at that branch is not refused for naming the wrong one) and at the first otherwise.
     *
     * @param  array<string, string>  $targets
     */
    public static function requestFor(array $targets, string $employeeId, ?string $branch, string $requestedBy): string
    {
        $at = in_array($branch, [$targets['branch'], $targets['other']], true) ? (string) $branch : $targets['branch'];

        return LeaveSeed::request($employeeId, $targets['reference'], $at, ['requested_by' => $requestedBy]);
    }

    /**
     * Seed the targets every callable may name. A tag makes a second set possible in one test: every code that must
     * be unique carries it.
     *
     * @return array<string, string> the ids by role: `branch`, `other` (a second branch), `employee`, `type` (an active
     *                               type with no reference), `inactive` (an inactive type), `spare` (a type nothing names),
     *                               `reference` (a type no balance is kept for, which only the requests name), `request` and `request_other` (a
     *                               pending request of the employee at the first and at the second branch, under it)
     */
    public static function targets(string $tag = ''): array
    {
        $branch = LeaveSeed::branch();
        $other = LeaveSeed::branch();
        $employee = LeaveSeed::employee('lmx-target'.$tag);
        $reference = LeaveSeed::type('MX-REF'.$tag, ['requires_balance' => false, 'counts_as' => 'calendar_day']);

        return [
            'branch' => $branch,
            'other' => $other,
            'employee' => $employee,
            'type' => LeaveSeed::type('MX-ACT'.$tag),
            'inactive' => LeaveSeed::type('MX-OFF'.$tag, ['is_active' => false]),
            'spare' => LeaveSeed::type('MX-SPARE'.$tag),
            'reference' => $reference,
            'request' => LeaveSeed::request($employee, $reference, $branch),
            'request_other' => LeaveSeed::request($employee, $reference, $other, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']),
        ];
    }

    /**
     * The operations whose second key the slice's callable exercises, run as the actor themselves. None yet: the
     * request, the cancellation and the balance read name two keys when they land.
     *
     * @return array<string, callable(?string, array<string, string>): mixed>
     */
    public static function selfSlices(): array
    {
        return [
            // The employee is the actor, who asks at a branch: the own key.
            'GetLeaveBalances' => fn (?string $a, array $t) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($a, $t['branch'], null, null, $a)),
            'RequestLeave' => fn (?string $a, array $t) => app(RequestLeaveHandler::class)->handle(new RequestLeave(self::requestBody($t, (string) $a, $t['branch']), $a)),
            // A cancellation of the actor's own request, which only the actor's own key allows.
            'CancelLeave' => fn (?string $a, array $t) => app(CancelLeaveHandler::class)->handle(new CancelLeave(self::requestFor($t, (string) $a, $t['branch'], (string) $a), $t['branch'], null, $a)),
        ];
    }

    /**
     * The branch-scoped operations, called with the branch the caller names (null for none): the cells of AC-11 at
     * X, at Y and at no branch. None yet: the request and the decisions land with their slices.
     *
     * @return array<string, callable(?string, array<string, string>, ?string): mixed>
     */
    public static function atBranch(): array
    {
        return [
            'RequestLeave' => fn (?string $a, array $t, ?string $branch) => app(RequestLeaveHandler::class)->handle(new RequestLeave(self::requestBody($t, $t['employee'], $branch), $a)),
            'ApproveLeave' => fn (?string $a, array $t, ?string $branch) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave(self::requestAt($t, $branch), $branch, $a)),
            'RejectLeave' => fn (?string $a, array $t, ?string $branch) => app(RejectLeaveHandler::class)->handle(new RejectLeave(self::requestAt($t, $branch), $branch, 'Matrix rejection', $a)),
            'RevokeLeave' => fn (?string $a, array $t, ?string $branch) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave(self::requestAt($t, $branch), $branch, 'Matrix revocation', $a)),
            'CancelLeave' => fn (?string $a, array $t, ?string $branch) => app(CancelLeaveHandler::class)->handle(new CancelLeave(self::requestAt($t, $branch), $branch, null, $a)),
        ];
    }

    /**
     * A request body for an employee at a branch, **carrying a caller id**: a handler that looks the id up before it
     * asks the permission has then read a leave table, which the matrix's "no statement" cell sees (mutation M2).
     *
     * @param  array<string, string>  $targets
     * @return array<string, mixed>
     */
    public static function requestBody(array $targets, string $employeeId, ?string $branch): array
    {
        return [
            'id' => strtoupper((string) Str::ulid()),
            'employee_id' => $employeeId,
            'leave_type_id' => $targets['type'],
            'branch_id' => $branch,
            'from_date' => '2026-11-23',
            'to_date' => '2026-11-24',
        ];
    }

    /**
     * @return array<string, callable(?string, array<string, string>): mixed>
     */
    public static function slices(): array
    {
        $body = ['code' => 'mx-new', 'name' => 'Matrix', 'is_paid' => true, 'requires_balance' => true, 'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false];

        return [
            'CreateLeaveType' => fn (?string $a, array $t) => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType($body, $a)),
            'UpdateLeaveType' => fn (?string $a, array $t) => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($t['type'], ['name' => 'Renamed'], $a)),
            'DeactivateLeaveType' => fn (?string $a, array $t) => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($t['type'], $a)),
            'ReactivateLeaveType' => fn (?string $a, array $t) => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($t['inactive'], $a)),
            'DeleteLeaveType' => fn (?string $a, array $t) => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($t['spare'], $a)),
            'ListLeaveTypes' => fn (?string $a, array $t) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], null, null, $a)),
            'GetLeaveType' => fn (?string $a, array $t) => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($t['type'], $a)),
            'GrantLeaveEntitlement' => fn (?string $a, array $t) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 5], $a)),
            'AdjustLeaveBalance' => fn (?string $a, array $t) => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 1, 'note' => 'Matrix adjustment'], $a)),
            'GetLeaveBalances' => fn (?string $a, array $t) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($t['employee'], null, null, null, $a)),
            'ListLeaveLedgerEntries' => fn (?string $a, array $t) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($t['employee'], [], null, null, $a)),
            'RequestLeave' => fn (?string $a, array $t) => app(RequestLeaveHandler::class)->handle(new RequestLeave(self::requestBody($t, $t['employee'], $t['branch']), $a)),
            'ListLeaveRequests' => fn (?string $a, array $t) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], null, null, $a)),
            'GetLeaveRequest' => fn (?string $a, array $t) => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($t['request'], $a)),
            'ApproveLeave' => fn (?string $a, array $t) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($t['request'], $t['branch'], $a)),
            'RejectLeave' => fn (?string $a, array $t) => app(RejectLeaveHandler::class)->handle(new RejectLeave($t['request'], $t['branch'], 'Matrix rejection', $a)),
            'RevokeLeave' => fn (?string $a, array $t) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave($t['request'], $t['branch'], 'Matrix revocation', $a)),
            'CancelLeave' => fn (?string $a, array $t) => app(CancelLeaveHandler::class)->handle(new CancelLeave($t['request'], $t['branch'], null, $a)),
        ];
    }

    /**
     * The malformed twin of each write slice: an unknown field and a malformed id in place of the valid body. A caller
     * without the key is refused `not_permitted` for these exactly as for the valid call, before any statement.
     *
     * @return array<string, callable(?string, array<string, string>): mixed>
     */
    public static function malformed(): array
    {
        return [
            'CreateLeaveType' => fn (?string $a, array $t) => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(['colour' => 'red', 'code' => 7], $a)),
            'UpdateLeaveType' => fn (?string $a, array $t) => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType('not-an-id', ['colour' => 'red'], $a)),
            'DeactivateLeaveType' => fn (?string $a, array $t) => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType('not-an-id', $a)),
            'ReactivateLeaveType' => fn (?string $a, array $t) => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType('not-an-id', $a)),
            'DeleteLeaveType' => fn (?string $a, array $t) => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType('not-an-id', $a)),
            'ListLeaveTypes' => fn (?string $a, array $t) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes(['colour' => 'red'], 'fifty', 'garbage', $a)),
            'GetLeaveType' => fn (?string $a, array $t) => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType('not-an-id', $a)),
            'GrantLeaveEntitlement' => fn (?string $a, array $t) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['colour' => 'red', 'employee_id' => 'not-an-id'], $a)),
            'AdjustLeaveBalance' => fn (?string $a, array $t) => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['colour' => 'red', 'employee_id' => 'not-an-id'], $a)),
            'GetLeaveBalances' => fn (?string $a, array $t) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances('not-an-id', 'x', 'y', 'z', $a)),
            'ListLeaveLedgerEntries' => fn (?string $a, array $t) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries('not-an-id', ['colour' => 'red'], 'fifty', 'garbage', $a)),
            'RequestLeave' => fn (?string $a, array $t) => app(RequestLeaveHandler::class)->handle(new RequestLeave(['id' => 'not-an-id', 'colour' => 'red', 'employee_id' => $t['employee'], 'branch_id' => $t['branch']], $a)),
            'ListLeaveRequests' => fn (?string $a, array $t) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests(['colour' => 'red'], 'fifty', 'garbage', $a)),
            'GetLeaveRequest' => fn (?string $a, array $t) => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest('not-an-id', $a)),
            'ApproveLeave' => fn (?string $a, array $t) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave('not-an-id', $t['branch'], $a)),
            'RejectLeave' => fn (?string $a, array $t) => app(RejectLeaveHandler::class)->handle(new RejectLeave('not-an-id', $t['branch'], 'x', $a)),
            'RevokeLeave' => fn (?string $a, array $t) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave('not-an-id', $t['branch'], 'x', $a)),
            'CancelLeave' => fn (?string $a, array $t) => app(CancelLeaveHandler::class)->handle(new CancelLeave('not-an-id', $t['branch'], 'x', $a)),
        ];
    }
}
