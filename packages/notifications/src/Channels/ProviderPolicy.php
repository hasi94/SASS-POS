<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * Which providers a channel config may name, and for which channels (AC-3,
 * AC-5, AC-113, D-4).
 *
 * **A data whitelist, separate from the driver registry.** A driver may be
 * registered without being configurable, so a real provider cannot be
 * switched on by data before its driver and credentials ship. The scope
 * guard reads {@see self::AVAILABLE} as a literal and fails the build if it
 * is anything but `log` and `null`; a follow-up driver task widens it, and
 * the guard, deliberately, with it.
 */
final class ProviderPolicy
{
    public const AVAILABLE = ['log', 'null'];

    /**
     * Exactly `log` or `null`, compared byte for byte: `LOG` is not `log`.
     */
    public static function isAvailable(string $provider): bool
    {
        return in_array($provider, self::AVAILABLE, true);
    }

    /**
     * The channels a config may exist for: outbound and sendable, which is
     * e-mail, SMS, WhatsApp and push. In-app is always on and `webhook` is
     * not built.
     *
     * @return list<Channel>
     */
    public static function configurableChannels(): array
    {
        return array_values(array_filter(
            Channel::cases(),
            static fn (Channel $channel): bool => $channel->isOutbound() && $channel->isSendable(),
        ));
    }

    /**
     * @throws NotificationRefused channel_not_supported for `webhook`,
     *                             channel_not_configurable for `in_app`
     */
    public static function assertConfigurable(Channel $channel): void
    {
        if (! $channel->isSendable()) {
            throw NotificationRefused::because(
                NotificationRefusal::ChannelNotSupported,
                'The channel is not supported yet.',
                'channel',
            );
        }

        if (! $channel->isOutbound()) {
            throw NotificationRefused::because(
                NotificationRefusal::ChannelNotConfigurable,
                'In-app notifications are always on and have no configuration.',
                'channel',
            );
        }
    }
}
