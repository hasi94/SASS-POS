<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;

/**
 * The financial statements' input parsers (T-049 plan Ruling 4; AC-8, AC-9,
 * AC-10, AC-15, AC-29, AC-55).
 *
 * Pure: no table, no clock, no container. Every method takes the body (or one
 * value) and either returns the validated form or throws a
 * {@see FinanceRefused} naming the field. A message and a context carry names,
 * dates, counts and codes, **never a submitted value**: a request is free text
 * and a refusal is logged (AC-55).
 *
 * Regular expressions use `\A` and `\z`, never `^` and `$`.
 */
final class StatementInput
{
    /** The earliest date a statement may ask for (D-18). */
    public const MIN_DATE = '2000-01-01';

    /** The latest date a statement may ask for (D-18). */
    public const MAX_DATE = '2099-12-31';

    /** The longest range, `from` to `to` inclusive (D-18, about ten years). */
    public const MAX_RANGE_DAYS = 3660;

    private function __construct() {}

    /**
     * Refuse any key the operation does not define (AC-8, AC-55).
     *
     * A key is caller-chosen text, so it is echoed (in the message, in
     * `field` and in `context.fields`) only when it is a plain name,
     * `\A[a-z0-9_]{1,64}\z`. Any other offender is not echoed and is counted
     * in `context.unnamed`, present only when above zero. `field` is the first
     * echoed name, or null when none is. The cash and expense slices keep
     * `Cash\BodyKeys::only()` as it is.
     *
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $allowed
     *
     * @throws FinanceRefused unknown_field
     */
    public static function keys(array $body, array $allowed): void
    {
        $named = [];
        $unnamed = 0;

        foreach (array_keys($body) as $key) {
            $name = (string) $key;

            if (in_array($name, $allowed, true)) {
                continue;
            }

            if (preg_match('/\A[a-z0-9_]{1,64}\z/', $name) === 1) {
                $named[] = $name;
            } else {
                $unnamed++;
            }
        }

        if ($named === [] && $unnamed === 0) {
            return;
        }

        $context = ['fields' => $named];

        if ($unnamed > 0) {
            $context['unnamed'] = $unnamed;
        }

        throw FinanceRefused::because(
            FinanceRefusal::UnknownField,
            $named === []
                ? 'Some fields are not accepted here.'
                : 'These fields are not accepted here: '.implode(', ', $named).($unnamed > 0 ? " and {$unnamed} more." : '.'),
            $named[0] ?? null,
            $context,
        );
    }

    /**
     * A strict `Y-m-d` between 2000-01-01 and 2099-12-31 (AC-9, D-18).
     *
     * @throws FinanceRefused invalid_date
     */
    public static function date(mixed $value, string $field): string
    {
        $date = Input::date($value, $field);

        if ($date < self::MIN_DATE || $date > self::MAX_DATE) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidDate,
                "The {$field} must be between ".self::MIN_DATE.' and '.self::MAX_DATE.'.',
                $field,
            );
        }

        return $date;
    }

    /**
     * `$from` not after `$to`, and at most 3660 days from one to the other
     * inclusive (AC-9). Both are dates already parsed by {@see self::date()}.
     *
     * @throws FinanceRefused invalid_range, range_too_large
     */
    public static function range(string $from, string $to, string $fromField, string $toField): void
    {
        if ($from > $to) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidRange,
                "The {$fromField} must not be after the {$toField}.",
                $fromField,
            );
        }

        $zone = new DateTimeZone('UTC');
        $first = new DateTimeImmutable($from.' 00:00:00', $zone);
        $last = new DateTimeImmutable($to.' 00:00:00', $zone);
        $days = (int) $first->diff($last)->days + 1;

        if ($days > self::MAX_RANGE_DAYS) {
            throw FinanceRefused::because(
                FinanceRefusal::RangeTooLarge,
                "The range from {$fromField} to {$toField} is longer than ".self::MAX_RANGE_DAYS.' days.',
                $toField,
                ['days' => $days, 'max' => self::MAX_RANGE_DAYS],
            );
        }
    }

    /**
     * The optional `branch_id`: absent is no filter; present must be a ULID,
     * folded to upper case. A present null, an empty string or a number is
     * refused, not read as "no filter" (AC-10).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused invalid_branch
     */
    public static function branch(array $body): ?string
    {
        if (! array_key_exists('branch_id', $body)) {
            return null;
        }

        try {
            return Input::id($body['branch_id'], 'branch_id');
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::InvalidBranch,
                'The branch_id is not a 26-character ULID.',
                'branch_id',
            );
        }
    }

    /**
     * The optional `include_zero`: a JSON boolean, false when absent (AC-15).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused validation
     */
    public static function includeZero(array $body): bool
    {
        return array_key_exists('include_zero', $body) ? Input::flag($body['include_zero'], 'include_zero') : false;
    }

    /**
     * The optional `page_size`: an integer from 1 to `$max`, `$default` when
     * absent. Never clamped, and a present null is refused (AC-29).
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused page_size_invalid
     */
    public static function pageSize(array $body, int $default, int $max): int
    {
        if (! array_key_exists('page_size', $body)) {
            return $default;
        }

        $size = $body['page_size'];

        if (! is_int($size) || $size < 1 || $size > $max) {
            throw FinanceRefused::because(
                FinanceRefusal::PageSizeInvalid,
                "The page size must be an integer from 1 to {$max}.",
                'page_size',
            );
        }

        return $size;
    }

    /**
     * The general ledger's keyset cursor: all of `after_entry_date`,
     * `after_number` and `after_line_no`, or none (AC-29, D-36).
     *
     * The number is 1 to 30 printable ASCII characters and is folded to upper
     * case, so the stand-in's binary comparison and the engine's collation
     * compare the same string.
     *
     * @param  array<array-key, mixed>  $body
     * @return array{date: string, number: string, line_no: int}|null
     *
     * @throws FinanceRefused cursor_invalid
     */
    public static function cursor(array $body): ?array
    {
        $names = ['after_entry_date', 'after_number', 'after_line_no'];
        $present = array_filter($names, static fn (string $name): bool => array_key_exists($name, $body));

        if ($present === []) {
            return null;
        }

        $date = $body['after_entry_date'] ?? null;
        $number = $body['after_number'] ?? null;
        $line = $body['after_line_no'] ?? null;

        try {
            if (count($present) !== 3) {
                throw FinanceRefused::validation('cursor', 'Every half of the cursor is required.');
            }

            if (! is_string($number) || preg_match('/\A[\x20-\x7E]{1,'.Limits::NUMBER.'}\z/', $number) !== 1) {
                throw FinanceRefused::validation('cursor', 'The cursor number is not valid.');
            }

            if (! is_int($line) || $line < 1 || $line > Limits::MAX_LINES) {
                throw FinanceRefused::validation('cursor', 'The cursor line is not valid.');
            }

            return ['date' => Input::date($date, 'after_entry_date'), 'number' => strtoupper($number), 'line_no' => $line];
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::CursorInvalid,
                'The cursor must carry after_entry_date, after_number and after_line_no, as returned by the previous page.',
                'cursor',
            );
        }
    }
}
