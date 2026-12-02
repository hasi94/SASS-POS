<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Exceptions;

use LogicException;
use RuntimeException;

/**
 * The one exception every payroll slice and rule throws when it refuses a
 * request (T-048 plan Ruling 3; the `HrRefused` shape).
 *
 * **Not constructible without a cause**: the constructor is private and the
 * only way in is {@see self::because()} or {@see self::validation()}. `field`
 * names the offending request field path when there is one. **The message
 * names fields and never a submitted or stored value.**
 *
 * **The context fence (AC-68, Ruling 10).** `because()` throws a
 * `LogicException` when a context key is outside {@see self::CONTEXT_KEYS} or a
 * context value is anything but an int, a bool, an id-shaped string, a strict
 * date, or an array of those. A salary figure, a reason or any free text cannot
 * reach a context, because none of them has one of those shapes.
 */
final class PayrollRefused extends RuntimeException
{
    /** The only keys a context may carry. */
    public const CONTEXT_KEYS = ['holder_id', 'in_use', 'lines', 'overrides', 'assignments', 'latest_effective_from'];

    /**
     * @param  array<string, mixed>  $context
     */
    private function __construct(
        public readonly PayrollRefusal $reason,
        public readonly ?string $field,
        public readonly array $context,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function because(
        PayrollRefusal $reason,
        string $message,
        ?string $field = null,
        array $context = [],
    ): self {
        foreach ($context as $key => $value) {
            if (! in_array($key, self::CONTEXT_KEYS, true) || ! self::safe($value)) {
                throw new LogicException('A refusal context may carry only counts, flags, ids and dates under the closed set of keys.');
            }
        }

        return new self($reason, $field, $context, $message);
    }

    /**
     * A malformed or missing field (the common case, `validation`).
     */
    public static function validation(string $field, string $message): self
    {
        return new self(PayrollRefusal::Validation, $field, [], $message);
    }

    private static function safe(mixed $value): bool
    {
        if (is_int($value) || is_bool($value)) {
            return true;
        }

        if (is_string($value)) {
            return preg_match('/\A[0-9A-Z]{26}\z/', $value) === 1 || self::strictDate($value);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::safe($item)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private static function strictDate(string $value): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
