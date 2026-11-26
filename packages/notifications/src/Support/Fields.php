<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;

/**
 * Which keys a request body may carry (T-040 AC-22, AC-35, AC-118).
 *
 * A key outside the allowed set refuses the **whole** request and every
 * offender is named in the one refusal: ignoring an unknown key lets a caller
 * believe something was set.
 */
final class Fields
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $allowed
     * @param  NotificationRefusal  $reason  what a plain offending key is refused as
     * @param  list<string>  $notUpdatable  keys that have their own operation: when any of them is
     *                                      among the offenders the refusal is `not_updatable_here`
     *                                      (one door per rule, AC-118), still naming every offender
     *
     * @throws NotificationRefused naming every offending key
     */
    public static function only(
        array $body,
        array $allowed,
        NotificationRefusal $reason = NotificationRefusal::Validation,
        array $notUpdatable = [],
    ): void {
        $offending = [];

        foreach (array_keys($body) as $key) {
            $key = (string) $key;

            if (! in_array($key, $allowed, true)) {
                $offending[] = $key;
            }
        }

        if ($offending === []) {
            return;
        }

        if (array_intersect($offending, $notUpdatable) !== []) {
            $reason = NotificationRefusal::NotUpdatableHere;
        }

        throw NotificationRefused::because(
            $reason,
            'These fields are not accepted here: '.implode(', ', $offending).'.',
            null,
            ['fields' => $offending],
        );
    }
}
