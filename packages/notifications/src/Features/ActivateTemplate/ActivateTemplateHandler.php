<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ActivateTemplate;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Templates\TemplateView;

/**
 * Activate a template (T-040 plan Ruling 6, step 12, AC-36, AC-118): the one
 * door for `is_active` becoming true. Activating an active template is
 * `already_active`.
 */
final class ActivateTemplateHandler
{
    public const ACTION = 'notifications_template_activated';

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
    public function handle(ActivateTemplate $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::TEMPLATES_MANAGE);

        $id = Input::id($command->templateId, 'template_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'The template does not exist.', 'template_id');
            }

            if ((bool) $row->is_active) {
                throw NotificationRefused::because(NotificationRefusal::AlreadyActive, 'The template is already active.', 'template_id');
            }

            $this->rows->update($id, ['is_active' => true, 'updated_at' => $this->clock->timestamp()]);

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
