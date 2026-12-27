<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

/**
 * The scratch classes the AC-101 and AC-2 mutation controls run real
 * statements through, so the query log has a real caller to attribute them
 * to.
 *
 * **Not production code and never reachable from it**: only the controls of
 * `HrQueryLogTest` call it, and its statements are the violations the rules
 * must report.
 */
final class HrScratchReader
{
    /**
     * An HR class reading `employees` itself, which only access may do.
     */
    public static function employees(): int
    {
        return HrSeed::connection()->table('employees')->count();
    }

    /**
     * A statement on an HR table that carries a tenant column.
     *
     * @return list<object>
     */
    public static function withTenantPredicate(): array
    {
        return HrSeed::connection()->table('departments')->select('id')->selectRaw("'x' as tenant_id")->get()->all();
    }

    /**
     * A read of an HR table (the caller is the class that runs it, so a
     * control that forces another caller reads through this one).
     */
    public static function profiles(): int
    {
        return HrSeed::connection()->table('employee_profiles')->count();
    }
}
