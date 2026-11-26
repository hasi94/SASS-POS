<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Channels;

use SensitiveParameter;

use Flexipos\Contracts\Notifications\Channel;

/**
 * A parsed create body for a channel config (T-040 plan step 5).
 *
 * Everything that can be judged without the driver is judged. `credentials`
 * is carried **raw**: which fields are legal depends on the driver the
 * (channel, provider) pair resolves to, so the handler checks it with
 * {@see ChannelConfigInput::credentials()} once it has the driver's declared
 * fields.
 */
final readonly class ChannelConfigDraft
{
    /**
     * @param  array<string, string|int|bool>|null  $settings
     */
    public function __construct(
        public Channel $channel,
        public string $provider,
        public ?string $fromAddress,
        public ?array $settings,
        public bool $isActive,
        public ?int $dailyLimit,
        public bool $hasCredentials,
        #[SensitiveParameter] public mixed $credentials,
    ) {}
}
