<?php

/*
 * Expense payments (docs/database.md section 6.11, T-046 AC-32 to AC-53,
 * AC-67, plan Ruling 2 and Q-6).
 *
 * One row is the whole payment of one expense: the expense, the financial
 * account it was paid from, the payment date, the amount, the journal entry
 * the payment posted and the account movement it wrote. An expense has at most
 * one payment row, ever (D-9): after a reversal the expense is final.
 *
 * **Documented columns built.** `id` (the caller's `expense_payment_id`, also
 * the entry's `source_id`), `expense_id`, `financial_account_id`,
 * `payment_date`, `amount`, `reference`, `status`, `bank_transaction_id`
 * (nullable as documented, with a unique key) and `journal_entry_id`. The
 * payer is the documented `created_by`.
 *
 * **Additive columns, each owed to nobody.** The reversal record, written when
 * the payment is reversed and never before: `reversal_entry_id`,
 * `reversal_date`, `reversal_reason`, `reversed_at` and `reversed_by`. They
 * are created with the table, so this is still an expand step. The status
 * values are `paid` and `cancelled`; the documented `pending` and `bounced`
 * are not used.
 *
 * **Documented columns not built.** `method` (the method is the kind of the
 * financial account), `notes` and `updated_by` (no edit exists). There is no
 * `tenant_id` and no balance column. The `expense_payment_id` column the
 * documentation puts on the movement table is not built: this table's
 * `bank_transaction_id` is the link, and the movement table gains no column.
 *
 * **Keys.** `unique (expense_id)` keeps an expense to one payment row, ever,
 * and is the backstop of a race between two payment ids. `unique
 * (bank_transaction_id)` keeps a payment to one movement; NULLs are distinct,
 * so rows with no movement coexist. `index (financial_account_id)` serves the
 * lookups of an account's payments.
 *
 * `amount` is the only decimal, at the documented (18, 4).
 *
 * Every foreign key is declared inside this create step, because the table is
 * new (T-033 D-24): the expense, the financial account, the movement, the two
 * entry columns and the two actor columns, all RESTRICT.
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
        Schema::create('expense_payments', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'expense_id');
            IdentifierColumn::required($table, 'financial_account_id');
            $table->date('payment_date');
            $table->decimal('amount', 18, 4);
            $table->string('reference', 100)->nullable();
            $table->string('status', 30);
            IdentifierColumn::nullable($table, 'bank_transaction_id');
            IdentifierColumn::nullable($table, 'journal_entry_id');
            IdentifierColumn::nullable($table, 'created_by');
            IdentifierColumn::nullable($table, 'reversal_entry_id');
            $table->date('reversal_date')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->dateTime('reversed_at', 3)->nullable();
            IdentifierColumn::nullable($table, 'reversed_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->unique('expense_id');
            $table->unique('bank_transaction_id');
            $table->index('financial_account_id');

            $table->foreign('expense_id')->references('id')->on('expenses');
            $table->foreign('financial_account_id')->references('id')->on('financial_accounts');
            $table->foreign('bank_transaction_id')->references('id')->on('bank_transactions');
            $table->foreign('journal_entry_id')->references('id')->on('journal_entries');
            $table->foreign('reversal_entry_id')->references('id')->on('journal_entries');
            $table->foreign('created_by')->references('id')->on('employees');
            $table->foreign('reversed_by')->references('id')->on('employees');
        });
    }
};
