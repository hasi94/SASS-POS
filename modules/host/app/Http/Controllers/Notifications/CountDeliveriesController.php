<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveries;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveriesHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/delivery-counts` - delivery counts by status for a range.
 *
 * Its own path, not `/deliveries/counts`, so `/deliveries/{delivery}` can
 * never capture it.
 */
final class CountDeliveriesController extends Controller
{
    public function __construct(private readonly CountDeliveriesHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $counts = $this->handler->handle(new CountDeliveries(
                NotificationsInput::filters($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success($counts);
    }
}
