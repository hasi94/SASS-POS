<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTenantPermission;
use App\Http\Requests\NotificationsInput;
use App\Http\Responses\NotificationsRefusals;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Features\ListConsents\ListConsents;
use Flexipos\Notifications\Features\ListConsents\ListConsentsHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/notifications/customers/{customer}/consents` - one page of a customer's consents.
 */
final class ListConsentsController extends Controller
{
    public function __construct(private readonly ListConsentsHandler $handler) {}

    public function __invoke(Request $request, string $customer): JsonResponse
    {
        try {
            $page = $this->handler->handle(new ListConsents(
                $customer,
                NotificationsInput::limit($request),
                NotificationsInput::cursor($request),
                RequireTenantPermission::employeeId($request),
            ));
        } catch (NotificationRefused $refused) {
            return NotificationsRefusals::refused($refused);
        }

        return ApiResponse::success(['items' => $page->rows, 'next_cursor' => $page->nextCursor]);
    }
}
