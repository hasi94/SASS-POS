<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\UpdateTemplate;

/**
 * Update a template (T-040 AC-30 to AC-35, AC-118).
 */
final class UpdateTemplate
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `TemplateInput::update`
     */
    public function __construct(
        public readonly string $templateId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
