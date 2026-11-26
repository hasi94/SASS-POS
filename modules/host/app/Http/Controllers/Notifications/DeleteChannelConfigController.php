<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfig;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfigHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /api/v1/notifications/channel-configs/{config}` - remove an inactive configuration.
 *
 * An active configuration is refused `config_active`; the slice decides.
 */
final class DeleteChannelConfigController extends Controller
{
    public function __construct(private readonly DeleteChannelConfigHandler $handler) {}

    public function __invoke(Request $request, string $config): JsonResponse
    {
        try {
            $this->handler->handle(new DeleteChannelConfig($config, RequireTenantPermission::employeeId($request)));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success();
    }
}
