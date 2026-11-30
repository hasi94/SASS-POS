<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Settings;

use Flexipos\Contracts\Organization\EffectiveSettings;
use LogicException;

/**
 * Reads the leave setting at a branch (T-044 plan Ruling 6, AC-12, AC-13).
 *
 * **Read before the first write of the transaction that needs it, and never
 * cached** (T-014 Ruling 15: two tenants share a worker). The answer comes from
 * organization's published {@see EffectiveSettings}, which resolves branch,
 * then company, then the registry default.
 *
 * - **A key absent from the answer** (its registry row is missing, as on a
 *   tenant provisioned before this task) takes HR's own declared default from
 *   {@see LeaveSettings}, so leave works before any registry sync.
 * - **A stored value of the wrong type or outside its range fails closed**: a
 *   `LogicException` naming the key and **never the value**, and nothing is
 *   written. Silently substituting the default would move which dates a request
 *   may start on; refusing is the only safe answer.
 */
final class LeavePolicyReader
{
    public function __construct(private readonly EffectiveSettings $settings) {}

    /**
     * How many days before the branch's current date a request may start.
     *
     * @throws LogicException a stored value is of the wrong type or out of range (names the key only)
     */
    public function maxBackdateDays(?string $branchId): int
    {
        $key = LeaveSettings::MAX_BACKDATE_DAYS;
        $stored = $this->settings->valuesAt([$key], $branchId, null);

        if (! array_key_exists($key, $stored) || $stored[$key] === null) {
            return LeaveSettings::DEFAULT_MAX_BACKDATE_DAYS;
        }

        $value = $stored[$key];

        if (! is_int($value) || ! LeaveSettings::accepts($key, $value)) {
            throw new LogicException("The stored value of the setting [{$key}] is of the wrong type or out of range.");
        }

        return $value;
    }
}
