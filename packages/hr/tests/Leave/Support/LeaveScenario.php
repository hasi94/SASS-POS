<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Exceptions\HrRefusal;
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
