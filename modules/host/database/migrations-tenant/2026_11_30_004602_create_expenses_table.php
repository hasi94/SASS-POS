<?php

/*
 * Expenses (docs/database.md section 6.11, T-046 AC-11 to AC-31, AC-57,
 * AC-58, AC-67, plan Ruling 2 and Q-6).
 *
 * An expense is one line: one category, one branch, one date, one amount (the
 * whole cost) and a description. It is recorded as `submitted`, approved or
 * rejected once by someone other than its recorder, cancelled before payment,
 * paid in full from a financial account and, if the payment is mistaken,
 * `reversed`. It is never edited and never deleted. Nothing is posted until it
 * is paid, so there is no journal column here: the entry belongs to the
 * payment.
 *
 * **Documented columns built, with the readings this task gives them.**
 * `id` (the caller's `expense_id`), `category_id`, `branch_id`,
 * `expense_date`, `description`, `amount`, `status`, `approved_at` and
 * `rejected_reason` are used as documented. The recorder is the documented
 * `created_by` and the recording time is `created_at`; the paying time is the
 * documented `posted_at`, because an expense reaches the ledger when it is
 * paid (D-8).
 *
 * **Additive columns, each owed to nobody.** `reference`, `approved_by`,
 * `rejected_by`, `rejected_at`, `cancelled_by`, `cancelled_at` and
 * `cancel_reason`: the status trail of AC-57 is stored, not derived from the
 * audit trail (AC-58). The status value `reversed` is additive; the
 * documented `draft`, `pending_approval`, `posted` and `partially_paid` are
 * not used.
 *
 * **Documented columns not built, and their owners.** `number` (D-22),
 * `location_id`, `employee_id` (reimbursement), `supplier_id` and
 * `ap_document_id` (accounts payable, FP-265), `currency` and `exchange_rate`,
 * `tax_group_id`, `tax_amount` and `total` (FP-267), `is_billable` and
 * `customer_id`, `workflow_instance_id` (FP-359), `notes`, `custom_fields`,
 * `submitted_at` (it would equal `created_at`: there is no draft) and
 * `updated_by` (no edit exists). There is no `tenant_id` and no balance
 * column.
 *
 * **Keys.** The documented `index (expense_date)`, `index (category_id,
 * expense_date)` and `index (status)` serve the list; `index (branch_id,
 * expense_date)` serves its branch filter and `index (created_by)` its
 * recorder filter. The count of expenses naming a category rides on
 * `(category_id, expense_date)`.
 *
 * `amount` is the only decimal, at the documented (18, 4).
 *
 * Every foreign key is declared inside this create step, because the table is
 * new (T-033 D-24): the category, the branch and the five actor columns,
 * all RESTRICT.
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
        Schema::create('expenses', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'category_id');
            IdentifierColumn::required($table, 'branch_id');
            $table->date('expense_date');
            $table->decimal('amount', 18, 4);
            $table->string('reference', 100)->nullable();
            $table->string('description', 500);
            $table->string('status', 30);
            IdentifierColumn::required($table, 'created_by');
            IdentifierColumn::nullable($table, 'approved_by');
            $table->dateTime('approved_at', 3)->nullable();
            IdentifierColumn::nullable($table, 'rejected_by');
            $table->dateTime('rejected_at', 3)->nullable();
            $table->string('rejected_reason', 500)->nullable();
            IdentifierColumn::nullable($table, 'cancelled_by');
            $table->dateTime('cancelled_at', 3)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->dateTime('posted_at', 3)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->index('expense_date');
            $table->index(['category_id', 'expense_date']);
            $table->index('status');
            $table->index(['branch_id', 'expense_date']);
            $table->index('created_by');

            $table->foreign('category_id')->references('id')->on('expense_categories');
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreign('created_by')->references('id')->on('employees');
            $table->foreign('approved_by')->references('id')->on('employees');
            $table->foreign('rejected_by')->references('id')->on('employees');
            $table->foreign('cancelled_by')->references('id')->on('employees');
        });
    }
};
