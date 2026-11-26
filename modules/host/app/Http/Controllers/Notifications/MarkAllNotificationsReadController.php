<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsRead;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsReadHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/inbox/read-all` - mark every unread notification of the token's own read.
 */
final class MarkAllNotificationsReadController extends Controller
{
    public function __construct(private readonly MarkAllNotificationsReadHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->handler->handle(new MarkAllNotificationsRead(RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success(['marked' => $result->marked]);
    }
}
