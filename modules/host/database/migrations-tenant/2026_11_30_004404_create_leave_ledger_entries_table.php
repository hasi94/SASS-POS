<?php

/*
 * The append-only leave ledger (docs/database.md section 6.12, T-044 AC-1,
 * AC-4, AC-5, AC-20, D-6, D-7, D-41).
 *
 * Every balance figure is derived from these rows: `days` is signed (positive
 * raises `available`, negative lowers it) and `kind` is one of `entitlement`,
 * `adjustment`, `hold`, `release`, `take` and `restore`. No operation updates
 * or deletes a row.
 *
 * **Two keys, one each way a ledger must stay singular.**
 * `(request_id, kind)` is unique: a request has at most one entry of each
 * kind. `request_id` is null for an entitlement and an adjustment, and both
 * engines admit any number of nulls under a unique key, so adjustments are
 * unconstrained, as they must be.
 *
 * "One entitlement per employee, type and year" needs a key too, and neither
 * MySQL nor MariaDB has a partial unique index. `entitlement_marker` is the
 * employee id on an `entitlement` entry and NULL on every other kind (stored
 * generated), under a unique key with the type and the year: the pattern of
 * `employee_branches.default_employee_id`. NULL here means "no constraint
 * applies to this row", the one case a nullable unique key is correct for. No
 * operation names the marker in an insert or an update. Like that column it is
 * declared through `IdentifierColumn::nullable()`, so its type, charset and
 * collation come from the one helper.
 *
 * Indexes follow the plan's reads: the figures of one triple and the ledger
 * list's order. Every key is RESTRICT, the engine default.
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
        Schema::create('leave_ledger_entries', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'leave_type_id');
            $table->smallInteger('period_year');
            $table->string('kind', 30);
            $table->decimal('days', 18, 4);
            IdentifierColumn::nullable($table, 'request_id');
            $table->string('note', 500)->nullable();
            IdentifierColumn::required($table, 'created_by');
            $table->dateTime('created_at', 3);
            IdentifierColumn::nullable($table, 'entitlement_marker')
                ->storedAs("CASE WHEN kind = 'entitlement' THEN employee_id END");

            $table->index(['employee_id', 'leave_type_id', 'period_year']);
            $table->index(['employee_id', 'created_at']);
            $table->unique(['request_id', 'kind']);
            $table->unique(['entitlement_marker', 'leave_type_id', 'period_year']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('leave_type_id')->references('id')->on('leave_types');
            $table->foreign('request_id')->references('id')->on('leave_requests');
            $table->foreign('created_by')->references('id')->on('employees');
        });
    }
};
