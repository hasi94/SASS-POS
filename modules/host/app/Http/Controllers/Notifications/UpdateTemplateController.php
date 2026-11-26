<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplate;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplateHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /api/v1/notifications/templates/{template}` - change a template.
 */
final class UpdateTemplateController extends Controller
{
    public function __construct(private readonly UpdateTemplateHandler $handler) {}

    public function __invoke(Request $request, string $template): JsonResponse
    {
        try {
            $this->handler->handle(new UpdateTemplate(
                $template,
                NotificationsInput::fields($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
