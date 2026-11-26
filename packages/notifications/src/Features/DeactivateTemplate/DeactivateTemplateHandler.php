<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DeactivateTemplate;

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
 * Deactivate a template (T-040 plan Ruling 6, step 12, AC-36, AC-118): the
 * one door for `is_active` becoming false. The template stays readable and is
 * no longer used for new sends (`template_inactive`); a delivery already
 * queued holds a rendered snapshot and is unaffected (AC-47). Deactivating an
 * inactive template is `already_inactive`. There is no delete (AC-38).
 */
final class DeactivateTemplateHandler
{
    public const ACTION = 'notifications_template_deactivated';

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
    public function handle(DeactivateTemplate $command): void
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::TEMPLATES_MANAGE);

        $id = Input::id($command->templateId, 'template_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'The template does not exist.', 'template_id');
            }

            if (! (bool) $row->is_active) {
                throw NotificationRefused::because(NotificationRefusal::AlreadyInactive, 'The template is already inactive.', 'template_id');
            }

            $this->rows->update($id, ['is_active' => false, 'updated_at' => $this->clock->timestamp()]);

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
