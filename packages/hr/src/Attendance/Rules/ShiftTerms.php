<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use InvalidArgumentException;

/**
 * The part of a shift the day figures need (T-041 AC-16, AC-56, AC-57, AC-59):
 * its wall-clock window, its break and grace, and its three thresholds.
 *
 * A value read from a `shifts` row, so it accepts the forms the engine returns
 * (`HH:MM:SS` for a `TIME`, a decimal string such as `4.0000` for hours) and
 * keeps the canonical ones: `HH:MM`, and hours as the string it was given.
 * `overtimeAfterMinutes` is null for "this shift accrues no overtime" (D-37).
 * Hours stay strings so no float ever reaches a threshold.
 */
final readonly class ShiftTerms
{
    public string $startTime;

    public string $endTime;

    public function __construct(
        string $startTime,
        string $endTime,
        public bool $crossesMidnight,
        public int $breakMinutes,
        public int $graceMinutes,
        public string $halfDayHours,
        public string $fullDayHours,
        public ?int $overtimeAfterMinutes,
        public ?string $id = null,
    ) {
        $this->startTime = self::time($startTime);
        $this->endTime = self::time($endTime);

        if ($breakMinutes < 0 || $graceMinutes < 0 || ($overtimeAfterMinutes !== null && $overtimeAfterMinutes < 0)) {
            throw new InvalidArgumentException('A shift minute count must not be negative.');
        }
    }

    /**
     * `HH:MM` from `HH:MM` or `HH:MM:SS`.
     */
    private static function time(string $value): string
    {
        if (preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::00)?\z/', $value) !== 1) {
            throw new InvalidArgumentException('A shift time must be HH:MM on a 24-hour clock.');
        }

        return substr($value, 0, 5);
    }
}
