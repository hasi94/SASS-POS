<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotifications;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotificationsHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/inbox` - the token's own notifications, newest first.
 *
 * The actor is the token's employee and nothing in the request can name
 * another. `unread` is read from the query string: `1` or `true`, `0` or
 * `false` (C-25); anything else reaches the handler unchanged and is refused.
 */
final class ListMyNotificationsController extends Controller
{
    public function __construct(private readonly ListMyNotificationsHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->handler->handle(new ListMyNotifications(
                NotificationsInput::flag($request->query('unread')),
                NotificationsInput::limit($request),
                NotificationsInput::cursor($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success([
            'items' => $result->items,
            'next_cursor' => $result->nextCursor,
            'unread_total' => $result->unreadTotal,
        ]);
    }
}
