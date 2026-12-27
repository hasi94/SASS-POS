<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * What may be shown of a financial account's bank details, and what may be
 * written to an audit row (T-042 AC-32, AC-73, D-14, Ruling 11).
 *
 * `account_no` and `iban` are returned masked (all but the last four
 * characters replaced by `*`) to a caller holding only `finance.cash.view`,
 * and in full to one that also holds `finance.cash.manage`. `account_no`,
 * `iban` and `swift` are **never** written to an audit row, a log line or an
 * error message: {@see self::forAudit()} is the only way a financial account
 * row reaches an audit `after` document, and it drops their values and names
 * the ones that were set.
 */
final class BankDetails
{
    /**
     * The three columns whose values never reach an audit row.
     *
     * @var list<string>
     */
    public const SECRET = ['account_no', 'iban', 'swift'];

    /**
     * The two columns a caller without `finance.cash.manage` sees masked.
     *
     * @var list<string>
     */
    public const MASKED = ['account_no', 'iban'];

    private function __construct() {}

    /**
     * All but the last four characters replaced by `*`; a value of four or
     * fewer characters is masked in full. The length is kept, counted in
     * characters, and null stays null.
     */
    public static function mask(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $length = mb_strlen($value);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4).mb_substr($value, -4);
    }

    /**
     * A financial account row as an audit document: the three secret values
     * are dropped and their names, for those that were set, are listed under
     * `bank_details_set` in the fixed order of {@see self::SECRET}.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function forAudit(array $row): array
    {
        $set = [];

        foreach (self::SECRET as $column) {
            if (($row[$column] ?? null) !== null) {
                $set[] = $column;
            }

            unset($row[$column]);
        }

        $row['bank_details_set'] = $set;

        return $row;
    }
}
