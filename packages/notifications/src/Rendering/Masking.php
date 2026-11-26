<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Rendering;

/**
 * Masks an address for a log line or a read without content permission
 * (T-040 AC-8, AC-92).
 *
 * An e-mail address shows its first character, three stars and its domain;
 * anything else is read as a phone number and shows three stars and its last
 * two digits. Control characters are dropped first, so a CR or LF can never
 * reach a log line through a mask. Null stays null, because "no address" is
 * itself information a reader needs. The middle of an address never survives.
 */
final class Masking
{
    public static function address(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }

        // The byte pass takes C0 and DEL whatever the encoding; the Unicode pass takes C1 too.
        $address = preg_replace('/[\x00-\x1F\x7F]/', '', $address) ?? '';
        $address = preg_replace('/\p{Cc}/u', '', $address) ?? $address;

        $at = strrpos($address, '@');

        if ($at !== false) {
            return mb_substr(substr($address, 0, $at), 0, 1).'***'.substr($address, $at);
        }

        $digits = preg_replace('/\D/', '', $address) ?? '';

        return strlen($digits) >= 2 ? '***'.substr($digits, -2) : '***';
    }
}
