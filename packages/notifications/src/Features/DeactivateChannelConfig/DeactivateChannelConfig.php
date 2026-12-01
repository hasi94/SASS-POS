<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeactivateChannelConfig;

/**
 * Deactivate a channel config (T-040 AC-24, AC-118).
 */
final class DeactivateChannelConfig
{
    public function __construct(
        public readonly string $configId,
        public readonly ?string $actorId = null,
    ) {}
}
