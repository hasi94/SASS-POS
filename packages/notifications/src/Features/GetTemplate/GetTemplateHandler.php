<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetTemplate;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Templates\TemplateRows;
use Flexipos\Notifications\Templates\TemplateView;

/**
 * Read one template (T-040 plan step 12, AC-36, AC-104): active or not, the
 * whole projection. Authorized before the id is parsed.
 */
final class GetTemplateHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly TemplateRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws NotificationRefused
     */
    public function handle(GetTemplate $query): array
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::TEMPLATES_VIEW);

        $row = $this->rows->findUnlocked(Input::id($query->templateId, 'template_id'));

        if ($row === null) {
            throw NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'The template does not exist.', 'template_id');
        }

        return TemplateView::from($row);
    }
}
