<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use FilesystemIterator;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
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

/**
 * The helpers that raise a fixed refusal, by the call that reaches them, and the reasons each raises (W-5). A handler that
 * calls one raises these, whether or not its own source names them, so each must be in its declared `REFUSALS`.
 */
const LEAVE_RS_HELPERS = [
    '/\bRefusals::notFound\s*\(/' => ['not_found'],
    '/\bRefusals::referenceNotFound\s*\(/' => ['reference_not_found'],
    '/\bRefusals::referenceInactive\s*\(/' => ['reference_inactive'],
    '/\bRefusals::inUse\s*\(/' => ['in_use'],
    // The stated-branch refusal.
    '/\bStatedBranch::(?:assertSame|notPermitted)\s*\(/' => ['not_permitted'],
    // The branch-liveness assertion.
    '/->assertLive\s*\(/' => ['reference_not_found', 'reference_inactive'],
    // The input helpers: a value that is not what it must be.
    '/\b(?:Input::\w+|Fields::only|HrRefused::validation|LeaveNote::parse|LeaveDays::parse|EntryRules::year|TypeRules::(?:forCreate|forUpdate)|RequestRules::(?:parse|judge))\s*\(/' => ['validation'],
    '/\bRequestRules::parse\s*\(/' => ['date_order'],
    '/\bTypeRules::forUpdate\s*\(/' => ['not_updatable_here'],
    '/\bCursor::decode\s*\(/' => ['cursor_invalid'],
    '/\bPageSize::of\s*\(/' => ['page_size_invalid'],
    '/\bThirdPerson::assert\s*\(/' => ['self_approval'],
    '/->(?:require|requireAt|requireAnyAt)\s*\(/' => ['not_permitted'],
];

/**
 * A source with its comments removed and its own `REFUSALS` declaration taken out, so a reason is counted when the code
 * raises it and not for being declared or described.
 */
function leaveRsCode(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                continue;
            }

            $code .= $token[1];
        } else {
            $code .= $token;
        }
    }

    return (string) preg_replace('/const\s+REFUSALS\s*=\s*\[.*?\];/s', '', $code);
}

/**
 * Whether a `Fields::only` call in the code carries a third argument (the keys that are not updatable here), which is what
 * makes it able to raise `not_updatable_here`.
 */
function leaveRsFieldsOnlyHasThirdArgument(string $code): bool
{
    if (preg_match_all('/\bFields::only\s*\(/', $code, $calls, PREG_OFFSET_CAPTURE) === 0) {
        return false;
    }

    foreach ($calls[0] as [$text, $offset]) {
        $depth = 0;
        $commas = 0;

        for ($i = (int) $offset + strlen($text) - 1, $length = strlen($code); $i < $length; $i++) {
            $char = $code[$i];

            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($char === ',' && $depth === 1) {
                $commas++;
            }
        }

        if ($commas >= 2) {
            return true;
        }
    }

    return false;
}

/**
 * The reasons a handler's code raises: the cases it names, and the fixed reasons of every helper it calls.
 *
 * @return list<string>
 */
function leaveRsRaised(string $source): array
{
    $code = leaveRsCode($source);
    $byName = [];

    foreach (HrRefusal::cases() as $case) {
        $byName[$case->name] = $case->value;
    }

    $raised = [];

    if (preg_match_all('/\bHrRefusal::([A-Za-z]+)\b/', $code, $named) > 0) {
        foreach ($named[1] as $name) {
            if (isset($byName[$name])) {
                $raised[] = $byName[$name];
            }
        }
    }

    foreach (LEAVE_RS_HELPERS as $pattern => $reasons) {
        if (preg_match($pattern, $code) === 1) {
            array_push($raised, ...$reasons);
        }
    }

    if (leaveRsFieldsOnlyHasThirdArgument($code)) {
        $raised[] = 'not_updatable_here';
    }

    $raised = array_values(array_unique($raised));
    sort($raised);

    return $raised;
}

/**
 * What one handler raises and does not declare.
 *
 * @param  array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}  $operation
 * @return list<string>
 */
function leaveRsUndeclared(array $operation, string $source): array
{
    $declared = array_map(static fn (HrRefusal $refusal): string => $refusal->value, $operation['refusals']);
    $problems = [];

    foreach (leaveRsRaised($source) as $reason) {
        if (! in_array($reason, $declared, true)) {
            $problems[] = "{$operation['slice']} raises [{$reason}] and does not declare it";
        }
    }

    return $problems;
}

/**
 * The source file of a handler class.
 */
