<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DeclaresChannelDrivers;
use Illuminate\Foundation\Application;
use LogicException;

/**
 * Every channel driver the booted providers have declared, found by channel
 * and provider (T-040 plan Ruling 3, AC-4, AC-7).
 *
 * **The same shape as `ConsumerRegistry` and `AuditCatalogue`**: it asks the
 * container which registered providers implement
 * {@see DeclaresChannelDrivers}, holds no memo and is not bound in the
 * container, so a provider registered after the first read is seen on the
 * next. A driver is selected by configuration only, by the (channel,
 * provider) of the active config; no business code names one.
 *
 * **This is not the provider whitelist.** Which providers a config may name
 * is `Channels\ProviderPolicy::AVAILABLE`, a separate list: a driver may be
 * registered without being configurable, so nothing real can be switched on
 * by data alone.
 *
 * In-app is not a driver (D-58): it has none, and asking for it answers
 * nothing.
 */
final class DriverRegistry
{
    public function __construct(private readonly Application $app) {}

    /**
     * The driver for this pair, or null when none is registered.
     *
     * @throws LogicException a duplicate pair, or a declared class that is not a driver
     */
    public function resolve(Channel $channel, string $provider): ?ChannelDriver
    {
        return $this->byPair()[$channel->value.'|'.$provider] ?? null;
    }

    /**
     * Every driver, in declaration order.
     *
     * @return list<ChannelDriver>
     *
     * @throws LogicException a duplicate pair, or a declared class that is not a driver
     */
    public function all(): array
    {
        return array_values($this->byPair());
    }

    /**
     * @return array<string, ChannelDriver>
     */
    private function byPair(): array
    {
        $byPair = [];

        foreach ($this->providers() as $provider) {
            foreach ($provider->channelDrivers() as $class) {
                foreach ($this->instancesOf($class) as $driver) {
                    $pair = $driver->channel()->value.'|'.$driver->provider();

                    if (isset($byPair[$pair])) {
                        throw new LogicException("Two channel drivers are declared for channel [{$driver->channel()->value}] and provider [{$driver->provider()}].");
                    }

                    $byPair[$pair] = $driver;
                }
            }
        }

        return $byPair;
    }

    /**
     * @return list<ChannelDriver>
     */
    private function instancesOf(string $class): array
    {
        if (! self::isDriver($class)) {
            throw new LogicException("[{$class}] does not implement ".ChannelDriver::class.'.');
        }

        if (is_a($class, BuiltPerChannel::class, true)) {
            return $class::forEachChannel($this->app);
        }

        /** @var ChannelDriver $driver */
        $driver = $this->app->make($class);

        return [$driver];
    }

    /**
     * A real runtime check, not a trusted re-statement of the published
     * contract's `@return list<class-string<ChannelDriver>>`: a provider is
     * free to lie about that generic, and a string-typed boundary keeps the
     * check from being narrowed away.
     */
    private static function isDriver(string $class): bool
    {
        return is_a($class, ChannelDriver::class, true);
    }

    /**
     * @return list<DeclaresChannelDrivers>
     */
    private function providers(): array
    {
        $providers = [];

        foreach ($this->app->getProviders(DeclaresChannelDrivers::class) as $provider) {
            if ($provider instanceof DeclaresChannelDrivers) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }
}
