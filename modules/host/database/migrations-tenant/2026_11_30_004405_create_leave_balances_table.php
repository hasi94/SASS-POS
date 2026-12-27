<?php

/*
 * Leave balances (docs/database.md section 6.12, T-044 AC-1, AC-20, AC-25,
 * D-3, D-6, D-7, D-8).
 *
 * **A derived summary, not a number anyone edits.** One row per employee,
 * leave type and year, rewritten from that triple's ledger entries in the same
 * transaction as every entry, never accepted as input and never the input of a
 * decision. `available` is `entitled + adjusted - taken - pending` and goes
 * below zero only for a type that allows it. Every figure is DECIMAL(18,4).
 *
 * The unique key over the triple also serves the balance read.
 *
 * **Not built (D-3):** `carried_forward`, `accrued` and `last_accrued_at`.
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
        Schema::create('leave_balances', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'leave_type_id');
            $table->smallInteger('period_year');
            $table->decimal('entitled', 18, 4);
            $table->decimal('adjusted', 18, 4);
            $table->decimal('taken', 18, 4);
            $table->decimal('pending', 18, 4);
            $table->decimal('available', 18, 4);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->unique(['employee_id', 'leave_type_id', 'period_year']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('leave_type_id')->references('id')->on('leave_types');
        });
    }
};
