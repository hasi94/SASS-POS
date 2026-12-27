<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Rendering;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * What a variable's value may be (T-040 plan step 7, Ruling 10; AC-39,
 * AC-40, AC-43).
 *
 * Pure: no database, no container. A value arrives as decoded JSON and is
 * judged against the type its template declared. **Arrays, objects, null and
 * booleans are refused for every type**, and a float is refused as a number,
 * so money and quantities stay exact. A value that passes comes back as the
 * text that will be substituted, untouched: nothing is trimmed here.
 */
final class VariableRules
{
    /** The most a number may carry: 18 digits, so it is exact in a 64-bit integer. */
    private const NUMBER_STRING = '/\A-?\d{1,18}(\.\d{1,4})?\z/';

    private const NUMBER_INT_MAX = 999999999999999999;

    private const DATE = '/\A(\d{4})-(\d{2})-(\d{2})\z/';

    /** The longest a URL may be, whatever its declared max_length (AC-40). */
    public const URL_MAX = 500;

    /**
     * The text a value renders as, or null when it is not a valid value of
     * the type.
     */
    public static function accept(VariableType $type, int $maxLength, mixed $value): ?string
    {
        return match ($type) {
            VariableType::String => self::string($value, $maxLength),
            VariableType::Number => self::number($value),
            VariableType::Date => self::date($value),
            VariableType::Url => self::url($value, min($maxLength, self::URL_MAX)),
        };
    }

    /**
     * Check every supplied value against the declarations and return the
     * accepted ones as text.
     *
     * Every failing variable is named at once (AC-39): the refusal's context
     * carries `missing`, `unknown` and `invalid`, each a list of names, and
     * its reason is the first kind that has any, in that order. No submitted
     * value appears in the message or the context.
     *
     * @param  array<string, array{type: string, required: bool, max_length: int}>  $declared
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     *
     * @throws NotificationRefused missing_variable, unknown_variable or invalid_variable
     */
    public static function validate(array $declared, array $values): array
    {
        $missing = [];
        $unknown = [];
        $invalid = [];
        $accepted = [];

        foreach ($declared as $name => $declaration) {
            if ($declaration['required'] && ! array_key_exists($name, $values)) {
                $missing[] = $name;
            }
        }

        foreach ($values as $name => $value) {
            $name = (string) $name;

            if (! array_key_exists($name, $declared)) {
                $unknown[] = $name;

                continue;
            }

            $declaration = $declared[$name];
            $type = VariableType::tryFrom($declaration['type']);
            $text = $type === null ? null : self::accept($type, $declaration['max_length'], $value);

            if ($text === null) {
                $invalid[] = $name;

                continue;
            }

            $accepted[$name] = $text;
        }

        if ($missing === [] && $unknown === [] && $invalid === []) {
            return $accepted;
        }

        $reason = match (true) {
            $missing !== [] => NotificationRefusal::MissingVariable,
            $unknown !== [] => NotificationRefusal::UnknownVariable,
            default => NotificationRefusal::InvalidVariable,
        };

        throw NotificationRefused::because(
            $reason,
            'The variables do not match the template: '
                .count($missing).' missing, '.count($unknown).' unknown, '.count($invalid).' invalid.',
            'variables',
            ['missing' => $missing, 'unknown' => $unknown, 'invalid' => $invalid],
        );
    }

    private static function string(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value) || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
            return null;
        }

        return mb_strlen($value) <= $maxLength ? $value : null;
    }

    private static function number(mixed $value): ?string
    {
        if (is_int($value)) {
            return abs($value) <= self::NUMBER_INT_MAX ? (string) $value : null;
        }

        return is_string($value) && preg_match(self::NUMBER_STRING, $value) === 1 ? $value : null;
    }

    private static function date(mixed $value): ?string
    {
        if (is_string($value)
            && preg_match(self::DATE, $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return $value;
        }

        return null;
    }

    private static function url(mixed $value, int $max): ?string
    {
        if (! is_string($value) || preg_match('//u', $value) !== 1 || mb_strlen($value) > $max) {
            return null;
        }

        if (! str_starts_with($value, 'https://') || preg_match('/[\s\p{Z}\p{Cc}]/u', $value) === 1) {
            return null;
        }

        $authority = preg_split('/[\/?#]/', substr($value, strlen('https://')), 2)[0];

        if ($authority === '' || str_contains($authority, '@')) {
            return null;
        }

        return $value;
    }
}
