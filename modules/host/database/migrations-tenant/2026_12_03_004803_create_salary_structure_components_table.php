<?php

/*
 * Salary structure lines (docs/database.md section 6.13, T-048 AC-1 to AC-3,
 * AC-21, AC-22, plan Ruling 2).
 *
 * One row is one component's value on one structure: exactly one of `amount`
 * and `percent` is non-null (a fixed component takes an amount, a percentage
 * component a percent). The rule is the application's: the line writer sets
 * exactly one, and a source rule proves it (no CHECK constraint is added, which
 * would be an engine-dependent addition nobody asked for).
 *
 * **Documented columns built.** `id`, `structure_id`, `component_id`, `amount`
 * and `percent`. No timestamps and no `sequence` (D-33): a line is never
 * updated, it is deleted and inserted again.
 *
 * **Additive columns.** None. **Additive index (D-48).** `index
 * (component_id)`, so the in-use counts of a component do not scan.
 *
 * **Keys.** `unique (structure_id, component_id)` keeps a component to one line
 * per structure. Both foreign keys, RESTRICT, are declared inside this create
 * step. `amount` is `DECIMAL(18, 4)` and `percent` `DECIMAL(9, 4)`.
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
        Schema::create('salary_structure_components', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'structure_id');
            IdentifierColumn::required($table, 'component_id');
            $table->decimal('amount', 18, 4)->nullable();
            $table->decimal('percent', 9, 4)->nullable();

            $table->unique(['structure_id', 'component_id']);
            $table->index('component_id');

            $table->foreign('structure_id')->references('id')->on('salary_structures');
            $table->foreign('component_id')->references('id')->on('pay_components');
        });
    }
};
