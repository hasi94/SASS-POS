<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeleteChannelConfig;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;

/**
 * Delete a channel config (T-040 plan Ruling 6, step 11, AC-23).
 *
 * Only while inactive (`config_active`): an active config is what the next
 * attempt would use. The row is removed whole, **ciphertext included**, and a
 * second delete is `config_not_found`. The audit row records the config as
 * the one projection shows it, so it holds no credential and no ciphertext.
 */
final class DeleteChannelConfigHandler
{
    public const ACTION = 'notifications_channel_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ChannelConfigRows $rows,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(DeleteChannelConfig $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CHANNELS_MANAGE);

        $id = Input::id($command->configId, 'config_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::ConfigNotFound, 'The configuration does not exist.', 'config_id');
            }

            if ((bool) $row->is_active) {
                throw NotificationRefused::because(NotificationRefusal::ConfigActive, 'An active configuration cannot be deleted; deactivate it first.', 'config_id');
            }

            $this->rows->delete($id);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'channel_config',
                $id,
                ChannelConfigView::from($row),
                null,
            );
        }, 2);
    }
}
