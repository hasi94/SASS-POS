<?php

/*
 * Attendance corrections (T-041 AC-1, AC-47 to AC-54, D-1, D-11, D-12).
 *
 * A request to add and/or void up to ten punches of one employee on one
 * business date at one branch. Nothing changes until a second person approves
 * it. `changes` holds the proposed items as a JSON list; the application
 * validates its shape (each item is an add or a void, no other keys) and the
 * column carries the JSON validity check every JSON column in the tree
 * carries (a no-op on the stand-in). `reason` and
 * `decision_note` are free text, so audit rows never carry them (D-28).
 *
 * The keys onto `employees` and `branches` are RESTRICT, the engine default.
 *
 * @phase expand
 */

use Flexipos\Kernel\Schema\Support\IdentifierColumn;
use Flexipos\Kernel\Schema\Support\JsonValidity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_corrections', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'branch_id');
            $table->date('business_date');
            $table->string('reason', 500);
            $table->json('changes');
            $table->string('status', 30);
            IdentifierColumn::required($table, 'requested_by');
            $table->dateTime('requested_at', 3);
            IdentifierColumn::nullable($table, 'decided_by');
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->index(['employee_id', 'business_date']);
            $table->index('status');

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('requested_by')->references('id')->on('employees');
            $table->foreign('decided_by')->references('id')->on('employees');
            $table->foreign('branch_id')->references('id')->on('branches');
        });

        JsonValidity::enforce('attendance_corrections', 'changes');
    }
};
