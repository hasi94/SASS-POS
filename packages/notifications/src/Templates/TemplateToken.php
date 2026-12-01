<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

/**
 * One piece of a parsed template: literal text, or the name of a placeholder
 * (T-040 Ruling 10). Pure value, no behaviour beyond telling the two apart.
 */
final readonly class TemplateToken
{
    private function __construct(
        private bool $placeholder,
        public string $value,
    ) {}

    public static function text(string $text): self
    {
        return new self(false, $text);
    }

    public static function placeholder(string $name): self
    {
        return new self(true, $name);
    }

    public function isPlaceholder(): bool
    {
        return $this->placeholder;
    }
}
