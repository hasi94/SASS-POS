<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

use Flexipos\Contracts\Notifications\Channel;

/**
 * A parsed create body for a template (T-040 step 6): the identity that can
 * never change (`key`, `channel`, `locale`), the starting state, and the
 * validated content.
 */
final readonly class TemplateDraft
{
    public function __construct(
        public string $key,
        public Channel $channel,
        public string $locale,
        public bool $isActive,
        public TemplateContent $content,
    ) {}
}
