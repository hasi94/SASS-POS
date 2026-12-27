<?php

/*
 * The dates a leave request counts (docs/database.md section 6.12, T-044
 * AC-1, AC-34, AC-35, AC-59, D-10).
 *
 * Written once when the request is made and never updated or deleted: under a
 * working-day type the dates on which the employee's roster has a shift in
 * force, under a calendar-day type every date of the range. `quantity` is
 * 1.0000, or 0.5000 for a half day. A later roster change therefore never
 * alters a stored request. `employee_id` repeats the request's employee so
 * payroll's day and total reads follow one index.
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
        Schema::create('leave_request_days', function (Blueprint $table) {
            IdentifierColumn::required($table, 'leave_request_id');
            $table->date('leave_date');
            IdentifierColumn::required($table, 'employee_id');
            $table->decimal('quantity', 18, 4);

            $table->primary(['leave_request_id', 'leave_date']);
            $table->index(['employee_id', 'leave_date']);

            $table->foreign('leave_request_id')->references('id')->on('leave_requests');
            $table->foreign('employee_id')->references('id')->on('employees');
        });
    }
};
