<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateTemplate;

/**
 * The id of the template a {@see CreateTemplateHandler} created.
 */
final readonly class CreateTemplateResult
{
    public function __construct(public string $templateId) {}
}
