<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeactivateTemplate;

/**
 * Deactivate a template (T-040 AC-36, AC-118).
 */
final class DeactivateTemplate
{
    public function __construct(
        public readonly string $templateId,
        public readonly ?string $actorId = null,
    ) {}
}
