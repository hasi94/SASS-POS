<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Api\ApiResponse;
use Flexipos\Notifications\Registry\NotificationsErrorCodes;
use Illuminate\Http\JsonResponse;

/**
 * A notification refusal as the T-021 envelope (T-040b C-23, Q-2).
 *
 * The code on the wire is `notifications.<reason>`, the status is the one the
 * package declared for that reason, and `detail` is the **catalogue message**
 * (passing no detail makes `ApiResponse` use it), never the exception's own
 * message and never the refusal's `context`: the exception message is for an
 * operator's log, and a context such as `secret_in_settings`' key names is not
 * for a client (Q-5, FP-489). Only the field name is carried, because it tells
 * a caller which input to correct and echoes nothing they sent.
 */
final class NotificationsRefusals
{
    public static function refused(NotificationRefused $refused): JsonResponse
    {
        return ApiResponse::failure(NotificationsErrorCodes::codeFor($refused->reason), null, $refused->field);
    }
}
