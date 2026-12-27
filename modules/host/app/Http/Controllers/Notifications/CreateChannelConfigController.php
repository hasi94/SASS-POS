<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/channel-configs` - a channel configuration.
 *
 * The body is read whole and handed to the slice, which refuses the fields the
 * operation does not take. Credentials in the body are sealed by the slice and
 * are never part of the response.
 */
final class CreateChannelConfigController extends Controller
{
    public function __construct(private readonly CreateChannelConfigHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->handler->handle(new CreateChannelConfig(
                NotificationsInput::fields($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::created(['id' => $result->configId]);
    }
}
