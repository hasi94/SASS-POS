<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;

/**
 * The third-person rule, pure (T-044 AC-22, AC-24, AC-47, AC-52; the T-041
 * correction rule, D-12).
 *
 * A decision (approve, reject, revoke) or a grant or an adjustment is made by
 * somebody who is **neither the employee concerned nor the one who filed the
 * request**: nobody decides their own leave, and nobody grants themselves a
 * balance. A grant and an adjustment name no requester, so only the employee is
 * judged for them.
 *
 * Ids are compared upper-cased, the form every id is stored in.
 */
final class ThirdPerson
{
    /**
     * Whether the actor is the employee or, when there is one, the requester.
     */
    public static function refuses(string $actorId, string $employeeId, ?string $requestedBy = null): bool
    {
        $actor = strtoupper($actorId);

        return $actor === strtoupper($employeeId)
            || ($requestedBy !== null && $actor === strtoupper($requestedBy));
    }

    /**
     * @throws HrRefused self_approval
     */
    public static function assert(string $actorId, string $employeeId, ?string $requestedBy = null): void
    {
        if (self::refuses($actorId, $employeeId, $requestedBy)) {
            throw HrRefused::because(
                HrRefusal::SelfApproval,
                'The person acting may not be the employee concerned or the one who filed the request.',
            );
        }
    }

    private function __construct() {}
}
