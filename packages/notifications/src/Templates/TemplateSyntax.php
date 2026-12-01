<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Templates;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * The template language (T-040 Ruling 10, D-12, AC-33).
 *
 * **One construct: `{{name}}`**, with optional spaces inside the braces and a
 * lower-case name of 1 to 40 letters, digits and underscores. No expression,
 * filter, section, include, dotted name or raw form, and no way to write a
 * literal `{{`. A placeholder is only a placeholder when no further brace
 * touches it, so `{{{x}}}` is not `{x}` around `{{x}}`: it is refused.
 * After the placeholders are taken out, any `{{` or `}}` left is
 * `malformed_placeholder`, with its position in bytes and in characters. A
 * consequence the owner has been told: nested CSS such as `@media{a{b:c}}`
 * cannot be stored (D-55).
 *
 * Pure: no database, no container. Expressions use `\A` and `\z`, never
 * `^` and `$`.
 */
final class TemplateSyntax
{
    private const NAME = '/\A[a-z][a-z0-9_]{0,39}\z/';

    /** A placeholder that no brace touches on either side. */
    private const PLACEHOLDER = '/(?<!\{)\{\{[ ]*([a-z][a-z0-9_]{0,39})[ ]*\}\}(?!\})/';

    /**
     * Whether a string is a legal placeholder or variable name.
     */
    public static function isName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1;
    }

    /**
     * Split a template into text and placeholder tokens.
     *
     * @return list<TemplateToken>
     *
     * @throws NotificationRefused malformed_placeholder
     */
    public static function parse(string $text, ?string $field = null): array
    {
        $tokens = [];
        $cursor = 0;

        preg_match_all(self::PLACEHOLDER, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$whole, $offset] = $match[0];

            self::assertNoBraces($text, substr($text, $cursor, $offset - $cursor), $cursor, $field);

            if ($offset > $cursor) {
                $tokens[] = TemplateToken::text(substr($text, $cursor, $offset - $cursor));
            }

            $tokens[] = TemplateToken::placeholder($match[1][0]);
            $cursor = $offset + strlen($whole);
        }

        self::assertNoBraces($text, substr($text, $cursor), $cursor, $field);

        if ($cursor < strlen($text)) {
            $tokens[] = TemplateToken::text(substr($text, $cursor));
        }

        return $tokens;
    }

    /**
     * The distinct placeholder names of a token list, in first-use order.
     *
     * @param  list<TemplateToken>  $tokens
     * @return list<string>
     */
    public static function names(array $tokens): array
    {
        $names = [];

        foreach ($tokens as $token) {
            if ($token->isPlaceholder() && ! in_array($token->value, $names, true)) {
                $names[] = $token->value;
            }
        }

        return $names;
    }

    private static function assertNoBraces(string $text, string $gap, int $gapStart, ?string $field): void
    {
        if (preg_match('/\{\{|\}\}/', $gap, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return;
        }

        $byte = $gapStart + $found[0][1];
        $char = mb_strlen(substr($text, 0, $byte), 'UTF-8');

        throw NotificationRefused::because(
            NotificationRefusal::MalformedPlaceholder,
            "A double brace at character {$char} is not a {{name}} placeholder.",
            $field,
            ['byte_offset' => $byte, 'char_offset' => $char],
        );
    }
}
