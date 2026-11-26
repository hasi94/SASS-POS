<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CreateTemplate;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Templates\TemplateDraft;
use Flexipos\Notifications\Templates\TemplateInput;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Templates\TemplateView;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Create a template (T-040 plan Ruling 6, step 12).
 *
 * Order: authorize, parse (every rejection that needs no lock), then one
 * transaction: a locking pre-check of (key, channel, locale) and the insert.
 * **The unique index is the backstop**: a violation is caught and mapped to
 * the same `template_exists` the pre-check would have given, naming the
 * holder re-read **under a lock**. See {@see TemplateRows} for what a gap
 * lock on an empty range does and does not promise.
 *
 * Whether a template is active on creation is the body's choice (default
 * true, D-47); after creation only the activation operations change it.
 */
final class CreateTemplateHandler
{
    public const ACTION = 'notifications_template_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly TemplateRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(CreateTemplate $command): CreateTemplateResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::TEMPLATES_MANAGE);

        $draft = TemplateInput::create($command->fields);
        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($command, $draft, $id): void {
            $existing = $this->rows->byKeyForUpdate($draft->key, $draft->channel->value, $draft->locale);

            if ($existing !== null) {
                throw $this->exists((string) $existing->id);
            }

            $now = $this->clock->timestamp();

            try {
                $this->rows->insert([
                    'id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'key' => $draft->key,
                    'channel' => $draft->channel->value,
                    'locale' => $draft->locale,
                    'subject' => $draft->content->subject,
                    'body' => $draft->content->body,
                    'variables' => TemplateRows::encodeVariables($draft->content->variables),
                    'is_active' => $draft->isActive,
                    'plugin_name' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->backstopRefusal($draft);
            }

            $after = $this->rows->forUpdate($id);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'notification_template',
                $id,
                null,
                $after === null ? null : TemplateView::from($after),
            );
        }, 2);

        return new CreateTemplateResult($id);
    }

    private function backstopRefusal(TemplateDraft $draft): NotificationRefused
    {
        $holder = $this->rows->byKeyForUpdate($draft->key, $draft->channel->value, $draft->locale);

        if ($holder !== null) {
            return $this->exists((string) $holder->id);
        }

        return NotificationRefused::because(
            NotificationRefusal::TemplateExists,
            'The template could not be created because it collides with another one.',
            'key',
        );
    }

    private function exists(string $holderId): NotificationRefused
    {
        return NotificationRefused::because(
            NotificationRefusal::TemplateExists,
            "A template with this key, channel and locale already exists: [{$holderId}].",
            'key',
            ['holder' => $holderId],
        );
    }
}
