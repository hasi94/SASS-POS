<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * An update request after every pure check (T-042 AC-24, Q-4).
 *
 * `values` holds exactly the fields the body named, keyed by **request** field
 * name and in the body's order; a bank detail named with a null or blank value
 * is `null` (it clears the detail). {@see self::columns()} is the same map
 * keyed by stored column, which is what the writer's allow-list is written in
 * (the request field `bank_branch_name` is the column `branch_name`, D-2).
 */
final readonly class FinancialAccountChanges
{
    /** The request field to the stored column, for the one field whose names differ. */
    private const COLUMN = ['bank_branch_name' => 'branch_name'];

    /**
     * @param  array<string, string|bool|null>  $values
     */
    public function __construct(public array $values) {}

    /**
     * The same values keyed by stored column.
     *
     * @return array<string, string|bool|null>
     */
    public function columns(): array
    {
        $columns = [];

        foreach ($this->values as $field => $value) {
            $columns[self::column($field)] = $value;
        }

        return $columns;
    }

    /**
     * The stored column of one request field.
     */
    public static function column(string $field): string
    {
        return self::COLUMN[$field] ?? $field;
    }

    /**
     * Whether the body named any bank detail field at all.
     */
    public function touchesBankDetails(): bool
    {
        return array_intersect(array_keys($this->values), FinancialAccountInput::BANK_FIELDS) !== [];
    }

    /**
     * Whether the body gives any bank detail a value (a non-null one): what
     * a cash drawer or petty cash account refuses (AC-12).
     */
    public function setsBankDetails(): bool
    {
        foreach (FinancialAccountInput::BANK_FIELDS as $field) {
            if (($this->values[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }
}
