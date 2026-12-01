<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfig;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/channel-configs/{config}/deactivate` - switch a configuration off.
 */
final class DeactivateChannelConfigController extends Controller
{
    public function __construct(private readonly DeactivateChannelConfigHandler $handler) {}

    public function __invoke(Request $request, string $config): JsonResponse
    {
        try {
            $this->handler->handle(new DeactivateChannelConfig($config, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
