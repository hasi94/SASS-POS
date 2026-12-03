<?php

/*
 * Employee salary assignments (docs/database.md section 6.12 and 6.13, T-048
 * AC-1 to AC-3, AC-25 to AC-36, plan Ruling 2).
 *
 * One row is "from this date, this employee's structure, basic salary and pay
 * frequency are these". The table is **append-only**: a correction is a newer
 * row with a higher `revision` at the same date, and a row's end is derived
 * from the next row's date (no `effective_to`). This task builds the table and
 * leaves it empty; its only writer arrives with T-050.
 *
 * **Documented columns built.** `id`, `employee_id`, `salary_structure_id`,
 * `basic_salary` and `pay_frequency` (documented on `employees`; D-33 puts them
 * in this dated table instead), `created_by` and `created_at`.
 *
 * **Additive columns.** `effective_from`, `revision` and `reason`.
 *
 * **Documented columns not built (D-33).** The three pay columns on
 * `employees` stay unbuilt; `employment_history` is not written.
 *
 * **Keys and indexes.** `unique (employee_id, effective_from, revision)` is the
 * revision backstop. `index (employee_id, effective_from)` is kept as
 * specified although it is a left prefix of that unique key (SP-9). `index
 * (salary_structure_id)` is the additive index of D-48 (the structure census).
 * The three foreign keys, RESTRICT, are declared inside this create step.
 * `basic_salary` is `DECIMAL(18, 4)`. There is no `updated_at`: a row is never
 * updated.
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
        Schema::create('employee_salary_assignments', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            $table->date('effective_from');
            $table->unsignedInteger('revision');
            IdentifierColumn::nullable($table, 'salary_structure_id');
            $table->decimal('basic_salary', 18, 4);
            $table->string('pay_frequency', 30);
            $table->string('reason', 200)->nullable();
            IdentifierColumn::required($table, 'created_by');
            $table->dateTime('created_at', 3);

            $table->unique(['employee_id', 'effective_from', 'revision'], 'esa_employee_date_revision_unique');
            $table->index(['employee_id', 'effective_from']);
            $table->index('salary_structure_id');

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('created_by')->references('id')->on('employees');
            $table->foreign('salary_structure_id')->references('id')->on('salary_structures');
        });
    }
};
