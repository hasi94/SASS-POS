<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * Which keys a cash request body may carry (T-042 AC-14, AC-24, AC-44).
 *
 * `Support/Fields::only` refuses `validation`; the cash slices refuse
 * `unknown_field`, naming **every** offending key in one refusal, because
 * ignoring an unknown key lets a caller believe something was set. The first
 * offender is the refusal's `field`, and all of them are `context.fields`.
 */
final class BodyKeys
{
    private function __construct() {}

    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $allowed
     *
     * @throws FinanceRefused unknown_field
     */
    public static function only(array $body, array $allowed): void
    {
        $offending = [];

        foreach (array_keys($body) as $key) {
            if (! in_array((string) $key, $allowed, true)) {
                $offending[] = (string) $key;
            }
        }

        if ($offending !== []) {
            throw FinanceRefused::because(
                FinanceRefusal::UnknownField,
                'These fields are not accepted here: '.implode(', ', $offending).'.',
                $offending[0],
                ['fields' => $offending],
            );
        }
    }

    /**
     * The keys of a body that are among `$names`, in the body's own order.
     *
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function present(array $body, array $names): array
    {
        return array_values(array_intersect(array_map('strval', array_keys($body)), $names));
    }
}
