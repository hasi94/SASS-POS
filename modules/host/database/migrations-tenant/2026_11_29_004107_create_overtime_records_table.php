<?php

/*
 * Overtime records (docs/database.md section 6.12, T-041 AC-1, AC-63 to
 * AC-66, D-1, D-19 to D-21, D-41).
 *
 * One row per employee, business date and type (only `normal` is built). The
 * `rate_multiplier` is a snapshot of the setting taken when the row is created
 * or reopened, DECIMAL(9,4), the rate precision the schema conventions fix
 * (D-41). `branch_id`, the rejection columns and `decision_note` are additive
 * to the design row (D-1); the created-by and updated-by pair is not built.
 *
 * **Not built (D-3, D-20):** the workflow link, the payslip link, the
 * holiday, weekend and night types, and the `paid` status.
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
        Schema::create('overtime_records', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            $table->date('business_date');
            IdentifierColumn::nullable($table, 'attendance_day_id');
            IdentifierColumn::required($table, 'branch_id');
            $table->unsignedInteger('minutes');
            $table->decimal('rate_multiplier', 9, 4);
            $table->string('type', 30);
            $table->string('status', 30);
            IdentifierColumn::nullable($table, 'approved_by');
            $table->dateTime('approved_at', 3)->nullable();
            IdentifierColumn::nullable($table, 'rejected_by');
            $table->dateTime('rejected_at', 3)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->string('note', 500)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->unique(['employee_id', 'business_date', 'type']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('approved_by')->references('id')->on('employees');
            $table->foreign('rejected_by')->references('id')->on('employees');
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreign('attendance_day_id')->references('id')->on('attendance_days');
        });
    }
};
