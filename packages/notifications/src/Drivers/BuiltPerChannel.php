<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Drivers;

use Flexipos\Contracts\Notifications\ChannelDriver;
use Illuminate\Contracts\Container\Container;

/**
 * A driver class that serves one provider on **every** outbound channel, and
 * so cannot be one instance (T-040 plan Ruling 3).
 *
 * `DeclaresChannelDrivers` lists class names, and a `ChannelDriver` serves
 * exactly one channel. The `log` and `null` providers exist for e-mail, SMS,
 * WhatsApp and push alike, so each is one class built once per channel. This
 * is the small factory the plan names: the registry calls
 * {@see self::forEachChannel()} instead of resolving the class name, and
 * everything else, a real provider that serves one channel included, is
 * resolved through the container as usual.
 */
interface BuiltPerChannel
{
    /**
     * One instance for each channel a config may exist for
     * (`ProviderPolicy::configurableChannels()`), in that order.
     *
     * @return list<ChannelDriver>
     */
    public static function forEachChannel(Container $container): array;
}
