<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /api/v1/notifications/channel-configs/{config}` - change a configuration.
 *
 * The body is read whole, so a field the slice does not take is refused rather
 * than silently ignored.
 */
final class UpdateChannelConfigController extends Controller
{
    public function __construct(private readonly UpdateChannelConfigHandler $handler) {}

    public function __invoke(Request $request, string $config): JsonResponse
    {
        try {
            $this->handler->handle(new UpdateChannelConfig(
                $config,
                NotificationsInput::fields($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
