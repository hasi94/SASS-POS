<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveries;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveriesHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/deliveries` - one page of deliveries, newest first.
 *
 * Whether each row carries its content, or only the masked address, is decided
 * by the handler from the actor's `deliveries.view_content` key, never here.
 */
final class ListDeliveriesController extends Controller
{
    public function __construct(private readonly ListDeliveriesHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $page = $this->handler->handle(new ListDeliveries(
                NotificationsInput::filters($request),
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
