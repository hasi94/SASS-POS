<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateTemplate;

/**
 * Create a template (T-040 AC-26 to AC-34, AC-118).
 */
final class CreateTemplate
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `TemplateInput::create`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
