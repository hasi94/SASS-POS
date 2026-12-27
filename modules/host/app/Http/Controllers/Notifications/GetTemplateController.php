<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\GetTemplate\GetTemplate;
use Flexipos\Notifications\Features\GetTemplate\GetTemplateHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/templates/{template}` - one template.
 */
final class GetTemplateController extends Controller
{
    public function __construct(private readonly GetTemplateHandler $handler) {}

    public function __invoke(Request $request, string $template): JsonResponse
    {
        try {
            $view = $this->handler->handle(new GetTemplate($template, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success($view);
    }
}
