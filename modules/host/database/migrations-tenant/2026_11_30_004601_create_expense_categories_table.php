<?php

/*
 * Expense categories (docs/database.md section 6.11, T-046 AC-1 to AC-10,
 * AC-67, plan Ruling 2).
 *
 * A category is a flat record: a code, a name and the one expense ledger
 * account an expense of the category is booked to when it is paid. It is
 * active or inactive and soft-deletable; it is never hard-deleted.
 *
 * **Documented columns built:** `id`, `code`, `name`, `account_id`,
 * `is_active`, `created_by`, `created_at`, `updated_at` and `deleted_at`.
 *
 * **Additive columns:** none.
 *
 * **Documented columns not built, and their owners.** `parent_id` (a category
 * hierarchy), `tax_group_id` (FP-267), `requires_receipt` (attachments, which
 * wait for a file store), `requires_approval`, `approval_threshold` and
 * `workflow_definition_id` (the workflow engine, FP-359 and FP-361),
 * `budget_monthly` (budgets, FP-268) and `sort_order`. Each owning task adds
 * its column as an expand step. There is no `tenant_id`: the database is the
 * boundary.
 *
 * **Keys.** `unique (code)` spans soft-deleted rows, so a deleted category
 * keeps its code reserved; the stored form is upper-case ASCII by
 * construction, so the engine's collation can only agree with the application.
 * `index (account_id)` serves the account-referrer counts the chart's guards
 * make, so that a count never scans the table.
 *
 * Every foreign key is declared inside this create step, because the table is
 * new (T-033 D-24): `account_id` onto `accounts` and `created_by` onto
 * `employees`, both RESTRICT.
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
        Schema::create('expense_categories', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            IdentifierColumn::required($table, 'account_id');
            $table->boolean('is_active')->default(true);
            IdentifierColumn::nullable($table, 'created_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();

            $table->unique('code');
            $table->index('account_id');

            $table->foreign('account_id')->references('id')->on('accounts');
            $table->foreign('created_by')->references('id')->on('employees');
        });
    }
};
