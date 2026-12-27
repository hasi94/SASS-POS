<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeleteChannelConfig;

/**
 * Delete a channel config (T-040 AC-23).
 */
final class DeleteChannelConfig
{
    public function __construct(
        public readonly string $configId,
        public readonly ?string $actorId = null,
    ) {}
}
