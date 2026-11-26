<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\GetDelivery\GetDelivery;
use Flexipos\Notifications\Features\GetDelivery\GetDeliveryHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/deliveries/{delivery}` - one delivery.
 *
 * The id is converted from its URL string (C-25) and anything that is not a
 * whole number reaches the handler unchanged, so it is refused `validation`
 * naming `delivery_id` rather than answered 404 by the router.
 */
final class GetDeliveryController extends Controller
{
    public function __construct(private readonly GetDeliveryHandler $handler) {}

    public function __invoke(Request $request, string $delivery): JsonResponse
    {
        try {
            $view = $this->handler->handle(new GetDelivery(
                NotificationsInput::integer($delivery),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success($view);
    }
}
