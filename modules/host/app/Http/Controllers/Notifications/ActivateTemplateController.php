<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplate;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplateHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/templates/{template}/activate` - make a template usable.
 */
final class ActivateTemplateController extends Controller
{
    public function __construct(private readonly ActivateTemplateHandler $handler) {}

    public function __invoke(Request $request, string $template): JsonResponse
    {
        try {
            $this->handler->handle(new ActivateTemplate($template, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
