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
 * a row stored at another branch than the one stated is `not_permitted`, the
 * same refusal a missing permission gives: the caller must not learn that a row
 * exists at a branch they did not name. The refusal carries the key and
 * nothing finer.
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
