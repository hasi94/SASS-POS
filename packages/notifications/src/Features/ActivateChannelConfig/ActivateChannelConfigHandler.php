<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ActivateChannelConfig;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Activate a channel config (T-040 plan Ruling 6, step 11, AC-17, AC-118).
 *
 * The one door for `is_active` becoming true (AC-118). The target is locked
 * first, then the channel's current holder is read **under a lock**. If a
 * racing activation slipped past that read (a locking read of a range that
 * has no row takes only a gap lock, see {@see ChannelConfigRows}), the unique
 * index on the generated `active_channel` refuses the `UPDATE`, and the
 * handler maps the violation to the same `channel_already_active`, naming the
 * holder it re-reads under a lock. Of two simultaneous activations exactly
 * one succeeds (`[ENGINE]`, not verifiable here).
 */
final class ActivateChannelConfigHandler
{
    public const ACTION = 'notifications_channel_activated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ChannelConfigRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ActivateChannelConfig $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CHANNELS_MANAGE);

        $id = Input::id($command->configId, 'config_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::ConfigNotFound, 'The configuration does not exist.', 'config_id');
            }

            if ((bool) $row->is_active) {
                throw NotificationRefused::because(NotificationRefusal::AlreadyActive, 'The configuration is already active.', 'config_id');
            }

            $channel = (string) $row->channel;
            $holder = $this->rows->activeHolderForUpdate($channel, $id);

            if ($holder !== null) {
                throw $this->alreadyActive((string) $holder->id);
            }

            try {
                $this->rows->update($id, ['is_active' => true, 'updated_at' => $this->clock->timestamp()]);
            } catch (UniqueConstraintViolationException) {
                $racer = $this->rows->activeHolderForUpdate($channel, $id);

                throw $racer === null
                    ? NotificationRefused::because(NotificationRefusal::ChannelAlreadyActive, 'Another configuration is already active for this channel.', 'config_id')
                    : $this->alreadyActive((string) $racer->id);
            }

            $after = $this->rows->forUpdate($id);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'channel_config',
                $id,
                ChannelConfigView::from($row),
                $after === null ? null : ChannelConfigView::from($after),
            );
        }, 2);
    }

    private function alreadyActive(string $holderId): NotificationRefused
    {
        return NotificationRefused::because(
            NotificationRefusal::ChannelAlreadyActive,
            "Another configuration is already active for this channel: [{$holderId}].",
            'config_id',
            ['holder' => $holderId],
        );
    }
}
