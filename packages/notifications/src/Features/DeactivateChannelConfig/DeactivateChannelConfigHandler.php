<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeactivateChannelConfig;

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

/**
 * Deactivate a channel config (T-040 plan Ruling 6, step 11, AC-24, AC-118).
 *
 * The one door for `is_active` becoming false. A delivery already queued for
 * the channel is **not** touched: its attempt will find no active config and
 * fail permanently `channel_not_configured` (AC-24), and a retry after a new
 * activation can bring it back.
 */
final class DeactivateChannelConfigHandler
{
    public const ACTION = 'notifications_channel_deactivated';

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
    public function handle(DeactivateChannelConfig $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CHANNELS_MANAGE);

        $id = Input::id($command->configId, 'config_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::ConfigNotFound, 'The configuration does not exist.', 'config_id');
            }

            if (! (bool) $row->is_active) {
                throw NotificationRefused::because(NotificationRefusal::AlreadyInactive, 'The configuration is already inactive.', 'config_id');
            }

            $this->rows->update($id, ['is_active' => false, 'updated_at' => $this->clock->timestamp()]);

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
}
