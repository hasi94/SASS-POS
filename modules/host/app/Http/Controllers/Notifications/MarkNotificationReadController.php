<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationRead;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationReadHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/inbox/{notification}/read` - mark one of the token's own notifications read.
 *
 * Another employee's notification, and one that does not exist, are the same
 * `not_found`, so existence is not disclosed.
 */
final class MarkNotificationReadController extends Controller
{
    public function __construct(private readonly MarkNotificationReadHandler $handler) {}

    public function __invoke(Request $request, string $notification): JsonResponse
    {
        try {
            $result = $this->handler->handle(new MarkNotificationRead($notification, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success(['notification' => $result->notification, 'changed' => $result->changed]);
    }
}
