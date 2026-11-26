<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DeclaresChannelDrivers;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A service provider that declares whatever driver classes a test hands it
 * (the `FixtureAuditActionProvider` shape, AC-4, AC-7).
 *
 * @phpstan-consistent-constructor
 */
final class FixtureDriverProvider extends ServiceProvider implements DeclaresChannelDrivers
{
    /** @var list<class-string> */
    private array $drivers = [];

    /**
     * @param  list<class-string>  $drivers
     */
    public static function declaring(Application $app, array $drivers): self
    {
        $provider = new self($app);
        $provider->drivers = $drivers;

        $app->register($provider, true);

        return $provider;
    }

    public function register(): void
    {
        //
    }

    /**
     * @return list<class-string<ChannelDriver>>
     */
    public function channelDrivers(): array
    {
        /** @var list<class-string<ChannelDriver>> $drivers */
        $drivers = $this->drivers;

        return $drivers;
    }
}
