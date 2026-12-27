<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetChannelConfig;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;

/**
 * Read one channel config (T-040 plan Ruling 5, step 11, AC-20, AC-104).
 *
 * Authorized before the id is even parsed, so a caller without the key learns
 * nothing about whether a config exists. The result is the one projection:
 * `has_credentials` and `credentials_updated_at`, never the value or the
 * ciphertext.
 */
final class GetChannelConfigHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly ChannelConfigRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws NotificationRefused
     */
    public function handle(GetChannelConfig $query): array
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::CHANNELS_VIEW);

        $row = $this->rows->findUnlocked(Input::id($query->configId, 'config_id'));

        if ($row === null) {
            throw NotificationRefused::because(NotificationRefusal::ConfigNotFound, 'The configuration does not exist.', 'config_id');
        }

        return ChannelConfigView::from($row);
    }
}
