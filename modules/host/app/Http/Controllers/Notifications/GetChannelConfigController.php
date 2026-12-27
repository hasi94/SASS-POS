<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfig;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/channel-configs/{config}` - one configuration, never its credentials.
 */
final class GetChannelConfigController extends Controller
{
    public function __construct(private readonly GetChannelConfigHandler $handler) {}

    public function __invoke(Request $request, string $config): JsonResponse
    {
        try {
            $view = $this->handler->handle(new GetChannelConfig($config, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success($view);
    }
}
