<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

/**
 * The status of a leave request (T-044 AC-28, AC-46 to AC-52, D-15).
 *
 * Stored as `leave_requests.status`. A request stays `pending` until decided;
 * `approved` leave can later be `cancelled` (by the requester or the employee,
 * before it starts) or revoked (by an approver, any time), which is also
 * `cancelled`. A withdrawn pending request is `cancelled` too (D-15).
 */
enum RequestStatus: string
{
    case Pending = 'pending';

    case Approved = 'approved';

    case Rejected = 'rejected';

    case Cancelled = 'cancelled';

    /** An "active" request is one that still holds the dates: pending or approved (AC-37). */
    public function isActive(): bool
    {
        return $this === self::Pending || $this === self::Approved;
    }
}
