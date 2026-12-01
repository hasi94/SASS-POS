<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ListTemplates\ListTemplates;
use Flexipos\Notifications\Features\ListTemplates\ListTemplatesHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/templates` - one page of templates.
 */
final class ListTemplatesController extends Controller
{
    public function __construct(private readonly ListTemplatesHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $page = $this->handler->handle(new ListTemplates(
                NotificationsInput::filters($request, ['is_active']),
                NotificationsInput::limit($request),
                NotificationsInput::cursor($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success(['items' => $page->rows, 'next_cursor' => $page->nextCursor]);
    }
}
