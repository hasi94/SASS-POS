<?php

/*
 * Deliveries (docs/database.md section 6.16, T-040 AC-49 to AC-60, AC-70 to
 * AC-86, AC-107, AC-108, AC-117).
 *
 * One row is one message to one recipient on one channel, rendered once at
 * request time: `subject` and `body` are the stored snapshot, so editing a
 * template never changes a queued message.
 *
 * **`id` is `$table->id()`, a BIGINT UNSIGNED auto-increment** (AC-117). Two
 * later columns reference it - `notifications.delivery_id` (this task) and
 * `customer_communications.delivery_id` (T-040b) - and a foreign key needs
 * both sides to agree on signedness. `NotificationsTenantSchemaTest` reads
 * this declaration, because the SQLite stand-in does not report it.
 *
 * **`ref` is the outbox aggregate id** (AC-54, plan correction 3): the outbox
 * writer accepts only a 26-character ULID there, so the BIGINT `id` cannot be
 * it. The event carries `ref`, and its payload carries the integer `id`.
 *
 * **The idempotency key is unique by its digest** (AC-56, AC-108, plan
 * correction 4): a migration may not name a collation, so a binary-collated
 * unique index on the raw key is not available. `idempotency_key_hash` is the
 * lower-case hex SHA-256 of the raw key, so `a` and `A` remain different keys
 * on any collation, and it carries the unique index. `idempotency_key` keeps
 * the raw key for display and has **no index**.
 *
 * `in_app` carries the in-app priority, data and action URL from request to
 * attempt (AC-83). `dispatched_at` is the dispatcher's due rule (AC-116).
 * `source_event_id` has no key, because the outbox it would reference is
 * retained for 30 days only. There is no foreign key on the recipient: it is
 * polymorphic (an employee or a customer), the section 3.3 ledger exception.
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
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            IdentifierColumn::required($table, 'ref');
            $table->string('channel', 30);
            $table->string('template_key', 80);
            $table->string('locale', 10);
            $table->string('category', 30);
            $table->string('recipient_type', 30);
            IdentifierColumn::required($table, 'recipient_id');
            $table->string('recipient', 191)->nullable();
            $table->string('subject', 255)->nullable();
            $table->mediumText('body')->nullable();
            $table->json('in_app')->nullable();
            $table->string('provider', 50)->nullable();
            $table->string('status', 30);
            $table->string('provider_ref', 191)->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('idempotency_key', 100);
            $table->char('idempotency_key_hash', 64);
            $table->char('payload_hash', 64);
            IdentifierColumn::nullable($table, 'source_event_id');
            $table->dateTime('next_attempt_at', 3)->nullable();
            $table->dateTime('last_attempt_at', 3)->nullable();
            $table->dateTime('dispatched_at', 3)->nullable();
            $table->dateTime('sent_at', 3)->nullable();
            $table->dateTime('delivered_at', 3)->nullable();
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);

            $table->unique('ref');
            $table->unique('idempotency_key_hash');
            $table->index('created_at');
            $table->index(['status', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['recipient_type', 'recipient_id', 'created_at']);
        });

        JsonValidity::enforce('deliveries', 'in_app');
    }
};
