<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Rendering;

use InvalidArgumentException;

/**
 * Makes an untrusted value safe to put into a plain-text field (T-040
 * AC-42, D-34).
 *
 * Applies to an e-mail subject, every SMS, WhatsApp and push body, and an
 * in-app title and body. Nothing is HTML-escaped (`&` stays `&`): these
 * fields are not markup, and escaping would corrupt the message. Instead
 * the characters that can break out of a field are **removed**:
 *
 * - a tab becomes one space;
 * - every other control character (`\p{Cc}`, which includes CR, LF, NUL, DEL
 *   and the C1 range), so a value cannot add a header or a line;
 * - the Unicode line and paragraph separators U+2028 and U+2029;
 * - the bidirectional overrides and embeddings U+202A to U+202E, and the
 *   isolates U+2066 to U+2069, so a value cannot reorder what a reader sees;
 * - the zero-width characters and direction marks U+200B to U+200F, the Arabic
 *   letter mark U+061C and the byte-order mark U+FEFF, which are invisible and
 *   can hide or reorder text.
 */
final class PlainText
{
    private const REMOVED = '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}-\x{200F}\x{061C}\x{FEFF}]/u';

    /**
     * @throws InvalidArgumentException when the value is not valid UTF-8
     */
    public static function clean(string $value): string
    {
        $cleaned = preg_replace(self::REMOVED, '', str_replace("\t", ' ', $value));

        if ($cleaned === null) {
            throw new InvalidArgumentException('The value is not valid UTF-8.');
        }

        return $cleaned;
    }
}
