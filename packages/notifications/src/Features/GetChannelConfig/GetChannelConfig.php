<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetChannelConfig;

/**
 * Read one channel config (T-040 AC-20, AC-104).
 */
final class GetChannelConfig
{
    public function __construct(
        public readonly string $configId,
        public readonly ?string $actorId = null,
    ) {}
}
