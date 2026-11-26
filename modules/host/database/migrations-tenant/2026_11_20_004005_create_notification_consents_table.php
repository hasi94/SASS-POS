<?php

/*
 * Notification consents (T-040 D-15, AC-61 to AC-66, AC-107). A new table,
 * not in the original docs/database.md section 6.16; the section is amended
 * by plan step 21.
 *
 * One row is a customer's standing choice for one `(channel, category)`:
 * opted in or opted out. The unique triple is the record-or-update backstop
 * (AC-61): a second record for the same triple is an update of this row, and
 * a lost race lands on this index. History of changes lives in `audit_logs`,
 * not here.
 *
 * Consent fails closed for marketing: no row means no marketing (AC-62).
 * `customer_id` is RESTRICT (customers are never hard-deleted), and
 * `recorded_by` names the employee who recorded the choice.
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
        Schema::create('notification_consents', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            IdentifierColumn::required($table, 'customer_id');
            $table->string('channel', 30);
            $table->string('category', 30);
            $table->string('status', 30);
            $table->string('source', 50);
            $table->string('note', 255)->nullable();
            IdentifierColumn::required($table, 'recorded_by');

            $table->unique(['customer_id', 'channel', 'category']);

            $table->foreign('customer_id')->references('id')->on('customers');
            $table->foreign('recorded_by')->references('id')->on('employees');
        });
    }
};
