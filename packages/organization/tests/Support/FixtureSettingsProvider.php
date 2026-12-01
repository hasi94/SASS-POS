<?php

declare(strict_types=1);

namespace Flexipos\Organization\Tests\Support;

use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A service provider that declares whatever settings a test hands it.
 *
 * The `FixturePermissionProvider` shape, for the same reason: the registry
 * sync's domain is the booted providers that declare settings, and the only
 * honest way to produce "a key nobody listed" or "two providers disagreeing"
 * is a provider the test can register at runtime. It declares nothing by
 * default and binds nothing, so registering it changes the application in one
 * way: the sync sees one more source.
 *
 * Laravel keys registered providers by class name, so a second disagreeing
 * provider needs a second class: {@see SecondFixtureSettingsProvider}.
 *
 * @phpstan-consistent-constructor the one subclass adds no constructor, which
 * is what makes `new static` in declaring() safe
 */
class FixtureSettingsProvider extends ServiceProvider implements DeclaresSettings
{
    /** @var list<SettingDeclaration> */
    protected array $declarations = [];

    /**
     * Register an instance declaring these settings and return it. `force`,
     * because `register()` otherwise returns the instance already registered
     * for the class and ignores the declarations handed in here.
     */
    public static function declaring(Application $app, SettingDeclaration ...$declarations): static
    {
        $provider = new static($app);
        $provider->declarations = array_values($declarations);

        $app->register($provider, true);

        return $provider;
    }

    public function register(): void
    {
        //
    }

    /**
     * @return list<SettingDeclaration>
     */
    public function settingDeclarations(): array
    {
        return $this->declarations;
    }
}
