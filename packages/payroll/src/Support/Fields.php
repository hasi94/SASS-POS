<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;

/**
 * The unknown-key check every body goes through (T-048 AC-71, plan Ruling 5).
 *
 * A body naming any key the operation does not define is refused
 * `unknown_field` naming **every** offending key, in key order, at the position
 * the operation's order of checks gives it. The message lists the key names and
 * never a value; a key that is not a plain identifier is named
 * `(invalid field name)` so no submitted text reaches a message.
 */
final class Fields
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $allowed
     * @param  string  $prefix  a field path prefix, for a nested element (`lines.2.`)
     *
     * @throws PayrollRefused unknown_field
     */
    public static function only(array $body, array $allowed, string $prefix = ''): void
    {
        $offending = [];

        foreach (array_keys($body) as $key) {
            $key = (string) $key;

            if (! in_array($key, $allowed, true)) {
                $offending[] = $prefix.self::nameOf($key);
            }
        }

        if ($offending === []) {
            return;
        }

        throw PayrollRefused::because(
            PayrollRefusal::UnknownField,
            'These fields are not accepted here: '.implode(', ', $offending).'.',
            $offending[0],
        );
    }

    private static function nameOf(string $key): string
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_.]{0,63}\z/', $key) === 1 ? $key : '(invalid field name)';
    }

    private function __construct() {}
}
