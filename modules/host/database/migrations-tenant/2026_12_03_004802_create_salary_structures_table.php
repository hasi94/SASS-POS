<?php

/*
 * Salary structures (docs/database.md section 6.13, T-048 AC-1 to AC-3, AC-18
 * to AC-24, plan Ruling 2, SP-2, D-41).
 *
 * One row is a reusable set of pay components; the lines live in
 * `salary_structure_components`. A structure with no lines means "basic salary
 * only".
 *
 * **Documented columns built.** `id`, `code`, `name`, `description`,
 * `is_active`, `created_by`, `created_at`, `updated_at` and `deleted_at`.
 *
 * **Additive column.** `cloned_from_id` (D-41): null for a created structure,
 * written once, by a clone, with the insert. It is the id of the structure the
 * clone copied, so a replayed clone can be compared on its source.
 *
 * **Documented columns not built (D-33).** `currency`, `pay_frequency` and
 * `is_default`: there is one company currency, the frequency is on the
 * assignment, and no structure is the default.
 *
 * **Keys.** `unique (code)` spans soft-deleted rows. `cloned_from_id` is a
 * self-referencing foreign key declared inside this create step, its target
 * being the table being created; `created_by` is a foreign key onto
 * `employees`. Both RESTRICT.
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
        Schema::create('salary_structures', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            IdentifierColumn::nullable($table, 'cloned_from_id');
            $table->boolean('is_active')->default(true);
            IdentifierColumn::required($table, 'created_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();

            $table->unique('code');

            $table->foreign('cloned_from_id')->references('id')->on('salary_structures');
            $table->foreign('created_by')->references('id')->on('employees');
        });
    }
};
