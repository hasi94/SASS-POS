<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveType;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveType;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;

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
     * No leave slice so far needs a target that depends on who holds the key;
     * the hook is here so one that does (a request only its requester may cancel)
     * does not change the matrix test.
     *
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    public static function forHolder(array $targets, string $slice, string $holder): array
    {
        return $targets;
    }

    /**
     * Seed the targets every callable may name. A tag makes a second set possible in one test: every code that must
     * be unique carries it.
     *
     * @return array<string, string> the ids by role: `branch`, `other` (a second branch), `employee`, `type` (an active
     *                               type with no reference), `inactive` (an inactive type), `spare` (a type nothing names)
     */
    public static function targets(string $tag = ''): array
    {
        return [
            'branch' => LeaveSeed::branch(),
            'other' => LeaveSeed::branch(),
            'employee' => LeaveSeed::employee('lmx-target'.$tag),
            'type' => LeaveSeed::type('MX-ACT'.$tag),
            'inactive' => LeaveSeed::type('MX-OFF'.$tag, ['is_active' => false]),
            'spare' => LeaveSeed::type('MX-SPARE'.$tag),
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
        return [];
    }

    /**
     * The branch-scoped operations, called with the branch the caller names (null for none): the cells of AC-11 at
     * X, at Y and at no branch. None yet: the request and the decisions land with their slices.
     *
     * @return array<string, callable(?string, array<string, string>, ?string): mixed>
     */
    public static function atBranch(): array
    {
        return [];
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
        ];
    }
}
