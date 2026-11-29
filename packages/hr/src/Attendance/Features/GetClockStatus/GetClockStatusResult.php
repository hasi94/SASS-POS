<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetClockStatus;

/**
 * An employee's clock state (T-041 AC-41): `out`, `in` or `on_break`, and for an
 * open session its start (`YYYY-MM-DDTHH:MM:SS.mmmZ`), branch, business date and
 * whether it is stale now. All five session fields are null or false when the
 * employee is out.
 */
final readonly class GetClockStatusResult
{
    public function __construct(
        public string $state,
        public ?string $since,
        public ?string $branchId,
        public bool $stale,
        public ?string $businessDate,
    ) {}
}
