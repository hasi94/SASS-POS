<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

use Flexipos\Hr\Exceptions\HrRefused;
use LogicException;

/**
 * A quantity of leave days, held as a whole number of half days (T-044 plan
 * Ruling 8, AC-8, D-8).
 *
 * **No float arithmetic and no SQL `SUM` decides anything.** Every quantity
 * the core handles is an integer count of halves, so 2.5 days is 5 and a
 * half-day arithmetic error cannot happen. The edges convert: four-decimal
 * strings in and out (`"2.5000"`, the stored `DECIMAL(18,4)` scale), and a
 * request value is parsed strictly, to a multiple of half a day.
 *
 * - {@see self::parse()} reads a **submitted** value: an int, a float or a
 *   numeric string with at most four decimals, exactly a multiple of 0.5 and
 *   within the bound, else `validation` naming the field and never the value.
 * - {@see self::fromStored()} reads what the engine returned (a string on the
 *   engine, a number on the stand-in). A stored value that is not a multiple of
 *   0.5 is not something this code could have written, so it is a
 *   `LogicException`, not a refusal.
 * - {@see self::toStored()} writes the four-decimal string.
 */
final readonly class LeaveDays
{
    private function __construct(public int $halves) {}

    public static function ofHalves(int $halves): self
    {
        return new self($halves);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * A submitted quantity: a multiple of half a day, at most `$maxDays` in
     * absolute value, negative only when `$signed`.
     *
     * An int, a float, or a string of digits with an optional fraction of at
     * most four digits (and a leading minus when signed). A boolean, a string
     * with a space, an exponent or a plus sign, a fraction that is not .0 or .5,
     * and a quantity beyond the bound are refused. A float is rendered to four
     * decimals first, so binary noise below the fourth decimal cannot matter.
     *
     * @throws HrRefused validation naming `$field`
     */
    public static function parse(mixed $value, string $field, bool $signed = false, int $maxDays = LeaveLimits::ENTRY_DAYS_MAX): self
    {
        if (is_int($value)) {
            $text = (string) $value;
        } elseif (is_float($value) && is_finite($value)) {
            $text = number_format($value, LeaveLimits::STORED_SCALE, '.', '');
        } elseif (is_string($value)) {
            $text = $value;
        } else {
            throw self::invalid($field);
        }

        $pattern = $signed
            ? '/\A(-?)(0|[1-9]\d{0,5})(?:\.(\d{1,'.LeaveLimits::STORED_SCALE.'}))?\z/'
            : '/\A()(0|[1-9]\d{0,5})(?:\.(\d{1,'.LeaveLimits::STORED_SCALE.'}))?\z/';

        if (preg_match($pattern, $text, $parts) !== 1) {
            throw self::invalid($field);
        }

        $fraction = rtrim($parts[3] ?? '', '0');

        if ($fraction !== '' && $fraction !== '5') {
            throw self::invalid($field);
        }

        $halves = (int) $parts[2] * LeaveLimits::HALVES_PER_DAY + ($fraction === '5' ? 1 : 0);

        if ($halves > $maxDays * LeaveLimits::HALVES_PER_DAY) {
            throw self::invalid($field);
        }

        return new self($parts[1] === '-' ? -$halves : $halves);
    }

    /**
     * A quantity read back from the store: the engine's string (`"2.5000"`) or
     * the stand-in's number (`2.5`).
     *
     * @throws LogicException the value is not a multiple of half a day
     */
    public static function fromStored(mixed $stored): self
    {
        if (is_int($stored)) {
            return new self($stored * LeaveLimits::HALVES_PER_DAY);
        }

        if (is_float($stored) && is_finite($stored)) {
            $stored = number_format($stored, LeaveLimits::STORED_SCALE, '.', '');
        }

        if (! is_string($stored) || preg_match('/\A(-?)(\d+)(?:\.(\d+))?\z/', $stored, $parts) !== 1) {
            throw new LogicException('A stored leave quantity is not a number.');
        }

        $fraction = rtrim($parts[3] ?? '', '0');

        if ($fraction !== '' && $fraction !== '5') {
            throw new LogicException('A stored leave quantity is not a multiple of half a day.');
        }

        $halves = (int) $parts[2] * LeaveLimits::HALVES_PER_DAY + ($fraction === '5' ? 1 : 0);

        return new self($parts[1] === '-' ? -$halves : $halves);
    }

    /** The four-decimal string the store and the contract carry: `"2.5000"`, `"-0.5000"`. */
    public function toStored(): string
    {
        $magnitude = abs($this->halves);
        $whole = intdiv($magnitude, LeaveLimits::HALVES_PER_DAY);
        $fraction = $magnitude % LeaveLimits::HALVES_PER_DAY === 0 ? '0' : '5';

        return ($this->halves < 0 ? '-' : '').$whole.'.'.str_pad($fraction, LeaveLimits::STORED_SCALE, '0');
    }

    public function negate(): self
    {
        return new self(-$this->halves);
    }

    public function plus(self $other): self
    {
        return new self($this->halves + $other->halves);
    }

    public function isZero(): bool
    {
        return $this->halves === 0;
    }

    public function isNegative(): bool
    {
        return $this->halves < 0;
    }

    public function equals(self $other): bool
    {
        return $this->halves === $other->halves;
    }

    private static function invalid(string $field): HrRefused
    {
        return HrRefused::validation($field, "The {$field} must be a number of days that is a multiple of 0.5 and within the allowed range.");
    }
}
