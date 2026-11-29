<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;

/**
 * The branch a decision names against the branch the row is at (T-041 AC-49,
 * AC-51, AC-64, D-44).
 *
 * A decision (approve, reject, cancel) states a `branch_id` and the permission
 * is asked there **before any attendance table is read**. Once the row is read,
 * the spec's two answers differ: an id that names no row is `not_found`, and a
 * row stored at another branch than the one stated is `not_permitted`, the same
 * refusal a missing permission gives. So a holder of the key at the stated
 * branch can tell the two apart (the spec asks for that, AC-49, AC-51, AC-64);
 * what the refusal never does is name the row's own branch: it carries the key
 * and nothing finer.
 */
final class StatedBranch
{
    /**
     * @throws HrRefused not_permitted
     */
    public static function assertSame(string $rowBranchId, string $statedBranchId, string $key): void
    {
        if (strtoupper($rowBranchId) === strtoupper($statedBranchId)) {
            return;
        }

        throw self::notPermitted($key);
    }

    /**
     * The refusal a missing permission gives, for a refusal that is the same
     * answer for a different reason (a row at another branch, a cancel by
     * someone who is not the requester): the caller learns the key and nothing finer.
     */
    public static function notPermitted(string $key): HrRefused
    {
        return HrRefused::because(
            HrRefusal::NotPermitted,
            "The permission [{$key}] is required.",
            null,
            ['permission' => $key],
        );
    }

    private function __construct() {}
}
