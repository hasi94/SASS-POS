<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\LeaveDays;

/**
 * One date a request counts, with its quantity: a whole day (1.0000) or a half
 * day (0.5000) (T-044 AC-34 to AC-36, D-10).
 *
 * Written once into `leave_request_days` when the request is made and never
 * changed. A date that counts nothing has no `CountedDay`.
 */
final readonly class CountedDay
{
    public function __construct(
        public string $date,
        public LeaveDays $quantity,
    ) {}
}
