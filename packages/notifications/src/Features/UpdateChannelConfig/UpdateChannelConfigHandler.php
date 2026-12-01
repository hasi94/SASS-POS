<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\UpdateChannelConfig;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigInput;
use Flexipos\Notifications\Channels\ChannelConfigPatch;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Drivers\DriverRegistry;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;

/**
 * Update a channel config (T-040 plan Ruling 6, Ruling 12, step 11).
 *
 * Order: authorize, id shape, then one transaction in which the target is
 * locked first, because the sender address is judged against the channel the
 * config **already has** (AC-14) and the credentials against the driver of
 * its stored (channel, provider). Everything that can refuse refuses before
 * the one `UPDATE`, so a refusal writes nothing.
 *
 * **Credentials are write-only** (AC-22): omitted leaves them alone, an
 * explicit null clears them, an object replaces them whole and stamps
 * `credentials_updated_at`. A body that changes both fields and credentials
 * writes **two** audit rows (Ruling 12); the credentials row carries
 * `{has_credentials, credentials_updated_at}` before and after and nothing
 * else, and the fields row never shows the credentials moving, so a value,
 * the ciphertext and the change of one can only ever appear in the row
 * built for it.
 */
final class UpdateChannelConfigHandler
{
    public const ACTION = 'notifications_channel_updated';

    public const CREDENTIALS_ACTION = 'notifications_channel_credentials_changed';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ChannelConfigRows $rows,
        private readonly DriverRegistry $drivers,
        private readonly CredentialVault $vault,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(UpdateChannelConfig $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CHANNELS_MANAGE);

        $id = Input::id($command->configId, 'config_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::ConfigNotFound, 'The configuration does not exist.', 'config_id');
            }

            $patch = ChannelConfigInput::update($command->fields, Channel::from((string) $row->channel));
            $sealed = $this->sealed($patch, $row);
            $now = $this->clock->timestamp();

            $values = ['updated_at' => $now];

            foreach ($patch->changes as $column => $value) {
                $values[$column] = $column === 'settings' ? ChannelConfigRows::encodeSettings($value) : $value;
            }

            if ($patch->credentialsGiven) {
                $values['credentials'] = $sealed;
                $values['credentials_updated_at'] = $now;
            }

            $this->rows->update($id, $values);

            $afterRow = $this->rows->forUpdate($id);

            if ($afterRow === null) {
                throw new \LogicException('The configuration vanished inside its own transaction.');
            }

            $before = ChannelConfigView::from($row);
            $after = ChannelConfigView::from($afterRow);

            if ($patch->changes !== []) {
                $this->audit->record(
                    NotificationsAuditActions::MODULE,
                    $command->actorId,
                    self::ACTION,
                    'channel_config',
                    $id,
                    $before,
                    array_merge($after, ChannelConfigView::credentialsOf($before)),
                );
            }

            if ($patch->credentialsGiven) {
                $this->audit->record(
                    NotificationsAuditActions::MODULE,
                    $command->actorId,
                    self::CREDENTIALS_ACTION,
                    'channel_config',
                    $id,
                    ChannelConfigView::credentialsOf($before),
                    ChannelConfigView::credentialsOf($after),
                );
            }
        }, 2);
    }

    /**
     * The ciphertext to store: null for an explicit clear or when the body
     * names no credentials at all (the caller tells those apart by
     * `credentialsGiven`).
     *
     * @throws NotificationRefused
     */
    private function sealed(ChannelConfigPatch $patch, object $row): ?string
    {
        if (! $patch->credentialsGiven || $patch->credentials === null) {
            return null;
        }

        $driver = $this->drivers->resolve(Channel::from((string) $row->channel), (string) $row->provider)
            ?? throw NotificationRefused::because(NotificationRefusal::DriverNotRegistered, 'No driver is registered for this channel and provider.', 'provider');

        return $this->vault->seal(ChannelConfigInput::credentials($patch->credentials, $driver->credentialFields()));
    }
}
