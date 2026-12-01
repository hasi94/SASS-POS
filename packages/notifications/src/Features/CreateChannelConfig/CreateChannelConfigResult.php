<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateChannelConfig;

/**
 * The id of the config a {@see CreateChannelConfigHandler} created.
 */
final readonly class CreateChannelConfigResult
{
    public function __construct(public string $configId) {}
}
