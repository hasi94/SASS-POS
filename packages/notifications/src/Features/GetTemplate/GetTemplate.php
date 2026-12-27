<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetTemplate;

/**
 * Read one template (T-040 AC-36, AC-104).
 */
final class GetTemplate
{
    public function __construct(
        public readonly string $templateId,
        public readonly ?string $actorId = null,
    ) {}
}
