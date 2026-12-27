<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * The size of one page of a list (T-040 AC-37, AC-91).
 *
 * **Refused, never clamped** (the T-032 F-13 precedent): a client that asks
 * for 101 learns that 101 is not allowed instead of silently getting 100.
 * The default and the maximum are configuration, read through
 * {@see NotificationsSettings}, so each is range-checked where it is used.
 */
final class PageSize
{
    /**
     * @throws NotificationRefused page_size_invalid
     */
    public static function resolve(mixed $limit, NotificationsSettings $settings): int
    {
        if ($limit === null) {
            return $settings->int('page_size');
        }

        if (! is_int($limit) || $limit < 1 || $limit > $settings->int('max_page_size')) {
            throw NotificationRefused::because(
                NotificationRefusal::PageSizeInvalid,
                'The limit must be a whole number from 1 to '.$settings->int('max_page_size').'.',
                'limit',
            );
        }

        return $limit;
    }
}
