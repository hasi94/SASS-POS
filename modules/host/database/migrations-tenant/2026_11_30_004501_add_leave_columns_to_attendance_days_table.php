<?php

/*
 * Approved leave shown on an attendance day (T-045 AC-1, AC-3, AC-4, D-1,
 * D-8, D-24; docs/database.md section 6.12).
 *
 * `leave_request_id` is the documented, until now unbuilt link from a day to
 * the leave request it shows: nullable, a CHAR(26) identifier from the kernel
 * helper, indexed. `leave_paid_quantity` and `leave_unpaid_quantity` are the
 * day's approved leave split by the leave type's paid flag, DECIMAL(18,4), and
 * both default to zero, so a day row written before this task reads no link and
 * `0.0000` with no data migration (AC-4): a rebuild recomputes it.
 *
 * **Expand only: the key onto `leave_requests` is the next file**, a separate
 * contract step (T-014 D-31; the migration source rules refuse a key onto an
 * existing table anywhere else). An index on an existing table is allowed in
 * expand, and it is the one the key's RESTRICT check will use.
 *
 * Nothing here changes or drops an existing column, and no row is written.
 * Forward-only: no `down()` (T-008 D-8).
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
        Schema::table('attendance_days', function (Blueprint $table) {
            IdentifierColumn::nullable($table, 'leave_request_id');
            $table->decimal('leave_paid_quantity', 18, 4)->default(0);
            $table->decimal('leave_unpaid_quantity', 18, 4)->default(0);

            $table->index('leave_request_id');
        });
    }
};
