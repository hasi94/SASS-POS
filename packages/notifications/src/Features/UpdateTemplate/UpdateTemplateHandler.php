<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\UpdateTemplate;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Templates\TemplateInput;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Templates\TemplateView;

/**
 * Update a template (T-040 plan Ruling 6, step 12, AC-35).
 *
 * The target is locked first, because the new content is validated as the
 * **stored values with the supplied ones laid over them**: a new body cannot
 * use a variable the stored map does not declare, and a new map cannot drop
 * one the stored text still uses. `key`, `channel`, `locale`, `is_active`
 * and every unknown key are refused `not_updatable_here`, all named. A
 * queued delivery holds a rendered snapshot, so no edit here can change a
 * message already queued (AC-47).
 */
final class UpdateTemplateHandler
{
    public const ACTION = 'notifications_template_updated';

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
    public function handle(UpdateTemplate $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::TEMPLATES_MANAGE);

        $id = Input::id($command->templateId, 'template_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'The template does not exist.', 'template_id');
            }

            $content = TemplateInput::update(
                $command->fields,
                Channel::from((string) $row->channel),
                $row->subject === null ? null : (string) $row->subject,
                (string) $row->body,
                TemplateView::variables($row->variables),
            );

            $this->rows->update($id, [
                'subject' => $content->subject,
                'body' => $content->body,
                'variables' => TemplateRows::encodeVariables($content->variables),
                'updated_at' => $this->clock->timestamp(),
            ]);

            $after = $this->rows->forUpdate($id);

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'notification_template',
                $id,
                TemplateView::from($row),
                $after === null ? null : TemplateView::from($after),
            );
        }, 2);
    }
}
