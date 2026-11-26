<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\RetryDelivery\RetryDelivery;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/deliveries/{delivery}/retry` - queue a failed delivery again.
 *
 * It sends nothing itself: the slice moves the row back to `queued` and writes
 * the outbox event the consumer picks up.
 */
final class RetryDeliveryController extends Controller
{
    public function __construct(private readonly RetryDeliveryHandler $handler) {}

    public function __invoke(Request $request, string $delivery): JsonResponse
    {
        try {
            $result = $this->handler->handle(new RetryDelivery(
                NotificationsInput::integer($delivery),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success(['delivery_id' => $result->deliveryId, 'ref' => $result->ref]);
    }
}
