<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * The pay-lock seam (T-048 AC-32, AC-87, D-13; T-050 plan Ruling 4, R-8 / D-61):
 * whether a day is already consumed by a locked pay period, so that a salary row
 * dated on it would rewrite a figure already paid.
 *
 * Both salary writes ask it inside their transaction, after the employee locks
 * and the backdating check and before the `no_change` check, with the request's
 * `effective_from`. True is `day_locked`. The default binding ({@see NoPayLock})
 * answers no; FP-281 rebinds this interface to its own class and neither handler
 * is edited.
 *
 * **For the implementer (Ruling 2 item 7):** the question is asked after the
 * employee row locks, so an implementation must read plainly. Its own writer
 * that locks a period must take the period's employee rows first, exclusively
 * and in ascending id order (HR's `lockEach` shape), or it can form a cycle with
 * these writes.
 */
interface PayLock
{
    public function isLocked(string $employeeId, string $date): bool;
}