function leaveRsSourceOf(string $handler): string
{
    $file = (new ReflectionClass($handler))->getFileName();

    return $file === false ? '' : (string) file_get_contents($file);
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

it('has every handler declare each refusal its own code and its helpers raise, one handler at a time (AC-68, W-5)', function () {
    $operations = LeaveOperations::all();
    $problems = [];
    $raisedAll = [];

    foreach ($operations as $operation) {
        $source = leaveRsSourceOf($operation['handler']);
        $raised = leaveRsRaised($source);
        $raisedAll[$operation['slice']] = $raised;
        $problems = [...$problems, ...leaveRsUndeclared($operation, $source)];

        fwrite(STDOUT, sprintf("\n%-24s raises %s", $operation['slice'], implode(', ', $raised)));
    }

    fwrite(STDOUT, "\n");

    expect($problems)->toBe([])
        // The check looked at every handler and found something to judge in each.
        ->and(count($raisedAll))->toBe(count($operations))
        ->and(count(array_filter($raisedAll, static fn (array $raised): bool => $raised !== [])))->toBe(count($operations));
});

it('expands each helper to its fixed refusals, and reports a handler that calls one without declaring it (the mutation control)', function () {
    $handler = static fn (string $call): string => "<?php\nfinal class ScratchHandler\n{\n    public function handle(): void\n    {\n        {$call}\n    }\n}\n";
    $judge = static function (string $call, HrRefusal ...$declared) use ($handler): array {
        $scratch = LeaveOperations::describe('Scratch', new class
        {
            public const PERMISSION = 'hr.leave.view';

            public const REFUSALS = [];
        });
        $scratch['refusals'] = array_values($declared);

        return leaveRsUndeclared($scratch, $handler($call));
    };

    $cases = [
        'Refusals::notFound($a, $b);' => [['not_found'], [HrRefusal::NotFound]],
        'Refusals::referenceNotFound($a, $b);' => [['reference_not_found'], [HrRefusal::ReferenceNotFound]],
        'Refusals::referenceInactive($a, $b);' => [['reference_inactive'], [HrRefusal::ReferenceInactive]],
        'Refusals::inUse($a, $b);' => [['in_use'], [HrRefusal::InUse]],
        'StatedBranch::assertSame($a, $b, $c);' => [['not_permitted'], [HrRefusal::NotPermitted]],
        '$this->branches->assertLive($a);' => [['reference_inactive', 'reference_not_found'], [HrRefusal::ReferenceNotFound, HrRefusal::ReferenceInactive]],
        'Input::id($a, $b);' => [['validation'], [HrRefusal::Validation]],
        'Fields::only($a, $b);' => [['validation'], [HrRefusal::Validation]],
        'Fields::only($a, $b, $c);' => [['not_updatable_here', 'validation'], [HrRefusal::Validation, HrRefusal::NotUpdatableHere]],
        'Cursor::decode($a, $b, 2);' => [['cursor_invalid'], [HrRefusal::CursorInvalid]],
        'PageSize::of($a, $b, $c);' => [['page_size_invalid'], [HrRefusal::PageSizeInvalid]],
        'ThirdPerson::assert($a, $b);' => [['self_approval'], [HrRefusal::SelfApproval]],
        '$this->authorize->requireAt($a, $b, $c);' => [['not_permitted'], [HrRefusal::NotPermitted]],
    ];

    foreach ($cases as $call => [$raised, $declared]) {
        $names = array_map(static fn (string $reason): string => "Scratch raises [{$reason}] and does not declare it", $raised);

        // Undeclared: reported, each reason. Declared: clean.
        expect([$call => $judge($call)])->toBe([$call => $names])
            ->and([$call => $judge($call, ...$declared)])->toBe([$call => []]);
    }

    // A comment that names a helper raises nothing, and a declaration is not a raise.
    expect($judge("// Refusals::inUse(\$a, \$b);\n        /* Input::id(\$a, 'x'); */"))->toBe([])
        ->and(leaveRsRaised("<?php\nfinal class X\n{\n    public const REFUSALS = [HrRefusal::InUse];\n}\n"))->toBe([])
        // A reason named in the code is raised.
        ->and($judge('throw HrRefused::because(HrRefusal::Overlap, "x", null);'))->toBe(['Scratch raises [overlap] and does not declare it']);

    // A one-line mutation of a real handler: the in-use helper called by a handler that does not declare in_use.
    $real = LeaveOperations::all();
    $delete = array_values(array_filter($real, static fn (array $operation): bool => $operation['slice'] === 'DeleteLeaveType'))[0];
    $without = $delete;
    $without['refusals'] = array_values(array_filter($delete['refusals'], static fn (HrRefusal $refusal): bool => $refusal !== HrRefusal::InUse));

    expect(leaveRsUndeclared($delete, leaveRsSourceOf($delete['handler'])))->toBe([])
        ->and(leaveRsUndeclared($without, leaveRsSourceOf($delete['handler'])))->toBe(['DeleteLeaveType raises [in_use] and does not declare it']);
});
