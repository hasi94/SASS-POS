<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The type of an overtime record (T-041 D-19, D-3): only `normal` is built.
 * Holiday, weekend and night types wait for a holiday calendar.
 */
enum OvertimeType: string
{
    case Normal = 'normal';
}
