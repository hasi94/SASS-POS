<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Exceptions\HrRefusal;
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
 * One success script and one refusal script per slice (T-044 plan step 9, AC-2,
 * AC-5, AC-63, AC-56): what the query-log, audit and no-side-effect sweeps of
 * step 17 run to see every operation do its work and refuse.
 *
 * Every script takes the actor (who holds every key) and the targets of
 * {@see LeaveMatrix::targets()}. A success script changes the world, so a test
 * seeds fresh targets for each. It **grows with each slice**; the scenario test
 * asserts its key set equals the operations directory, and
 * {@see self::missing()} is the rule it applies, kept apart so its own control
 * can feed it a scratch operation.
 */
final class LeaveScenario
{
    /**
     * @return array<string, array{success: callable(string, array<string, string>): mixed, refusal: array{0: HrRefusal, 1: callable(string, array<string, string>): mixed}}>
     */
    public static function scripts(): array
    {
        $body = ['code' => 'sc-new', 'name' => 'Scenario', 'is_paid' => true, 'requires_balance' => true, 'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false];
        $nobody = static fn (): string => strtoupper((string) Str::ulid());

        return [
            'CreateLeaveType' => [
                'success' => fn (string $a, array $t) => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType($body, $a)),
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(['code' => 'bad code'] + $body, $a))],
            ],
            'UpdateLeaveType' => [
                'success' => fn (string $a, array $t) => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($t['type'], ['name' => 'Renamed'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($nobody(), ['name' => 'Renamed'], $a))],
            ],
            'DeactivateLeaveType' => [
                'success' => fn (string $a, array $t) => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($t['type'], $a)),
                'refusal' => [HrRefusal::AlreadyInactive, fn (string $a, array $t) => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($t['inactive'], $a))],
            ],
            'ReactivateLeaveType' => [
                'success' => fn (string $a, array $t) => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($t['inactive'], $a)),
                'refusal' => [HrRefusal::AlreadyActive, fn (string $a, array $t) => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($t['type'], $a))],
            ],
            'DeleteLeaveType' => [
                'success' => fn (string $a, array $t) => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($t['spare'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($nobody(), $a))],
            ],
            'ListLeaveTypes' => [
                'success' => fn (string $a, array $t) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], null, null, $a)),
                'refusal' => [HrRefusal::PageSizeInvalid, fn (string $a, array $t) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], 0, null, $a))],
            ],
            'GetLeaveType' => [
                'success' => fn (string $a, array $t) => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($t['type'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($nobody(), $a))],
            ],
            'GrantLeaveEntitlement' => [
                'success' => fn (string $a, array $t) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 20], $a)),
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 0.3], $a))],
            ],
            'AdjustLeaveBalance' => [
                'success' => fn (string $a, array $t) => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 2, 'note' => 'Scenario adjustment'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(['employee_id' => $nobody(), 'leave_type_id' => $t['type'], 'period_year' => 2026, 'days' => 2, 'note' => 'Scenario adjustment'], $a))],
            ],
            'GetLeaveBalances' => [
                'success' => fn (string $a, array $t) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($t['employee'], null, null, null, $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($nobody(), null, null, null, $a))],
            ],
            'RequestLeave' => [
                // A calendar-day type with no balance, so the target employee needs no roster and no entitlement.
                'success' => function (string $a, array $t): mixed {
                    $type = LeaveSeed::type('SC-R'.uniqid(), ['counts_as' => 'calendar_day', 'requires_balance' => false]);

                    return app(RequestLeaveHandler::class)->handle(new RequestLeave(['employee_id' => $t['employee'], 'leave_type_id' => $type, 'branch_id' => $t['branch'], 'from_date' => '2026-12-21', 'to_date' => '2026-12-22'], $a));
                },
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(RequestLeaveHandler::class)->handle(new RequestLeave(['employee_id' => $t['employee'], 'leave_type_id' => $t['type'], 'branch_id' => $t['branch'], 'from_date' => 'not a date', 'to_date' => '2026-12-08'], $a))],
            ],
            'ListLeaveRequests' => [
                'success' => fn (string $a, array $t) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], null, null, $a)),
                'refusal' => [HrRefusal::PageSizeInvalid, fn (string $a, array $t) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], 0, null, $a))],
            ],
            'GetLeaveRequest' => [
                'success' => fn (string $a, array $t) => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($t['request'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($nobody(), $a))],
            ],
            'ApproveLeave' => [
                'success' => fn (string $a, array $t) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($t['request'], $t['branch'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($nobody(), $t['branch'], $a))],
            ],
            'RejectLeave' => [
                'success' => fn (string $a, array $t) => app(RejectLeaveHandler::class)->handle(new RejectLeave($t['request'], $t['branch'], 'Scenario rejection', $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(RejectLeaveHandler::class)->handle(new RejectLeave($nobody(), $t['branch'], 'Scenario rejection', $a))],
            ],
            'RevokeLeave' => [
                // Approved leave is made by fixture: a revocation needs one, and the request target is pending.
                'success' => fn (string $a, array $t) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave(LeaveSeed::request($t['employee'], $t['reference'], $t['branch'], ['status' => 'approved']), $t['branch'], 'Scenario revocation', $a)),
                'refusal' => [HrRefusal::NotApproved, fn (string $a, array $t) => app(RevokeLeaveHandler::class)->handle(new RevokeLeave($t['request'], $t['branch'], 'Scenario revocation', $a))],
            ],
            'CancelLeave' => [
                // The actor filed the request for the employee, which is what lets the actor cancel it.
                'success' => fn (string $a, array $t) => app(CancelLeaveHandler::class)->handle(new CancelLeave(LeaveSeed::request($t['employee'], $t['reference'], $t['branch'], ['requested_by' => $a]), $t['branch'], null, $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(CancelLeaveHandler::class)->handle(new CancelLeave($nobody(), $t['branch'], null, $a))],
            ],
            'ListLeaveLedgerEntries' => [
                'success' => fn (string $a, array $t) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($t['employee'], [], null, null, $a)),
                'refusal' => [HrRefusal::PageSizeInvalid, fn (string $a, array $t) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($t['employee'], [], 0, null, $a))],
            ],
        ];
    }

    /**
     * The operations that have no script, and the scripts that have no operation.
     *
     * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}>  $operations
     * @param  array<string, mixed>  $scripts
     * @return list<string>
     */
    public static function missing(array $operations, array $scripts): array
    {
        $problems = [];
        $slices = array_map(static fn (array $operation): string => $operation['slice'], $operations);

        foreach ($slices as $slice) {
            if (! array_key_exists($slice, $scripts)) {
                $problems[] = "{$slice} has no scenario script";
            }
        }

        foreach (array_keys($scripts) as $slice) {
            if (! in_array($slice, $slices, true)) {
                $problems[] = "{$slice} is scripted but is no operation";
            }
        }

        return $problems;
    }
}
