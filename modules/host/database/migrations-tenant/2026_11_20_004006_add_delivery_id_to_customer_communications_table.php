<?php

/*
 * `customer_communications.delivery_id` (T-040b B6, B8, B10; the column T-040
 * D-15 owed to customers and T-028 deferred until `deliveries` existed).
 *
 * A communication a person logs can name the delivery that carried it. The
 * column arrives nullable, with no default and **no key**: every existing row
 * keeps a NULL, and the key onto `deliveries` is the next file, a separate
 * contract step (T-014 D-31). An index on an existing table is allowed in
 * expand; the foreign-key rule restricts keys only.
 *
 * **The column is `unsignedBigInteger`, not `IdentifierColumn`**: that helper
 * is the ULID column, and `deliveries.id` is `$table->id()`, a BIGINT UNSIGNED
 * auto-increment (T-040 AC-117). A key between the two needs equal types.
 *
 * **Not unique** (B10): two communications may reference one delivery.
 *
 * Nothing here changes, drops or renames an existing column.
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
        Schema::table('customer_communications', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_id')->nullable();

            $table->index('delivery_id');
        });
    }
};
