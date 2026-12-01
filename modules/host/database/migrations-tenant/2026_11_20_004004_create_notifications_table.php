<?php

/*
 * In-app notifications (docs/database.md section 6.16, T-040 AC-83, AC-86,
 * AC-117, AC-107).
 *
 * One row is one message in one employee's inbox. The in-app channel has no
 * driver: the delivery attempt writes this row itself, inside its own
 * transaction.
 *
 * **`delivery_id` is `unsignedBigInteger`** (AC-117), the same signedness as
 * `deliveries.id` (`$table->id()`), because a foreign key needs both sides to
 * agree. It is **unique**, which is what makes a second in-app write for one
 * delivery impossible (AC-86), and it is **ON DELETE SET NULL** (T-040 D-27):
 * the retention purge deletes old `deliveries` rows, and a notification keeps
 * its own content, so the purge must neither be blocked by it nor delete it.
 * This is the first `SET NULL` in the tree; docs/database.md section 3.3 gains
 * the clause that names it (plan section 4.3, step 21).
 *
 * `recipient_employee_id` is RESTRICT: employees are never hard-deleted.
 * This table is never purged.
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
        Schema::create('notifications', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            IdentifierColumn::required($table, 'recipient_employee_id');
            $table->string('type', 80);
            $table->string('title', 255);
            $table->text('body');
            $table->json('data')->nullable();
            $table->string('priority', 30)->default('normal');
            $table->dateTime('read_at', 3)->nullable();
            $table->string('action_url', 500)->nullable();
            $table->unsignedBigInteger('delivery_id')->nullable();

            $table->unique('delivery_id');
            $table->index(['recipient_employee_id', 'created_at']);
            $table->index(['recipient_employee_id', 'read_at']);

            $table->foreign('recipient_employee_id')->references('id')->on('employees');
            $table->foreign('delivery_id')->references('id')->on('deliveries')->nullOnDelete();
        });

        JsonValidity::enforce('notifications', 'data');
    }
};
