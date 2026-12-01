<?php

/*
 * Attendance record voids (T-041 AC-1, AC-5, AC-50, D-1, D-11).
 *
 * Because punches are append-only, an approved correction cancels a punch by
 * inserting one row here that points at it. `record_id` is both the primary
 * key and the foreign key onto `attendance_records`, so a punch is voided at
 * most once. A voided punch still exists and is still listed, flagged.
 *
 * Append-only itself: no operation updates or deletes a void.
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
        Schema::create('attendance_record_voids', function (Blueprint $table) {
            IdentifierColumn::primary($table, 'record_id');
            IdentifierColumn::required($table, 'correction_id');
            IdentifierColumn::required($table, 'voided_by');
            $table->dateTime('voided_at', 3);

            $table->foreign('record_id')->references('id')->on('attendance_records');
            $table->foreign('correction_id')->references('id')->on('attendance_corrections');
            $table->foreign('voided_by')->references('id')->on('employees');
        });
    }
};
