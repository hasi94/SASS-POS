<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Raw expense category, expense and expense payment rows (T-046 plan "Files
 * to change", the {@see CashSeed} shape): the fixtures the handlers cannot
 * build themselves, a payment with no movement, a movement of the wrong
 * shape, a `reconciled` movement, a category already soft-deleted.
 *
 * Direct inserts only, and only in tests. {@see self::clear()} deletes the
 * three expense tables first (a payment keys onto the expense, the movement
 * and the entry, an expense onto its category), then everything
 * {@see CashSeed::clear()} deletes.
 */
final class ExpenseSeed
{
    public static function connection(): Connection
    {
        return FinanceSeed::connection();
    }

    /**
     * Delete every payment, expense and category, then everything
     * {@see CashSeed::clear()} deletes.
     */
    public static function clear(): void
    {
        $connection = self::connection();

        $connection->table('expense_payments')->delete();
        $connection->table('expenses')->delete();
        $connection->table('expense_categories')->delete();

        CashSeed::clear();
    }

    /**
     * One category row, written raw. The code defaults to a fresh upper-case
     * one so two calls never collide.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function category(string $expenseAccountId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('expense_categories')->insert(array_merge([
            'id' => $id,
            'code' => 'CAT-'.substr($id, -8),
            'name' => 'Category '.substr($id, -8),
            'account_id' => $expenseAccountId,
            'is_active' => true,
            'created_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One expense row, written raw. `$recorder` is the employee who recorded
     * it (`created_by`, required).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function expense(string $categoryId, string $branchId, string $recorder, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('expenses')->insert(array_merge([
            'id' => $id,
            'category_id' => $categoryId,
            'branch_id' => $branchId,
            'expense_date' => '2026-03-10',
            'amount' => '25.0000',
            'reference' => null,
            'description' => 'Expense '.substr($id, -8),
            'status' => 'submitted',
            'created_by' => $recorder,
            'approved_by' => null,
            'approved_at' => null,
            'rejected_by' => null,
            'rejected_at' => null,
            'rejected_reason' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'posted_at' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One payment row, written raw.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function payment(string $expenseId, string $financialAccountId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('expense_payments')->insert(array_merge([
            'id' => $id,
            'expense_id' => $expenseId,
            'financial_account_id' => $financialAccountId,
            'payment_date' => '2026-03-15',
            'amount' => '25.0000',
            'reference' => null,
            'status' => 'paid',
            'bank_transaction_id' => null,
            'journal_entry_id' => null,
            'created_by' => null,
            'reversal_entry_id' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One expense payment's movement and entry, both written raw, the way the
     * pay handler writes them: line 1 debits the expense account, line 2
     * credits the financial account's ledger account, and the movement is of
     * type `expense_payment` with the signed amount. The entry sits under
     * `(expense_payment, <payment id>, payment)`. Returns the movement id and
     * its entry id. It does not write the payment row.
     *
     * @param  array<string, mixed>  $movement  columns of the movement row
     * @return array{id: string, entry: string}
     */
    public static function paymentMovement(
        string $periodId,
        string $paymentId,
        string $financialAccountId,
        string $expenseAccountId,
        string $amount = '25.0000',
        string $date = '2026-03-15',
        array $movement = [],
    ): array {
        $id = strtoupper((string) ($movement['id'] ?? Str::ulid()));
        $ledger = (string) self::connection()->table('financial_accounts')->where('id', $financialAccountId)->value('account_id');

        $entry = CashSeed::entry(
            $periodId,
            $date,
            [[$expenseAccountId, $amount, '0.0000'], [$ledger, '0.0000', $amount]],
            'posted',
            ['source_type' => 'expense_payment', 'source_id' => $paymentId, 'source_purpose' => 'payment'],
        );

        CashSeed::leg($financialAccountId, array_merge([
            'id' => $id,
            'type' => 'expense_payment',
            'amount' => '-'.$amount,
            'transaction_date' => $date,
            'journal_entry_id' => $entry,
        ], $movement));

        return ['id' => $id, 'entry' => $entry];
    }

    /**
     * One paid expense whole, written raw and consistent: a category on the
     * expense account, the expense (`paid`), the movement and its two-line entry
     * ({@see self::paymentMovement()}) and the payment row that names the three.
     * The ids are fresh and upper case unless an override names them. A test that
     * needs one part wrong overrides it (`payment`, `expense`, `movement`).
     *
     * @param  array{expense?: array<string, mixed>, payment?: array<string, mixed>, movement?: array<string, mixed>, amount?: string, date?: string}  $over
     * @return array{category: string, expense: string, payment: string, movement: string, entry: string}
     */
    public static function paid(
        string $periodId,
        string $financialAccountId,
        string $expenseAccountId,
        string $branchId,
        string $recorder,
        array $over = [],
    ): array {
        $amount = $over['amount'] ?? '25.0000';
        $date = $over['date'] ?? '2026-03-15';
        $paymentId = strtoupper((string) ($over['payment']['id'] ?? Str::ulid()));

        $category = self::category($expenseAccountId);
        $expense = self::expense($category, $branchId, $recorder, array_merge([
            'amount' => $amount, 'status' => 'paid', 'approved_by' => $recorder, 'approved_at' => FinanceSeed::NOW, 'posted_at' => FinanceSeed::NOW,
        ], $over['expense'] ?? []));
        $movement = self::paymentMovement($periodId, $paymentId, $financialAccountId, $expenseAccountId, $amount, $date, $over['movement'] ?? []);
        $payment = self::payment($expense, $financialAccountId, array_merge([
            'id' => $paymentId, 'payment_date' => $date, 'amount' => $amount, 'bank_transaction_id' => $movement['id'], 'journal_entry_id' => $movement['entry'],
        ], $over['payment'] ?? []));

        return ['category' => $category, 'expense' => $expense, 'payment' => $payment, 'movement' => $movement['id'], 'entry' => $movement['entry']];
    }

    /**
     * The row of one of the three tables as stored, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function row(string $table, string $id): ?array
    {
        $row = self::connection()->table($table)->where('id', $id)->first();

        return $row === null ? null : (array) $row;
    }
}
