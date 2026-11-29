<?php

/*
 * Financial accounts: tills, petty cash boxes and bank accounts
 * (docs/database.md section 6.10, T-042 AC-5 to AC-12, AC-75, AC-76).
 *
 * A financial account is a business-facing handle on one ledger account. It
 * owns a code, a name, a type, an optional branch scope, the bank details of a
 * bank account and two flags. Its money is never held here: the balance is the
 * journal's, read by an aggregate over `journal_lines` (D-3).
 *
 * **`live_account_key` is the one-live-holder-per-ledger-account backstop.**
 * It is the T-032 marker shape (`accounts.control_marker`) and the T-028 one
 * (`employee_branches.default_employee_id`): a stored generated column that
 * holds `account_id` for a LIVE row and NULL for a soft-deleted one, with a
 * plain unique index. NULLs being distinct in a unique index is what lets a
 * soft-deleted holder coexist with its live successor (AC-10). `deleted_at`
 * is declared before the marker because the expression reads it, and the
 * `deleted_at IS NULL` test inside the expression is the whole point: without
 * it a soft-deleted holder would block the ledger account for good.
 *
 * **`code` is unique across live and soft-deleted rows**: a soft-deleted
 * account keeps its code reserved (AC-6). The stored form is upper-case ASCII
 * by construction, so the engine's case-insensitive collation can only agree
 * with the application, never disagree.
 *
 * **Columns not built, and why.** `current_balance` and `opening_balance`
 * would be a second source of truth beside the ledger (D-3). `currency` waits
 * for the currency table: the company has one currency (D-2).
 * `last_reconciled_at` and `last_statement_balance` belong to reconciliation
 * (FP-290, D-27). There is no `tenant_id`: the database is the boundary.
 * `branch_name` carries the request field `bank_branch_name` (D-2).
 *
 * Every foreign key is declared inside this create step, because the table is
 * new (T-033 D-24): `account_id` onto `accounts`, `branch_id` onto `branches`,
 * `created_by` onto `employees`, all RESTRICT. A financial account is never
 * hard-deleted.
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
        Schema::create('financial_accounts', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('type', 30);
            IdentifierColumn::required($table, 'account_id');
            IdentifierColumn::nullable($table, 'branch_id');
            $table->string('bank_name', 100)->nullable();
            $table->string('branch_name', 100)->nullable();
            $table->string('account_no', 50)->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('swift', 11)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('allow_negative')->default(false);
            $table->string('notes', 500)->nullable();
            IdentifierColumn::nullable($table, 'created_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();
            IdentifierColumn::nullable($table, 'live_account_key')
                ->storedAs('CASE WHEN deleted_at IS NULL THEN account_id END');

            $table->unique('code');
            $table->unique('live_account_key');

            $table->foreign('account_id')->references('id')->on('accounts');
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreign('created_by')->references('id')->on('employees');
        });
    }
};
