<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ActivateChannelConfig;

/**
 * Activate a channel config (T-040 AC-17, AC-118).
 */
final class ActivateChannelConfig
{
    public function __construct(
        public readonly string $configId,
        public readonly ?string $actorId = null,
    ) {}
}
