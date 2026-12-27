<?php

/*
 * Attendance records, the punches (docs/database.md section 6.12, T-041 AC-1,
 * AC-5, AC-27 to AC-40, D-1, D-3, D-4, D-9, D-11).
 *
 * **Append-only.** No operation updates or deletes a punch; a correction
 * cancels one by pointing a row of `attendance_record_voids` at it. The `id`
 * is caller-suppliable, which is what makes a retried event idempotent (D-9).
 * `punched_at` is a UTC instant, `business_date` the calendar date in the
 * branch's timezone, `created_at` the server's receipt time. `time_source`
 * (server, device, correction) is additive to the design row (D-1).
 *
 * The unique key on (employee_id, type, punched_at) is only a backstop: it
 * cannot recognise a retry that carries a new server time.
 *
 * **Not built (D-3):** the geolocation, the photo path and the biometric
 * device reference.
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
        Schema::create('attendance_records', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'branch_id');
            $table->string('type', 30);
            $table->dateTime('punched_at', 3);
            $table->date('business_date');
            $table->string('source', 30);
            IdentifierColumn::nullable($table, 'terminal_id');
            $table->string('time_source', 30);
            $table->boolean('is_manual')->default(false);
            IdentifierColumn::nullable($table, 'entered_by');
            $table->string('note', 500)->nullable();
            $table->dateTime('created_at', 3);

            $table->index(['employee_id', 'business_date']);
            $table->index(['business_date', 'branch_id']);
            $table->unique(['employee_id', 'type', 'punched_at']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('entered_by')->references('id')->on('employees');
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreign('terminal_id')->references('id')->on('terminals');
        });
    }
};
