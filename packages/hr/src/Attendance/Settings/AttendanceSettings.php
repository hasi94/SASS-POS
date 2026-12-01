<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Settings;

use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Hr\Attendance\Support\BreakPolicy;

/**
 * The eight settings attendance declares, **once** (T-041 AC-12, D-15, D-42,
 * plan Ruling 6).
 *
 * Each carries its key, type, default, validation (organization's closed rule
 * vocabulary: `min`, `max`, `in`) and whether it syncs to the till. This is the
 * single home of every default and range: organization's registry sync writes
 * them to `settings_registry`, organization's existing rules validate a value
 * when it is written, and {@see AttendancePolicyReader} falls back to these
 * defaults when a registry row is missing. No operation anywhere holds one of
 * these numbers as a literal.
 *
 * Only the two device-time bounds sync to the till, so it can refuse an early
 * or stale event itself; the server re-checks every event regardless.
 *
 * The defaults are conventional, not legal advice (D-19); the owner is asked to
 * confirm them.
 */
final class AttendanceSettings
{
    public const MODULE = 'hr';

    public const FUTURE_SKEW_SECONDS = 'hr.attendance.future_skew_seconds';

    public const MAX_OFFLINE_AGE_HOURS = 'hr.attendance.max_offline_age_hours';

    public const MAX_SESSION_HOURS = 'hr.attendance.max_session_hours';

    public const BREAK_POLICY = 'hr.attendance.break_policy';

    public const DEFAULT_FULL_DAY_MINUTES = 'hr.attendance.default_full_day_minutes';

    public const DEFAULT_HALF_DAY_MINUTES = 'hr.attendance.default_half_day_minutes';

    public const DEFAULT_OVERTIME_AFTER_MINUTES = 'hr.attendance.default_overtime_after_minutes';

    public const RATE_MULTIPLIER_NORMAL = 'hr.overtime.rate_multiplier_normal';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::FUTURE_SKEW_SECONDS,
        self::MAX_OFFLINE_AGE_HOURS,
        self::MAX_SESSION_HOURS,
        self::BREAK_POLICY,
        self::DEFAULT_FULL_DAY_MINUTES,
        self::DEFAULT_HALF_DAY_MINUTES,
        self::DEFAULT_OVERTIME_AFTER_MINUTES,
        self::RATE_MULTIPLIER_NORMAL,
    ];

    /**
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FUTURE_SKEW_SECONDS, self::MODULE, 'integer', 300, ['min' => 0, 'max' => 3600], true),
            new SettingDeclaration(self::MAX_OFFLINE_AGE_HOURS, self::MODULE, 'integer', 168, ['min' => 1, 'max' => 720], true),
            new SettingDeclaration(self::MAX_SESSION_HOURS, self::MODULE, 'integer', 16, ['min' => 1, 'max' => 48], false),
            new SettingDeclaration(
                self::BREAK_POLICY,
                self::MODULE,
                'string',
                BreakPolicy::RecordedOnly->value,
                ['in' => array_map(static fn (BreakPolicy $policy): string => $policy->value, BreakPolicy::cases())],
                false,
            ),
            new SettingDeclaration(self::DEFAULT_FULL_DAY_MINUTES, self::MODULE, 'integer', 480, ['min' => 1, 'max' => 1440], false),
            new SettingDeclaration(self::DEFAULT_HALF_DAY_MINUTES, self::MODULE, 'integer', 240, ['min' => 1, 'max' => 1440], false),
            new SettingDeclaration(self::DEFAULT_OVERTIME_AFTER_MINUTES, self::MODULE, 'integer', 480, ['min' => 0, 'max' => 1440], false),
            new SettingDeclaration(self::RATE_MULTIPLIER_NORMAL, self::MODULE, 'number', 1.5, ['min' => 1, 'max' => 10], false),
        ];
    }

    /**
     * The declaration of one key, or null for a key HR does not declare.
     */
    public static function declarationOf(string $key): ?SettingDeclaration
    {
        foreach (self::declarations() as $declaration) {
            if ($declaration->key === $key) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * Whether a value is acceptable for a key: the declared type and range.
     *
     * The read side's own check, used to fail closed on a stored value that is
     * wrong. The write side's validation is organization's, from the same
     * declaration; this method restates no number, it reads the declaration.
     */
    public static function accepts(string $key, mixed $value): bool
    {
        $declaration = self::declarationOf($key);

        if ($declaration === null) {
            return false;
        }

        $typeMatches = match ($declaration->type) {
            'integer' => is_int($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            default => is_array($value),
        };

        if (! $typeMatches) {
            return false;
        }

        $rules = $declaration->validation;

        if ((is_int($value) || is_float($value)) && isset($rules['min']) && $value < $rules['min']) {
            return false;
        }

        if ((is_int($value) || is_float($value)) && isset($rules['max']) && $value > $rules['max']) {
            return false;
        }

        return ! isset($rules['in']) || in_array($value, (array) $rules['in'], true);
    }

    private function __construct() {}
}
