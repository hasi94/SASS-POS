<?php

/*
 * Work shifts (docs/database.md section 6.12, T-041 AC-1, AC-3, AC-14 to
 * AC-20, D-1, D-26, D-37, D-41).
 *
 * A named wall-clock window with a break, a grace period and the thresholds a
 * day is judged against. Not to be confused with `cash_shifts`, the till
 * drawer sessions. `crosses_midnight` is derived from the two times by the
 * application and never supplied. `overtime_after_minutes` is nullable: a null
 * value means the shift accrues no overtime (D-37). The two hour thresholds
 * are DECIMAL(9,4), the rate precision the schema conventions fix (D-41); the
 * application still accepts two decimals only.
 *
 * `code` is unique across live and soft-deleted rows, so a deleted shift keeps
 * its code reserved. The key onto `branches` is RESTRICT, the engine default.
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
        Schema::create('shifts', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('crosses_midnight');
            $table->unsignedSmallInteger('break_minutes');
            $table->unsignedSmallInteger('grace_minutes');
            $table->decimal('half_day_hours', 9, 4);
            $table->decimal('full_day_hours', 9, 4);
            $table->unsignedSmallInteger('overtime_after_minutes')->nullable();
            IdentifierColumn::nullable($table, 'branch_id');
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();

            $table->unique('code');

            $table->foreign('branch_id')->references('id')->on('branches');
        });
    }
};
