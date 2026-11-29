<?php

/*
 * Bank transactions: the movements of a financial account
 * (docs/database.md section 6.10, T-042 AC-46, AC-75, AC-76, plan Ruling 4).
 *
 * One row per movement, signed. A transfer is two rows and one journal entry
 * with no header table: the `transfer_out` row on the source carries
 * `-amount`, the `transfer_in` row on the destination carries `+amount`, and
 * each names the other account in `contra_financial_account_id`.
 *
 * **How the legs link.** Both rows carry the same `transfer_id` (the id the
 * caller generates) and the same `journal_entry_id`. `unique (transfer_id,
 * type)` lets a transfer id hold at most one movement of each kind; rows with a
 * NULL `transfer_id` are unconstrained, ready for the deposit and withdrawal
 * types of later tasks. From either leg the other is `WHERE transfer_id = ?
 * AND type = <the other type>`; from the entry the legs are found by its
 * `source_id`. `transfer_id` has no foreign key: there is no transfer table.
 *
 * **Additive columns, each owed to nobody.** `transfer_id` and the reversal
 * record (`reversal_entry_id`, `reversal_date`, `reversal_reason`,
 * `reversed_at`, `reversed_by`) are not in the documented shape. They are
 * created with the table, so this is still an expand step, and they are
 * generic per movement so that later movement types reuse them. A reversal
 * flips the legs to `cancelled` and writes this record; no row is ever
 * deleted, and there is no `deleted_at`.
 *
 * **Columns not built, and their owners.** `counterparty`, `currency` and
 * `exchange_rate` (no currency table), `payment_id`, `supplier_payment_id`,
 * `expense_payment_id` and `cash_movement_id` (the tasks that own those
 * documents), `reconciliation_id` and `cleared_date` (reconciliation, FP-290).
 * There is no `tenant_id`.
 *
 * `amount` is the only decimal, at the documented (18, 4).
 *
 * Every foreign key is declared inside this create step, because the table is
 * new (T-033 D-24): the two account columns onto `financial_accounts`, the two
 * entry columns onto `journal_entries`, and the two actor columns onto
 * `employees`, all RESTRICT.
 *
 * @phase expand
 */

use Flexipos\Kernel\Schema\Support\IdentifierColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_transactions', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'financial_account_id');
            $table->string('type', 30);
            $table->date('transaction_date');
            $table->decimal('amount', 18, 4);
            $table->string('reference', 100)->nullable();
            IdentifierColumn::nullable($table, 'contra_financial_account_id');
            $table->string('description', 500)->nullable();
            $table->string('status', 30);
            IdentifierColumn::nullable($table, 'journal_entry_id');
            IdentifierColumn::nullable($table, 'transfer_id');
            IdentifierColumn::nullable($table, 'reversal_entry_id');
            $table->date('reversal_date')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->dateTime('reversed_at', 3)->nullable();
            IdentifierColumn::nullable($table, 'reversed_by');
            IdentifierColumn::nullable($table, 'created_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->unique(['transfer_id', 'type']);
            $table->index(['financial_account_id', 'transaction_date']);
            $table->index('status');
            $table->index('contra_financial_account_id');

            $table->foreign('financial_account_id')->references('id')->on('financial_accounts');
            $table->foreign('contra_financial_account_id')->references('id')->on('financial_accounts');
            $table->foreign('journal_entry_id')->references('id')->on('journal_entries');
            $table->foreign('reversal_entry_id')->references('id')->on('journal_entries');
            $table->foreign('created_by')->references('id')->on('employees');
            $table->foreign('reversed_by')->references('id')->on('employees');
        });
    }
};
