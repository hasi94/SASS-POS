<?php

/*
 * The one foreign key that makes `customer_communications.delivery_id` real
 * (T-040b B7).
 *
 * **One file holds the one key, and it is this task's only contract file**
 * (T-014 D-31): the planner refuses a run that applies a contract step while
 * any non-provisioning tenant is more than one version behind the version
 * before that step. This file's position in the tree is its version (T-011
 * D-6).
 *
 * **Nothing destructive**: adding a key is not, and no column is tightened or
 * dropped (T-008 D-10).
 *
 * **The data-clean check runs before anything is altered**: on the SQLite
 * stand-in adding a key rebuilds the table and never re-checks the data. The
 * file counts the non-null `delivery_id` values that match no `deliveries.id`,
 * and if there are any it refuses with the table, the column and the
 * **number** of offending rows, never an id (the runner stores the message
 * verbatim, T-011 D-10), and changes nothing. It never deletes, nulls or
 * repairs a value.
 *
 * **Retry-safe.** A key already present on the column is skipped.
 *
 * **`ON DELETE SET NULL`** (B5): the retention purge deletes old deliveries,
 * and the communication that named one is kept with its reference cleared. No
 * driver gate. No `down()`: tenant migrations are forward-only (T-008 D-8).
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

        $count = $connection->table('customer_communications')
            ->whereNotNull('delivery_id')
            ->whereNotExists(function (Builder $query) {
                $query->from('deliveries')->whereColumn('deliveries.id', 'customer_communications.delivery_id');
            })
            ->count();

        if ($count > 0) {
            throw new RuntimeException(
                'The customer communication delivery foreign key cannot be added: '
                .sprintf('customer_communications.delivery_id: %d row(s) name an id that is not in deliveries.id', $count).'.'
                .' Nothing was changed. Correct or clear those values (rows where the column is not null and has'
                .' no matching parent row), then run this migration again.'
            );
        }

        if ($this->hasKey()) {
            return;
        }

        Schema::table('customer_communications', function (Blueprint $blueprint) {
            $blueprint->foreign('delivery_id')->references('id')->on('deliveries')->nullOnDelete();
        });
    }

    /**
     * Does a foreign key already cover exactly this one column?
     */
    private function hasKey(): bool
    {
        foreach (Schema::getForeignKeys('customer_communications') as $key) {
            if ($key['columns'] === ['delivery_id']) {
                return true;
            }
        }

        return false;
    }
};
