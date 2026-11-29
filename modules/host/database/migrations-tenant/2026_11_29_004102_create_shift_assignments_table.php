<?php

/*
 * Shift assignments (docs/database.md section 6.12, T-041 AC-1, AC-21 to
 * AC-26, D-25).
 *
 * A roster is a set of assignments, not a table of days: one employee, one
 * shift, a date range (open-ended when `effective_to` is null) and the ISO
 * weekdays it applies to (Monday is 1). `weekdays` is a non-empty list of
 * unique integers 1 to 7; the application enforces that shape and the
 * overlap rule, and the column carries the JSON validity check every JSON
 * column in the tree carries (a no-op on the stand-in).
 *
 * The keys onto `employees`, `shifts` and `branches` are RESTRICT, the engine
 * default: nothing a roster names is ever hard-deleted from under it.
 *
 * @phase expand
 */

use Flexipos\Kernel\Schema\Support\IdentifierColumn;
use Flexipos\Kernel\Schema\Support\JsonValidity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_assignments', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'shift_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('weekdays');
            IdentifierColumn::nullable($table, 'branch_id');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->index(['employee_id', 'effective_from']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('shift_id')->references('id')->on('shifts');
            $table->foreign('branch_id')->references('id')->on('branches');
        });

        JsonValidity::enforce('shift_assignments', 'weekdays');
    }
};
