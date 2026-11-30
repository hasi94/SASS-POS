<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use FilesystemIterator;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-68: the refusal vocabulary sweep
|--------------------------------------------------------------------------
|
| The spec names a closed set of twenty-five refusal reasons for leave: the
| twenty-one reused ones and the four new ones. This sweep enumerates every
| operation's declared `REFUSALS` from the directory and prints them, asserts
| each is in that set, and reads the source of the whole leave tree for every
| `HrRefusal::` case it names, asserting each of those is in the set too, so a
| handler that raises a reason it never declared is found as well as one that
| declares an unnamed reason.
|
| **Mutation control**: a scratch operation declaring `time_in_future`, a reason
| of the attendance spec that no leave criterion names, is reported.
*/

uses(TestCase::class);

/**
 * The spec's named set, written out in full (AC-68, the head of the acceptance criteria).
 *
 * @return list<string>
 */
function leaveRsSpecSet(): array
{
    return [
        'not_permitted', 'validation', 'not_found', 'not_updatable_here', 'reference_not_found', 'reference_inactive',
        'code_in_use', 'in_use', 'already_inactive', 'already_active', 'date_order', 'page_size_invalid', 'cursor_invalid',
        'employee_not_active', 'branch_mismatch', 'day_locked', 'replay_conflict', 'overlap', 'self_approval', 'not_pending',
        'range_invalid',
        'insufficient_balance', 'already_granted', 'leave_started', 'not_approved',
    ];
}

/**
 * The refusals these operations declare that the spec does not name.
 *
 * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}>  $operations
 * @param  list<string>  $set
 * @return list<string>
 */
function leaveRsUnnamed(array $operations, array $set): array
{
    $problems = [];

    foreach ($operations as $operation) {
        foreach ($operation['refusals'] as $refusal) {
            if (! in_array($refusal->value, $set, true)) {
                $problems[] = "{$operation['slice']} declares the refusal [{$refusal->value}], which no criterion names";
            }
        }
    }

    return $problems;
}

/**
 * The reasons the source of the leave tree names, as their stable values.
 *
 * @return array<string, list<string>> the reason value => the files naming it
 */
function leaveRsSourceReasons(): array
{
    $byName = [];

    foreach (HrRefusal::cases() as $case) {
        $byName[$case->name] = $case->value;
    }

    $found = [];
    $root = dirname(__DIR__, 3).'/src/Leave';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match_all('/\bHrRefusal::([A-Za-z]+)\b/', (string) file_get_contents($file->getPathname()), $matches) > 0) {
            foreach ($matches[1] as $name) {
                if (isset($byName[$name])) {
                    $found[$byName[$name]][] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
    }

    ksort($found);

    return $found;
}

it('has the spec\'s twenty-five reasons, the four new ones among them, each a case of the refusal enum (AC-68)', function () {
    $set = leaveRsSpecSet();
    $values = array_map(static fn (HrRefusal $case): string => $case->value, HrRefusal::cases());

    expect($set)->toHaveCount(25)
        ->and(array_unique($set))->toHaveCount(25)
        ->and(array_diff($set, $values))->toBe([])
        ->and(array_intersect(['insufficient_balance', 'already_granted', 'leave_started', 'not_approved'], $set))->toHaveCount(4)
        ->and($values)->toHaveCount(51);
});

it('prints every operation\'s declared refusals, and each is in the spec\'s set (AC-68)', function () {
    $operations = LeaveOperations::all();
    $declared = [];

    foreach ($operations as $operation) {
        $values = array_map(static fn (HrRefusal $refusal): string => $refusal->value, $operation['refusals']);
        $declared = array_merge($declared, $values);

        fwrite(STDOUT, sprintf("\n%-24s %s", $operation['slice'], implode(', ', $values)));
    }

    fwrite(STDOUT, "\n".count($operations).' operations, '.count(array_unique($declared))." distinct reasons\n");

    expect($operations)->not->toBe([])
        ->and(leaveRsUnnamed($operations, leaveRsSpecSet()))->toBe([])
        // Every operation can refuse for want of the key, and the four new reasons are each declared by someone.
        ->and(count(array_filter($operations, static fn (array $operation): bool => in_array(HrRefusal::NotPermitted, $operation['refusals'], true))))->toBe(count($operations));

    foreach (['insufficient_balance', 'already_granted', 'leave_started', 'not_approved'] as $new) {
        expect($declared)->toContain($new);
    }
});

it('finds every reason the leave source names in the spec\'s set, so none is raised that no operation declared (AC-68)', function () {
    $named = leaveRsSourceReasons();
    $declared = [];

    foreach (LeaveOperations::all() as $operation) {
        foreach ($operation['refusals'] as $refusal) {
            $declared[$refusal->value] = true;
        }
    }

    fwrite(STDOUT, "\nreasons named in src/Leave: ".implode(', ', array_keys($named))."\n");

    expect($named)->not->toBe([])
        ->and(array_values(array_diff(array_keys($named), leaveRsSpecSet())))->toBe([])
        // A declaration is a promise about what can be raised: whatever the handlers declare, the source raises or maps.
        ->and(array_values(array_diff(array_keys($declared), array_keys($named))))->toBe([]);
});

it('reports a scratch operation declaring a refusal no criterion names (the mutation control)', function () {
    $scratch = LeaveOperations::describe('ScratchLate', new class
    {
        public const PERMISSION = 'hr.leave.view';

        public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::TimeInFuture];
    });

    $real = LeaveOperations::all();

    expect(leaveRsUnnamed([...$real, $scratch], leaveRsSpecSet()))->toBe(['ScratchLate declares the refusal [time_in_future], which no criterion names'])
        ->and(leaveRsUnnamed($real, leaveRsSpecSet()))->toBe([]);
});
