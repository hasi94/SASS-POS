<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigs;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigsHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/channel-configs` - one page of channel configurations.
 */
final class ListChannelConfigsController extends Controller
{
    public function __construct(private readonly ListChannelConfigsHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $page = $this->handler->handle(new ListChannelConfigs(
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
