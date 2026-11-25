<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Contracts\Hr\DeclaresHrReferrers;
use Flexipos\Contracts\Hr\HrReferrer;
use Flexipos\Contracts\Hr\HrReferrers;
use Illuminate\Support\ServiceProvider;

/**
 * A bound double for the HR usage ports (T-038 AC-86).
 *
 * With nothing registered the census is the empty sweep, so a rule that
 * depends on a port refuses nothing in production. A test proves the rule by
 * calling {@see self::bind()} and naming the referrers it wants reported.
 * The state is static and `bind()` resets it first, so a double cannot leak
 * from one case into the next.
 */
final class FakeHrReferrers implements HrReferrers
{
    /** @var array<string, list<HrReferrer>> */
    public static array $departments = [];

    /** @var array<string, list<HrReferrer>> */
    public static array $designations = [];

    public static function reset(): void
    {
        self::$departments = [];
        self::$designations = [];
    }

    /**
     * Register this double as a referrer source.
     */
    public static function bind(): void
    {
        self::reset();

        app()->singleton(self::class);

        app()->register(new class(app()) extends ServiceProvider implements DeclaresHrReferrers
        {
            public function hrReferrers(): array
            {
                return [FakeHrReferrers::class];
            }
        });
    }

    public function departmentReferrers(string $id): array
    {
        return self::$departments[$id] ?? [];
    }

    public function designationReferrers(string $id): array
    {
        return self::$designations[$id] ?? [];
    }
}
