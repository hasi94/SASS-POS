<?php

/*
 * Employee salary components, the per-employee overrides (docs/database.md
 * section 6.13, T-048 AC-1 to AC-3, AC-37 to AC-43, plan Ruling 2).
 *
 * One row is "from this date, this employee's value for this component is this
 * amount or this percent" (both null means cleared, so the structure's value
 * applies again). The table is **append-only** like the assignments: a
 * correction is a newer revision at the same date and a row's end is derived
 * from the next row's date. This task builds the table and leaves it empty;
 * its only writer arrives with T-050.
 *
 * **Documented columns built.** `id`, `employee_id`, `component_id`, `amount`,
 * `percent` and `created_by`. The documented `effective_from` is built; the
 * documented `effective_to` is not (D-33: the end is derived).
 *
 * **Additive columns.** `revision`, `reason` and `created_at`.
 *
 * **Keys and indexes.** `unique (employee_id, component_id, effective_from,
 * revision)` is the revision backstop. `index (employee_id, component_id,
 * effective_from)` is kept as specified although it is a left prefix of that
 * unique key (SP-9). `index (component_id)` is the additive index of D-48 (the
 * component census). The three foreign keys, RESTRICT, are declared inside
 * this create step. `amount` is `DECIMAL(18, 4)` and `percent` `DECIMAL(9, 4)`.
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
        Schema::create('employee_salary_components', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'component_id');
            $table->date('effective_from');
            $table->unsignedInteger('revision');
            $table->decimal('amount', 18, 4)->nullable();
            $table->decimal('percent', 9, 4)->nullable();
            $table->string('reason', 200)->nullable();
            IdentifierColumn::required($table, 'created_by');
            $table->dateTime('created_at', 3);

            $table->unique(['employee_id', 'component_id', 'effective_from', 'revision'], 'esc_employee_component_date_revision_unique');
            $table->index(['employee_id', 'component_id', 'effective_from'], 'esc_employee_component_date_index');
            $table->index('component_id');

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('created_by')->references('id')->on('employees');
            $table->foreign('component_id')->references('id')->on('pay_components');
        });
    }
};
