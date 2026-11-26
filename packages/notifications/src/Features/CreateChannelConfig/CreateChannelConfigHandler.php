<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateChannelConfig;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigDraft;
use Flexipos\Notifications\Channels\ChannelConfigInput;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\ChannelConfigView;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Drivers\DriverRegistry;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Create a channel config (T-040 plan Ruling 6, step 11).
 *
 * Order: authorize, parse (every rejection that needs no lock), seal the
 * credentials (no key is a refusal before anything is written), then one
 * transaction. Inside it the two pre-checks, (channel, provider) and, for a
 * config created active, the channel's current holder, are locking reads,
 * and the insert follows.
 *
 * **Two backstops sit behind the pre-checks**: the unique index on
 * `(channel, provider)` and the unique index on the generated
 * `active_channel`. A violation is caught and mapped to the same refusal the
 * pre-check would have given, with the holder re-read **under a lock**. See
 * {@see ChannelConfigRows} for what a gap lock on an empty range does and
 * does not promise.
 */
final class CreateChannelConfigHandler
{
    public const ACTION = 'notifications_channel_created';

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
    public function handle(CreateChannelConfig $command): CreateChannelConfigResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::CHANNELS_MANAGE);

        $draft = ChannelConfigInput::create($command->fields);
        $sealed = $this->sealed($draft);
        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($command, $draft, $sealed, $id): void {
            $this->assertFree($draft);

            $now = $this->clock->timestamp();

            try {
                $this->rows->insert([
                    'id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'channel' => $draft->channel->value,
                    'provider' => $draft->provider,
                    'credentials' => $sealed,
                    'credentials_updated_at' => $sealed === null ? null : $now,
                    'settings' => ChannelConfigRows::encodeSettings($draft->settings),
                    'from_address' => $draft->fromAddress,
                    'is_active' => $draft->isActive,
                    'daily_limit' => $draft->dailyLimit,
                    'sent_today' => 0,
                    'sent_today_date' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->backstopRefusal($draft);
            }

            $after = $this->rows->forUpdate($id);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'channel_config',
                $id,
                null,
                $after === null ? null : ChannelConfigView::from($after),
            );
        }, 2);

        return new CreateChannelConfigResult($id);
    }

    /**
     * The ciphertext to store, or null when the body names no credentials.
     *
     * The fields are checked against what the **driver for this pair**
     * declares (AC-18), then sealed; with no key configured that is
     * `encryption_unavailable` and nothing has been written (AC-112).
     *
     * @throws NotificationRefused
     */
    private function sealed(ChannelConfigDraft $draft): ?string
    {
        if (! $draft->hasCredentials) {
            return null;
        }

        $driver = $this->drivers->resolve($draft->channel, $draft->provider)
            ?? throw NotificationRefused::because(NotificationRefusal::DriverNotRegistered, 'No driver is registered for this channel and provider.', 'provider');

        return $this->vault->seal(ChannelConfigInput::credentials($draft->credentials, $driver->credentialFields()));
    }

    /**
     * @throws NotificationRefused channel_config_exists, channel_already_active
     */
    private function assertFree(ChannelConfigDraft $draft): void
    {
        $existing = $this->rows->byPairForUpdate($draft->channel->value, $draft->provider);

        if ($existing !== null) {
            throw $this->configExists((string) $existing->id);
        }

        if ($draft->isActive) {
            $holder = $this->rows->activeHolderForUpdate($draft->channel->value);

            if ($holder !== null) {
                throw $this->alreadyActive((string) $holder->id);
            }
        }
    }

    /**
     * A unique index fired: work out which one by asking, under a lock.
     */
    private function backstopRefusal(ChannelConfigDraft $draft): NotificationRefused
    {
        $existing = $this->rows->byPairForUpdate($draft->channel->value, $draft->provider);

        if ($existing !== null) {
            return $this->configExists((string) $existing->id);
        }

        $holder = $draft->isActive ? $this->rows->activeHolderForUpdate($draft->channel->value) : null;

        if ($holder !== null) {
            return $this->alreadyActive((string) $holder->id);
        }

        return NotificationRefused::because(
            NotificationRefusal::ChannelConfigExists,
            'The configuration could not be created because it collides with another one.',
            'provider',
        );
    }

    private function configExists(string $holderId): NotificationRefused
    {
        return NotificationRefused::because(
            NotificationRefusal::ChannelConfigExists,
            "A configuration for this channel and provider already exists: [{$holderId}].",
            'provider',
            ['holder' => $holderId],
        );
    }

    private function alreadyActive(string $holderId): NotificationRefused
    {
        return NotificationRefused::because(
            NotificationRefusal::ChannelAlreadyActive,
            "Another configuration is already active for this channel: [{$holderId}].",
            'is_active',
            ['holder' => $holderId],
        );
    }
}
