<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Input;

/**
 * The note that must accompany a rejection (T-041 AC-51, AC-64): a string of
 * 3 to 500 characters after trimming. Read from the row by anyone who may view
 * it, and **never copied into an audit row** (AC-73, D-28).
 */
final class DecisionNote
{
    /**
     * @throws HrRefused validation
     */
    public static function parse(mixed $value): string
    {
        $note = (string) Input::text($value, AttendanceLimits::DECISION_NOTE_MAX, true, 'decision_note');

        if (mb_strlen($note) < AttendanceLimits::DECISION_NOTE_MIN) {
            throw HrRefused::validation('decision_note', 'The decision_note must be at least '.AttendanceLimits::DECISION_NOTE_MIN.' characters.');
        }

        return $note;
    }

    private function __construct() {}
}
