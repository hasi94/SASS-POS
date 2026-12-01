<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ActivateTemplate;

/**
 * Activate a template (T-040 AC-36, AC-118).
 */
final class ActivateTemplate
{
    public function __construct(
        public readonly string $templateId,
        public readonly ?string $actorId = null,
    ) {}
}
