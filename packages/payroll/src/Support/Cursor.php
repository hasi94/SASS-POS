<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;

/**
 * The keyset position of a list ordered by `code, id` (T-048 plan Ruling 5).
 *
 * A list's `next_cursor` is `{after_code, after_id}` and the next call passes the
 * two back; both or neither. Each is shape-checked against the stored form (an
 * upper-case code, an upper-case 26-character id), so a hand-written position is
 * refused rather than guessed at.
 */
final class Cursor
{
    /**
     * @return array{code: string, id: string}|null null when no position was asked for
     *
     * @throws PayrollRefused cursor_invalid
     */
    public static function of(mixed $afterCode, mixed $afterId): ?array
    {
        if ($afterCode === null && $afterId === null) {
            return null;
        }

        $tail = PayrollLimits::CODE - 1;

        if (! is_string($afterCode) || preg_match('/\A[0-9A-Z][0-9A-Z.\-]{0,'.$tail.'}\z/', $afterCode) !== 1
            || ! is_string($afterId) || preg_match('/\A[0-9A-Z]{26}\z/', $afterId) !== 1) {
            throw PayrollRefused::because(PayrollRefusal::CursorInvalid, 'The cursor is not valid for this list.', 'cursor');
        }

        return ['code' => $afterCode, 'id' => $afterId];
    }

    private function __construct() {}
}
