<?php

/*
 * The index the punch reads range and order on (T-041 code review W-1).
 *
 * Every punch query filters by `employee_id` and then bounds or orders on
 * `punched_at`: the neighbours of a candidate punch, the latest punches, the
 * open sessions, the keyset page, and the neighbours a correction is judged
 * against. The columns' existing keys lead with `employee_id` and then carry
 * `business_date` or `type`, so none of those reads had an index to follow in
 * instant order.
 *
 * **Expand only, and a file of its own**: `2026_11_29_004103` is shipped and
 * its checksum is recorded in the catalogue, so it is not edited. An index on
 * an existing table is allowed in expand (the foreign-key rule restricts keys
 * only); nothing here changes a column or a row.
 *
 * @phase expand
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->index(['employee_id', 'punched_at']);
        });
    }
};
