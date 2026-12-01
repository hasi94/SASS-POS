<?php

/*
 * The one foreign key that makes `attendance_days.leave_request_id` real (T-045
 * AC-2, AC-3, D-24).
 *
 * **One file holds the one key, and it is this task's only contract file**
 * (T-014 D-31): the planner refuses a run that applies a contract step while
 * any non-provisioning tenant is more than one version behind the version
 * before that step. This file's position in the tree is its version (T-011
 * D-6), so a fleet below the version before it must be run up to that version
 * first.
 *
 * **Nothing destructive**: adding a key is not, and no column is tightened or
 * dropped (T-008 D-10).
 *
 * **The data-clean check runs before anything is altered**, for the reasons
 * `add_loyalty_sale_foreign_key` states: on the SQLite stand-in adding a key
 * rebuilds the table and never re-checks the data. The file counts the non-null
 * `leave_request_id` values that match no `leave_requests.id`, and if there are
 * any it refuses with the table, the column and the **number** of offending
 * rows, never an id - the runner stores the message verbatim (T-011 D-10) - and
 * changes nothing. It never deletes, nulls or repairs a value; the tenant fails
 * alone and succeeds when re-run after the data is fixed.
 *
 * **Retry-safe.** A key already present on the column is skipped.
 *
 * **Restrict only, no referential action.** No driver gate. No `down()`:
 * tenant migrations are forward-only (T-008 D-8).
 *
 * @phase contract
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();

        $count = $connection->table('attendance_days')
            ->whereNotNull('leave_request_id')
            ->whereNotExists(function (Builder $query) {
                $query->from('leave_requests')->whereColumn('leave_requests.id', 'attendance_days.leave_request_id');
            })
            ->count();

        if ($count > 0) {
            throw new RuntimeException(
                'The attendance day leave request foreign key cannot be added: '
                .sprintf('attendance_days.leave_request_id: %d row(s) name an id that is not in leave_requests.id', $count).'.'
                .' Nothing was changed. Correct or clear those values (rows where the column is not null and has'
                .' no matching parent row), then run this migration again.'
            );
        }

        if ($this->hasKey()) {
            return;
        }

        Schema::table('attendance_days', function (Blueprint $blueprint) {
            $blueprint->foreign('leave_request_id')->references('id')->on('leave_requests');
        });
    }

    /**
     * Does a foreign key already cover exactly this one column?
     */
    private function hasKey(): bool
    {
        foreach (Schema::getForeignKeys('attendance_days') as $key) {
            if ($key['columns'] === ['leave_request_id']) {
                return true;
            }
        }

        return false;
    }
};
