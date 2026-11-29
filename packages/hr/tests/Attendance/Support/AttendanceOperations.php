<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use ReflectionClass;

/**
 * The attendance operations, enumerated from the package's own
 * `Attendance/Features` directory (T-041 plan step 10, AC-10, D-45): never from
 * a list in a test, so a slice added tomorrow is seen the day it lands.
 *
 * Each handler's `PERMISSION` is read by reflection, then `PERMISSION_OTHERS`
 * (the second key of the two operations that name two: the clock event and the
 * clock-status read) and every `ACTION`/`ACTION_*` constant with them.
 * {@see self::violations()} is the one rule the sweep applies, kept apart from
 * the directory walk so its own mutation controls can feed it a scratch
 * operation without touching the tree.
 */
final class AttendanceOperations
{
    /**
     * @return list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}>
     */
    public static function all(): array
    {
        $found = [];

        foreach (glob(dirname(__DIR__, 3).'/src/Attendance/Features/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $slice = basename($directory);

            $found[] = self::describe($slice, "Flexipos\\Hr\\Attendance\\Features\\{$slice}\\{$slice}Handler");
        }

        usort($found, static fn (array $a, array $b): int => $a['slice'] <=> $b['slice']);

        return $found;
    }

    /**
     * @param  class-string|object  $handler
     * @return array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}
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

        $permission = $constants['PERMISSION'] ?? null;
        $others = $constants['PERMISSION_OTHERS'] ?? null;

        return [
            'slice' => $slice,
            'handler' => $class->getName(),
            'permission' => is_string($permission) ? $permission : null,
            'others' => is_string($others) ? $others : null,
            'actions' => $actions,
        ];
    }

    /**
     * Every key an operation names, the second one included.
     *
     * @param  array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}  $operation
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
     * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}>  $operations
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
