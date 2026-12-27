<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfig;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/channel-configs/{config}/activate` - make a configuration the active one for its channel.
 */
final class ActivateChannelConfigController extends Controller
{
    public function __construct(private readonly ActivateChannelConfigHandler $handler) {}

    public function __invoke(Request $request, string $config): JsonResponse
    {
        try {
            $this->handler->handle(new ActivateChannelConfig($config, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
