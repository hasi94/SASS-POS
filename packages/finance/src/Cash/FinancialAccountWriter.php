<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * The only writer of `financial_accounts` (T-042 AC-77, AC-78 a, D-7, D-8).
 *
 * Three operations and no others: insert a row, update the columns that may
 * change, and soft-delete. There is no hard delete. The update takes a
 * closed list of columns: `code`, `type`, `account_id` and `branch_id` never
 * change after creation (D-7), and `live_account_key` is generated, so none
 * of them is on the list and a key outside it is a programming error
 * ({@see LogicException}), not a refusal. `deleted_at` has its own operation.
 *
 * Not final, on purpose: a test replaces `insert` to fail the row after the
 * checks that precede it.
 */
class FinancialAccountWriter
{
    /**
     * The columns an update may set, besides `updated_at`, which the writer
     * stamps itself.
     *
     * @var list<string>
     */
    public const UPDATABLE = [
        'name', 'notes', 'allow_negative', 'bank_name', 'branch_name', 'account_no', 'iban', 'swift', 'is_active',
    ];

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException a duplicate key, with no statement and no bindings
     * @throws FinancialAccountWriteFailed any other database failure, with no statement and no bindings
     */
    public function insert(array $row): void
    {
        try {
            $this->tenant->get()->table('financial_accounts')->insert($row);
        } catch (QueryException $failure) {
            throw FinancialAccountWriteFailed::from($failure, 'insert');
        }
    }

    /**
     * @param  array<string, mixed>  $columns  keys from {@see self::UPDATABLE} only
     *
     * @throws LogicException for any other key, before anything is written
     * @throws FinancialAccountWriteFailed a database failure, with no statement and no bindings
     */
    public function update(string $id, array $columns, string $now): void
    {
        $foreign = array_values(array_diff(array_keys($columns), self::UPDATABLE));

        if ($foreign !== []) {
            throw new LogicException('financial_accounts cannot be updated on: '.implode(', ', $foreign).'.');
        }

        try {
            $this->tenant->get()->table('financial_accounts')->where('id', $id)->update($columns + ['updated_at' => $now]);
        } catch (QueryException $failure) {
            throw FinancialAccountWriteFailed::from($failure, 'update');
        }
    }

    /**
     * Soft-delete: set `deleted_at` and `updated_at`. The code stays reserved
     * and the ledger account is free again (the generated key goes NULL).
     */
    public function softDelete(string $id, string $now): void
    {
        $this->tenant->get()->table('financial_accounts')->where('id', $id)->update([
            'deleted_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
