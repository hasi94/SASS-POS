<?php

/*
 * Leave requests (docs/database.md section 6.12, T-044 AC-1, AC-27 to AC-54,
 * D-1, D-3, D-8, D-15, D-16).
 *
 * One request is one employee, one leave type and one date range inside one
 * calendar year (`period_year`), or one half day. `id` is caller-suppliable
 * (AC-41), so a retried request is idempotent. `branch_id` is the branch the
 * request is decided at. One decision is recorded in `decided_by`,
 * `decided_at` and `decision_note` in place of the design row's separate
 * approval and rejection columns, and a cancellation in `cancelled_by`,
 * `cancelled_at` and `cancel_note`.
 *
 * `days` is DECIMAL(18,4), the sum of the counted dates in
 * `leave_request_days`; it is derived, never supplied.
 *
 * Indexes are the ones the plan's own reads follow: the employee's active
 * requests in a range (overlap, readiness, own lists), the status lists and
 * the branch lists. Every key is RESTRICT, the engine default.
 *
 * **Not built (D-3):** `number`, `document_path`, `workflow_instance_id`,
 * `covering_employee_id` and the statuses `draft` and `withdrawn`.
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
        Schema::create('leave_requests', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            IdentifierColumn::required($table, 'employee_id');
            IdentifierColumn::required($table, 'leave_type_id');
            IdentifierColumn::required($table, 'branch_id');
            $table->smallInteger('period_year');
            $table->date('from_date');
            $table->date('to_date');
            $table->decimal('days', 18, 4);
            $table->boolean('is_half_day');
            $table->string('half_day_period', 30)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('status', 30);
            IdentifierColumn::required($table, 'requested_by');
            IdentifierColumn::nullable($table, 'decided_by');
            $table->dateTime('decided_at', 3)->nullable();
            $table->string('decision_note', 500)->nullable();
            IdentifierColumn::nullable($table, 'cancelled_by');
            $table->dateTime('cancelled_at', 3)->nullable();
            $table->string('cancel_note', 500)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->index(['employee_id', 'from_date']);
            $table->index(['status', 'from_date']);
            $table->index(['branch_id', 'status']);

            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreign('leave_type_id')->references('id')->on('leave_types');
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreign('requested_by')->references('id')->on('employees');
            $table->foreign('decided_by')->references('id')->on('employees');
            $table->foreign('cancelled_by')->references('id')->on('employees');
        });
    }
};
