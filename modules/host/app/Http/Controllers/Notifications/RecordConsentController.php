<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\RecordConsent\RecordConsent;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v1/notifications/customers/{customer}/consents` - record a consent decision.
 */
final class RecordConsentController extends Controller
{
    public function __construct(private readonly RecordConsentHandler $handler) {}

    public function __invoke(Request $request, string $customer): JsonResponse
    {
        try {
            $result = $this->handler->handle(new RecordConsent(
                $customer,
                NotificationsInput::fields($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::created(['id' => $result->consentId]);
    }
}
