<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\CreateShift;

/**
 * The id of the shift a {@see CreateShiftHandler} created.
 */
final readonly class CreateShiftResult
{
    public function __construct(public string $shiftId) {}
}
