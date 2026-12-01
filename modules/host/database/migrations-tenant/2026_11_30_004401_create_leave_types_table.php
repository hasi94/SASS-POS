<?php

/*
 * Leave types (docs/database.md section 6.12, T-044 AC-1, AC-14 to AC-19,
 * D-1, D-3, D-4, D-8, D-41).
 *
 * A named kind of leave: whether it is paid, whether it draws on a balance,
 * how a request is counted (`counts_as`: `working_day` or `calendar_day`),
 * whether half days and a negative balance are allowed, a default yearly
 * entitlement and a longest single request. No row is seeded: the owner's
 * data decides every labour rule (D-4), so the five flags and `counts_as` have
 * no default. Only `annual_entitlement` (0) and `is_active` (true) do.
 *
 * Every day quantity is DECIMAL(18,4), the quantity precision of section 3,
 * not the narrower pair the design row printed (D-8); the application accepts
 * multiples of half a day only. `code` is unique across live and soft-deleted
 * rows, so a deleted type keeps its code reserved.
 *
 * **Not built (D-3):** `accrual`, `carry_forward_max`, `requires_document`,
 * `min_notice_days`, `gender_restriction` and `workflow_definition_id`.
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
        Schema::create('leave_types', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->boolean('is_paid');
            $table->boolean('requires_balance');
            $table->string('counts_as', 30);
            $table->boolean('allows_half_day');
            $table->boolean('allows_negative_balance');
            $table->decimal('annual_entitlement', 18, 4)->default(0);
            $table->unsignedSmallInteger('max_consecutive_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();

            $table->unique('code');
        });
    }
};
