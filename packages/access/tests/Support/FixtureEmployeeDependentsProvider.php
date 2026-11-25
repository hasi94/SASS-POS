<?php

declare(strict_types=1);

namespace Flexipos\Access\Tests\Support;

use Flexipos\Contracts\Access\DeclaresEmployeeDependents;
use Flexipos\Contracts\Access\EmployeeDependents;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A provider that declares one {@see EmployeeDependents} answering whatever
 * kinds a test hands it (T-038 step 18, the sibling of
 * {@see FixtureAuditActionProvider}).
 *
 * Access's own tests cannot name HR, so the delete guard is proved against
 * this stand-in; the real HR answers are proved in HR's tests.
 *
 * @phpstan-consistent-constructor the one subclass adds no constructor
 */
final class FixtureEmployeeDependentsProvider extends ServiceProvider implements DeclaresEmployeeDependents
{
    /**
     * @param  list<string>  $kinds  what the declared dependents answer for every employee
     */
    public static function answering(Application $app, array $kinds): self
    {
        FakeEmployeeDependents::$kinds = $kinds;
        FakeEmployeeDependents::$asked = [];

        $provider = new self($app);

        $app->register($provider, true);

        return $provider;
    }

    public function register(): void
    {
        //
    }

    /**
     * @return list<class-string<EmployeeDependents>>
     */
    public function employeeDependents(): array
    {
        return [FakeEmployeeDependents::class];
    }
}
