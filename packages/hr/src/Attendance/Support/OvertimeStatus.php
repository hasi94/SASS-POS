<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The status of an overtime record (T-041 AC-63 to AC-65, D-21).
 *
 * `cancelled` exists because the unique key (employee, date, type) forces reuse
 * of the one row: a day whose overtime disappears keeps its row, cancelled.
 * `paid` belongs to payroll and is not built.
 */
enum OvertimeStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
