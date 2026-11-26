<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

/**
 * The validated, mutable part of a template: what a create sets and an update
 * may change (T-040 step 6).
 *
 * `variables` is normalised, so every entry carries all three of `type`,
 * `required` and `max_length`. `placeholders` lists the distinct names the
 * subject and then the body use, in first-use order; every one of them is a
 * key of `variables`.
 */
final readonly class TemplateContent
{
    /**
     * @param  array<string, array{type: string, required: bool, max_length: int}>  $variables
     * @param  list<string>  $placeholders
     */
    public function __construct(
        public ?string $subject,
        public string $body,
        public array $variables,
        public array $placeholders,
    ) {}
}
