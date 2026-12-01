<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Exceptions\HrRefusal;
use ReflectionClass;

/**
 * The leave operations, enumerated from the package's own `Leave/Features`
 * directory (T-044 plan step 9, AC-10, AC-63, AC-68; the
 * `AttendanceOperations` shape): never
 * from a list in a test, so a slice added tomorrow is seen the day it lands.
 *
 * Each handler's `PERMISSION` is read by reflection, then `PERMISSION_OTHERS`
 * (the second key of the three operations that name two: the request, the
 * cancellation and the balance read), every `ACTION`/`ACTION_*` constant and the
 * `REFUSALS` it declares. {@see self::violations()} is the one rule the sweep
 * applies, kept apart from the directory walk so its own mutation controls can
 * feed it a scratch operation without touching the tree.
 */
final class LeaveOperations
{
    /**
     * @return list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}>
     */
    public static function all(): array
    {
        $found = [];

        foreach (glob(dirname(__DIR__, 3).'/src/Leave/Features/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $slice = basename($directory);

            $found[] = self::describe($slice, "Flexipos\\Hr\\Leave\\Features\\{$slice}\\{$slice}Handler");
        }

        usort($found, static fn (array $a, array $b): int => $a['slice'] <=> $b['slice']);

        return $found;
    }

    /**
     * @param  class-string|object  $handler
     * @return array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}
     */
    public static function describe(string $slice, string|object $handler): array
    {
        $class = new ReflectionClass($handler);
        $constants = $class->getConstants();

        $actions = [];

        foreach ($constants as $name => $value) {
            if (($name === 'ACTION' || str_starts_with($name, 'ACTION_')) && is_string($value)) {
                $actions[] = $value;
            }
        }

        $refusals = [];

        foreach (is_array($constants['REFUSALS'] ?? null) ? $constants['REFUSALS'] : [] as $refusal) {
            if ($refusal instanceof HrRefusal) {
                $refusals[] = $refusal;
            }
        }

        $permission = $constants['PERMISSION'] ?? null;
        $others = $constants['PERMISSION_OTHERS'] ?? null;

        return [
            'slice' => $slice,
            'handler' => $class->getName(),
            'permission' => is_string($permission) ? $permission : null,
            'others' => is_string($others) ? $others : null,
            'actions' => $actions,
            'refusals' => $refusals,
        ];
    }

    /**
     * Every key an operation names, the second one included.
     *
     * @param  array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}  $operation
     * @return list<string>
     */
    public static function keysOf(array $operation): array
    {
        return array_values(array_filter([$operation['permission'], $operation['others']], static fn (?string $key): bool => $key !== null));
    }

    /**
     * What is wrong with these operations: one with no key, one naming a key
     * that is not registered.
     *
     * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>, refusals: list<HrRefusal>}>  $operations
     * @param  list<string>  $registered
     * @return list<string>
     */
    public static function violations(array $operations, array $registered): array
    {
        $problems = [];

        foreach ($operations as $operation) {
            if ($operation['permission'] === null) {
                $problems[] = "{$operation['slice']} names no PERMISSION constant";
            }

            foreach (self::keysOf($operation) as $key) {
                if (! in_array($key, $registered, true)) {
                    $problems[] = "{$operation['slice']} names the unregistered key [{$key}]";
                }
            }
        }

        return $problems;
    }
}
