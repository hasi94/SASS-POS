<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendResult;
use Flexipos\Notifications\Channels\ProviderPolicy;
use Illuminate\Contracts\Container\Container;

/**
 * The `null` provider (T-040 AC-6, AC-9, AC-18, D-58).
 *
 * It writes nothing, anywhere: no log line, no statement, no output. It
 * holds no logger and no connection, so there is nothing it could write
 * with. It declares no credential, and a config that names credentials for
 * it is refused before it is stored (`credentials_not_supported`).
 */
final class NullDriver implements BuiltPerChannel, ChannelDriver
{
    public const PROVIDER = 'null';

    public function __construct(private readonly Channel $channel) {}

    /**
     * @return list<self>
     */
    public static function forEachChannel(Container $container): array
    {
        return array_map(
            static fn (Channel $channel): self => new self($channel),
            ProviderPolicy::configurableChannels(),
        );
    }

    public function channel(): Channel
    {
        return $this->channel;
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @return list<never>
     */
    public function credentialFields(): array
    {
        return [];
    }

    public function send(OutboundMessage $message, DriverCredentials $credentials): SendResult
    {
        return SendResult::accepted(self::PROVIDER.':'.$message->clientReference);
    }
}
