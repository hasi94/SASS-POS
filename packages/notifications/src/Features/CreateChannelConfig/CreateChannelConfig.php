<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateChannelConfig;

use SensitiveParameter;

/**
 * Create a channel config (T-040 AC-3, AC-5, AC-12 to AC-19, AC-112, AC-113).
 */
final class CreateChannelConfig
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ChannelConfigInput::create`
     */
    public function __construct(
        #[SensitiveParameter] public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
