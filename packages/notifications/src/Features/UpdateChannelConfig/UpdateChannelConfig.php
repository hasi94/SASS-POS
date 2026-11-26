<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\UpdateChannelConfig;

use SensitiveParameter;

/**
 * Update a channel config (T-040 AC-14 to AC-16, AC-18 to AC-22, AC-112,
 * AC-118).
 */
final class UpdateChannelConfig
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ChannelConfigInput::update`
     */
    public function __construct(
        public readonly string $configId,
        #[SensitiveParameter] public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
