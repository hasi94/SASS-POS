<?php

/*
 * Channel configurations (docs/database.md section 6.16, T-040 AC-3 to
 * AC-25, AC-107).
 *
 * One row per `(channel, provider)`. `credentials` holds **ciphertext only**,
 * produced by the application encrypter (T-040 Ruling 4); it is write-only
 * and appears in no read, log, audit row or event. `settings` is JSON that
 * is never a secret. No row exists for `in_app` (T-040 correction 14): in-app
 * is always on and has no provider.
 *
 * **`active_channel` is the one-active-config-per-channel backstop** (AC-17),
 * the `customer_groups.default_marker` shape: `CASE WHEN is_active THEN
 * channel END`, stored, with a plain unique index. It holds the channel name
 * on the active row and NULL on every other, and NULLs being distinct in a
 * unique index is exactly what leaves the inactive rows unconstrained. The
 * activate slice reads the holder first; this index is what two simultaneous
 * activations land on.
 *
 * `sent_today` and `sent_today_date` are the daily-limit counter (AC-77):
 * `sent_today_date` is the UTC day the counter counts, so the first send of a
 * new day resets it.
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
        Schema::create('channel_configs', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->string('channel', 30);
            $table->string('provider', 50);
            $table->text('credentials')->nullable();
            $table->dateTime('credentials_updated_at', 3)->nullable();
            $table->json('settings')->nullable();
            $table->string('from_address', 191)->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('daily_limit')->nullable();
            $table->unsignedInteger('sent_today')->default(0);
            $table->date('sent_today_date')->nullable();
            $table->string('active_channel', 30)->nullable()
                ->storedAs('CASE WHEN is_active THEN channel END');

            $table->unique(['channel', 'provider']);
            $table->unique('active_channel');
        });
    }
};
