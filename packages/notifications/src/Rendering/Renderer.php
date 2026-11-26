<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Rendering;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Templates\TemplateInput;
use Flexipos\Notifications\Templates\TemplateToken;
use InvalidArgumentException;

/**
 * Renders a parsed template field with its values (T-040 plan Ruling 10;
 * AC-41 to AC-46, AC-48).
 *
 * **One pass over the template's own tokens.** A value is inserted as given
 * and never looked at again, so a value that reads `{{other}}` is emitted
 * literally and one variable can never reveal another (AC-44). Template text
 * is trusted content written by a holder of the template permission and is
 * emitted untouched (AC-45, D-12); only values are untrusted.
 *
 * - An **e-mail body** value is HTML-escaped, once: `&`, `<`, `>`, `"` and
 *   `'` become entities (AC-41).
 * - Every **other** field, the e-mail subject included, takes
 *   {@see PlainText::clean()}: no escaping, but nothing that can break out of
 *   the line (AC-42).
 *
 * No locale, no clock and no randomness: the same input renders to the same
 * bytes (AC-46). A rendered field over its limit is refused, never
 * truncated (AC-48).
 */
final class Renderer
{
    public const SUBJECT = 'subject';

    public const BODY = 'body';

    /**
     * @param  list<TemplateToken>  $tokens
     * @param  array<string, string>  $values  variable name to the text to insert; an absent
     *                                         optional variable renders as nothing
     * @param  string  $field  {@see self::SUBJECT} or {@see self::BODY}
     *
     * @throws NotificationRefused rendered_too_long
     * @throws InvalidArgumentException on any other field name
     */
    public static function render(array $tokens, array $values, Channel $channel, string $field): string
    {
        if ($field !== self::SUBJECT && $field !== self::BODY) {
            throw new InvalidArgumentException("Unknown field [{$field}]; expected subject or body.");
        }

        $escape = $channel === Channel::Email && $field === self::BODY;
        $out = '';

        foreach ($tokens as $token) {
            if (! $token->isPlaceholder()) {
                $out .= $token->value;

                continue;
            }

            $value = $values[$token->value] ?? '';
            $out .= $escape
                ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                : PlainText::clean($value);
        }

        $limit = self::limit($channel, $field);
        $length = mb_strlen($out);

        if ($length > $limit) {
            throw NotificationRefused::because(
                NotificationRefusal::RenderedTooLong,
                "The rendered {$field} is {$length} characters; the limit is {$limit}.",
                $field,
                ['length' => $length, 'limit' => $limit],
            );
        }

        return $out;
    }

    /**
     * What a rendered field may hold: the subject width, or the body limit
     * of the channel (AC-31).
     */
    private static function limit(Channel $channel, string $field): int
    {
        if ($field === self::SUBJECT) {
            return Limits::SUBJECT;
        }

        return in_array($channel, [Channel::Sms, Channel::Whatsapp], true)
            ? TemplateInput::SHORT_BODY_MAX
            : TemplateInput::BODY_MAX;
    }
}
