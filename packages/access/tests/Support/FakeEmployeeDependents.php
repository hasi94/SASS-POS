<?php

declare(strict_types=1);

namespace Flexipos\Access\Tests\Support;

use Flexipos\Contracts\Access\EmployeeDependents;

/**
 * An {@see EmployeeDependents} whose answer a test sets, and which records
 * every employee it was asked about (T-038 step 18).
 *
 * Static, because the container builds the class from its name and a test
 * has no instance to configure; {@see FixtureEmployeeDependentsProvider}
 * resets both on each registration.
 */
final class FakeEmployeeDependents implements EmployeeDependents
{
    /** @var list<string> */
    public static array $kinds = [];

    /** @var list<string> */
    public static array $asked = [];

    /**
     * @return list<string>
     */
    public function dependentKindsOf(string $employeeId): array
    {
        self::$asked[] = $employeeId;

        return self::$kinds;
    }
}
