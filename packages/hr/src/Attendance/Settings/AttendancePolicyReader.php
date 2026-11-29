<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Settings;

use Flexipos\Contracts\Organization\EffectiveSettings;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use LogicException;

/**
 * Reads the eight attendance settings at a place and returns them as one typed
 * {@see AttendancePolicy} (T-041 plan Ruling 6, AC-12, AC-13).
 *
 * **Read before the first write of the transaction that needs it, and never
 * cached** (T-014 Ruling 15: two tenants share a worker). The answer comes from
 * organization's published {@see EffectiveSettings}, which resolves terminal,
 * then branch, then company, then the registry default.
 *
 * - **A key absent from the answer** (its registry row is missing, as on a
 *   tenant provisioned before this task) takes HR's own declared default from
 *   {@see AttendanceSettings}, so attendance works before any registry sync.
 * - **A stored value of the wrong type or outside its range fails closed**: a
 *   `LogicException` naming the key and **never the value**, and nothing is
 *   written. Silently substituting the default would move pay on a corrupt
 *   row; refusing is the only safe answer.
 */
final class AttendancePolicyReader
{
    public function __construct(private readonly EffectiveSettings $settings) {}

    /**
     * @throws LogicException a stored value is of the wrong type or out of range (names the key only)
     */
    public function at(?string $branchId, ?string $terminalId = null): AttendancePolicy
    {
        $stored = $this->settings->valuesAt(AttendanceSettings::KEYS, $branchId, $terminalId);

        /** @var array<string, mixed> $values */
        $values = [];

        foreach (AttendanceSettings::declarations() as $declaration) {
            $key = $declaration->key;

            if (! array_key_exists($key, $stored) || $stored[$key] === null) {
                $values[$key] = $declaration->default;

                continue;
            }

            if (! AttendanceSettings::accepts($key, $stored[$key])) {
                throw new LogicException("The stored value of the setting [{$key}] is of the wrong type or out of range.");
            }

            $values[$key] = $stored[$key];
        }

        $breakPolicy = BreakPolicy::tryFrom((string) $values[AttendanceSettings::BREAK_POLICY]);

        if ($breakPolicy === null) {
            throw new LogicException('The stored value of the setting ['.AttendanceSettings::BREAK_POLICY.'] is of the wrong type or out of range.');
        }

        return new AttendancePolicy(
            (int) $values[AttendanceSettings::FUTURE_SKEW_SECONDS],
            (int) $values[AttendanceSettings::MAX_OFFLINE_AGE_HOURS],
            (int) $values[AttendanceSettings::MAX_SESSION_HOURS],
            $breakPolicy,
            (int) $values[AttendanceSettings::DEFAULT_FULL_DAY_MINUTES],
            (int) $values[AttendanceSettings::DEFAULT_HALF_DAY_MINUTES],
            (int) $values[AttendanceSettings::DEFAULT_OVERTIME_AFTER_MINUTES],
            $values[AttendanceSettings::RATE_MULTIPLIER_NORMAL],
        );
    }
}
