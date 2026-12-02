<?php

/*
 * Pay components (docs/database.md section 6.13, T-048 AC-1 to AC-3, plan
 * Ruling 2).
 *
 * One row is one named kind of earning (an allowance) or deduction: its code,
 * its name, whether it is an earning or a deduction, how it is calculated and
 * whether an earning counts toward taxable pay. The value of a component (an
 * amount or a percentage) lives on a structure line or an employee override,
 * never here (D-33).
 *
 * **Documented columns built.** `id`, `code`, `name`, `kind`, `calculation`,
 * `is_taxable`, `is_active`, `created_by`, `created_at`, `updated_at` and
 * `deleted_at`.
 *
 * **Additive columns.** None.
 *
 * **Documented columns not built, and who owes them (D-33).** `category`,
 * `formula`, `percent`, `is_epf_liable`, `affects_gross`, `sequence` and
 * `is_statutory` (follow-ups to the statutory work); `account_id` and
 * `employer_account_id` (FP-282, the posting). The kinds `employer_contribution`
 * and `informational` and the calculation methods `formula`, `per_day`,
 * `per_hour`, `from_attendance`, `from_commission` and `manual` are not built;
 * `percent_of_taxable_gross` is an additive value. There is no `tenant_id`.
 *
 * **Keys.** `unique (code)` spans soft-deleted rows, so a deleted component
 * keeps its code reserved; the code is stored upper case. `created_by` is a
 * foreign key onto `employees`, RESTRICT, declared inside this create step.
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
        Schema::create('pay_components', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('kind', 30);
            $table->string('calculation', 30);
            $table->boolean('is_taxable');
            $table->boolean('is_active')->default(true);
            IdentifierColumn::required($table, 'created_by');
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->dateTime('deleted_at', 3)->nullable();

            $table->unique('code');

            $table->foreign('created_by')->references('id')->on('employees');
        });
    }
};
