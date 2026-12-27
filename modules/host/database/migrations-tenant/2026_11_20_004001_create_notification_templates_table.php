<?php

/*
 * Notification templates (docs/database.md section 6.16, T-040 AC-26 to
 * AC-38, AC-107).
 *
 * A template is one message body for one `(key, channel, locale)`. The
 * unique index on exactly that triple is the duplicate backstop (AC-26): the
 * handler pre-checks and answers `template_exists`, and a lost race lands on
 * this index. The `webhook` channel value is refused by the write slices
 * (T-040 D-3), not by the schema, so a later webhook task needs no enum
 * migration.
 *
 * `variables` is the declared placeholder list, stored as JSON and held valid
 * by `JsonValidity::enforce` (the CHECK it adds is MySQL and MariaDB only).
 * `plugin_name` is the section 6.16 column kept for a plugin-owned template;
 * nothing writes it in this task.
 *
 * No `deleted_at`: there is no delete operation for a template (T-040
 * correction 15). A template leaves use by being deactivated.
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
        Schema::create('notification_templates', function (Blueprint $table) {
            IdentifierColumn::primary($table);
            $table->dateTime('created_at', 3);
            $table->dateTime('updated_at', 3);
            $table->string('key', 80);
            $table->string('channel', 30);
            $table->string('locale', 10);
            $table->string('subject', 255)->nullable();
            $table->mediumText('body');
            $table->json('variables');
            $table->boolean('is_active')->default(true);
            $table->string('plugin_name', 100)->nullable();

            $table->unique(['key', 'channel', 'locale']);
        });

        JsonValidity::enforce('notification_templates', 'variables');
    }
};
