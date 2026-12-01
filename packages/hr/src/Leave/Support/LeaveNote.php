<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Input;

/**
 * A free-text note on a leave decision, a cancellation or a ledger entry
 * (T-044 AC-23, AC-49, AC-50, AC-52): 3 to 500 characters after trimming.
 *
 * Counted in characters, trimmed, a control character refused (the shared
 * {@see Input::text()} rules). **A blank or too-short value is refused, never
 * silently dropped**: an optional note may be absent (`null`), but one that is
 * present must meet the minimum. No refusal echoes the text, because a note may
 * say why somebody is away.
 */
final class LeaveNote
{
    /**
     * @throws HrRefused validation naming `$field`
     */
    public static function parse(mixed $value, string $field, bool $required): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        $text = (string) Input::text($value, LeaveLimits::NOTE_MAX, true, $field);

        if (mb_strlen($text) < LeaveLimits::NOTE_MIN) {
            throw HrRefused::validation($field, 'The '.$field.' must be at least '.LeaveLimits::NOTE_MIN.' characters.');
        }

        return $text;
    }

    private function __construct() {}
}
