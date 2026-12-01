<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RequestCorrection;

/**
 * The correction that was requested (T-041 AC-47): its id, `pending`.
 */
final readonly class RequestCorrectionResult
{
    public function __construct(
        public string $id,
        public string $status,
    ) {}
}
