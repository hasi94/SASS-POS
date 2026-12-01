<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The status of an attendance correction (T-041 AC-47 to AC-51): pending until
 * a second person decides, or its requester cancels.
 */
enum CorrectionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
