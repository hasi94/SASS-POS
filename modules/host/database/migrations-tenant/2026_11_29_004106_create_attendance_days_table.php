<?php

/*
 * Attendance days, the derived daily summary (docs/database.md section 6.12,
 * T-041 AC-1, AC-55 to AC-62, AC-67 to AC-70, D-1, D-3, D-22, D-29).
 *
 * One row per employee per business date, recomputed from the effective
 * punches, the shift in force and the settings; never edited by hand and never
 * deleted. `needs_review` and `review_reason` flag a missed clock-out;
 * `is_locked`, `locked_at` and `locked_ref` freeze a day once payroll has
 * consumed it, and the index on `locked_ref` serves the unlock by reference.
 *
 * **Not built (D-3):** the leave and holiday references, and the statuses
 * other than present, late, half_day and absent.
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
        Schema::create('attendance_days', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            $table->date('business_date');
            IdentifierColumn::nullable($table, 'shift_id');
            $table->dateTime('first_in', 3)->nullable();
            $table->dateTime('last_out', 3)->nullable();
            $table->unsignedInteger('worked_minutes');
            $table->unsignedInteger('break_minutes');
            $table->unsignedInteger('late_minutes');
            $table->unsignedInteger('early_leave_minutes');
            $table->unsignedInteger('overtime_minutes');
            $table->string('status', 30);
            $table->boolean('needs_review')->default(false);
            $table->string('review_reason', 30)->nullable();
            $table->boolean('is_locked')->default(false);
            $table->dateTime('locked_at', 3)->nullable();
            $table->string('locked_ref', 80)->nullable();
            $table->dateTime('recalculated_at', 3);

            $table->unique(['employee_id', 'business_date']);
            $table->index(['business_date', 'status']);
            $table->index('locked_ref');

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('shift_id')->references('id')->on('shifts');
        });
    }
};
