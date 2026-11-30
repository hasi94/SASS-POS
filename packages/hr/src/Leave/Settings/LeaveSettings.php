<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Settings;

use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Hr\Leave\Support\LeaveLimits;

/**
 * The one setting leave declares, **once** (T-044 AC-12, D-39, D-46, plan
 * Ruling 6).
 *
 * It carries its key, type, default, validation (organization's closed rule
 * vocabulary: `min`, `max`) and whether it syncs to the till. This is the
 * single home of the default and the range: organization's registry sync
 * writes it to `settings_registry`, organization's existing rules validate a
 * value when it is written, and {@see LeavePolicyReader} falls back to this
 * default when the registry row is missing. No operation anywhere holds the
 * number as a literal.
 *
 * The default is the strictest: a request may not start before the branch's
 * current date unless the owner says otherwise (D-13). It does not sync to the
 * till: leave is decided at the server.
 */
final class LeaveSettings
{
    public const MODULE = 'hr';

    public const MAX_BACKDATE_DAYS = 'hr.leave.max_backdate_days';

    /** How many days before the branch's current date a request may start, unless the owner says otherwise (D-13). */
    public const DEFAULT_MAX_BACKDATE_DAYS = 0;

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::MAX_BACKDATE_DAYS,
    ];

    /**
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(
                self::MAX_BACKDATE_DAYS,
                self::MODULE,
                'integer',
                self::DEFAULT_MAX_BACKDATE_DAYS,
                ['min' => 0, 'max' => LeaveLimits::BACKDATE_DAYS_MAX],
                false,
            ),
        ];
    }

    /**
     * The declaration of one key, or null for a key leave does not declare.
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

        if ($declaration === null || ! is_int($value)) {
            return false;
        }

        $rules = $declaration->validation;

        if (isset($rules['min']) && $value < $rules['min']) {
            return false;
        }

        return ! isset($rules['max']) || $value <= $rules['max'];
    }

    private function __construct() {}
}
