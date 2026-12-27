<?php

declare(strict_types=1);

namespace Flexipos\Hr\Support;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;

/**
 * The refusals more than one HR slice raises, built in one place so every
 * door gives the same reason, field and message (T-038 AC-24, AC-25, AC-37).
 *
 * Messages name the subject and never a submitted value (Ruling 8).
 */
final class Refusals
{
    /**
     * The target is absent or soft-deleted. The message does not say which.
     */
    public static function notFound(string $subject, string $field): HrRefused
    {
        return HrRefused::because(HrRefusal::NotFound, "The {$subject} does not exist or has been deleted.", $field);
    }

    /**
     * A referenced row (a parent, a head, a branch, a department) names
     * nothing live.
     */
    public static function referenceNotFound(string $subject, string $field): HrRefused
    {
        return HrRefused::because(HrRefusal::ReferenceNotFound, "The {$subject} does not exist.", $field);
    }

    public static function referenceInactive(string $subject, string $field): HrRefused
    {
        return HrRefused::because(HrRefusal::ReferenceInactive, "The {$subject} is inactive.", $field);
    }

    /**
     * Something live still points at the row: the kinds and counts are the
     * caller's way to find them.
     *
     * @param  array<string, int>  $kinds
     */
    public static function inUse(string $subject, array $kinds): HrRefused
    {
        $named = [];

        foreach ($kinds as $kind => $count) {
            $named[] = "{$kind} ({$count})";
        }

        return HrRefused::because(
            HrRefusal::InUse,
            "The {$subject} is still referenced by: ".implode(', ', $named).'.',
            null,
            ['referrers' => $kinds],
        );
    }
}
