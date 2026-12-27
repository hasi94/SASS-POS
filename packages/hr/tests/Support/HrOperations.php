<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use ReflectionClass;

/**
 * The operations of this package, enumerated from its own `Features`
 * directory (T-038 plan Ruling 12, AC-13): never from a list in a test, so a
 * slice added tomorrow is seen the day it lands.
 *
 * Each handler's `PERMISSION` constant is read by reflection and `ACTION`
 * constants (if any) with it. {@see self::violations()} is the one rule the
 * sweep applies, kept separate from the directory walk so its own mutation
 * controls can feed it a scratch operation without touching the tree.
 */
final class HrOperations
{
    /**
     * @return list<array{slice: string, handler: string, permission: ?string, actions: list<string>}>
     */
    public static function all(): array
    {
        $found = [];

        foreach (glob(dirname(__DIR__, 2).'/src/Features/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $slice = basename($directory);

            $found[] = self::describe($slice, "Flexipos\\Hr\\Features\\{$slice}\\{$slice}Handler");
        }

        usort($found, static fn (array $a, array $b): int => $a['slice'] <=> $b['slice']);

        return $found;
    }

    /**
     * @param  class-string|object  $handler
     * @return array{slice: string, handler: string, permission: ?string, actions: list<string>}
     */
    public static function describe(string $slice, string|object $handler): array
    {
        $class = new ReflectionClass($handler);
        $constants = $class->getConstants();

        $permission = $constants['PERMISSION'] ?? null;

        $actions = [];

        foreach ($constants as $name => $value) {
            if (($name === 'ACTION' || str_starts_with($name, 'ACTION_')) && is_string($value)) {
                $actions[] = $value;
            }
        }

        return [
            'slice' => $slice,
            'handler' => $class->getName(),
            'permission' => is_string($permission) ? $permission : null,
            'actions' => $actions,
        ];
    }

    /**
     * What is wrong with these operations: one with no key, one naming a key
     * that is not registered.
     *
     * @param  list<array{slice: string, handler: string, permission: ?string, actions: list<string>}>  $operations
     * @param  list<string>  $registered
     * @return list<string>
     */
    public static function violations(array $operations, array $registered): array
    {
        $problems = [];

        foreach ($operations as $operation) {
            if ($operation['permission'] === null) {
                $problems[] = "{$operation['slice']} names no PERMISSION constant";
            } elseif (! in_array($operation['permission'], $registered, true)) {
                $problems[] = "{$operation['slice']} names the unregistered key [{$operation['permission']}]";
            }
        }

        return $problems;
    }
}
