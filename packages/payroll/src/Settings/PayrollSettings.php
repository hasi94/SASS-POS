<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Settings;

use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * The one setting payroll declares (T-048 AC-6, D-8): how many decimal places
 * every calculated amount is rounded to.
 *
 * Declared here; organization's registry sync writes `settings_registry` and
 * validates writes against `min` and `max`. This package never writes it. The
 * pure calculation takes the value as an argument; the reader that fetches it
 * once per calculation is T-050's.
 */
final class PayrollSettings
{
    public const MODULE = 'payroll';

    public const ROUNDING_PLACES = 'payroll.rounding_places';

    public const DEFAULT_ROUNDING_PLACES = 2;

    /** @var list<string> */
    public const KEYS = [self::ROUNDING_PLACES];

    /**
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(
                self::ROUNDING_PLACES,
                self::MODULE,
                'integer',
                self::DEFAULT_ROUNDING_PLACES,
                ['min' => 0, 'max' => PayrollLimits::MAX_PLACES],
                false,
            ),
        ];
    }

    /**
     * Whether a value is acceptable for a declared key, by the declaration's own rules.
     */
    public static function accepts(string $key, mixed $value): bool
    {
        foreach (self::declarations() as $declaration) {
            if ($declaration->key !== $key) {
                continue;
            }

            if (! is_int($value)) {
                return false;
            }

            $rules = $declaration->validation;

            if (isset($rules['min']) && $value < $rules['min']) {
                return false;
            }

            return ! isset($rules['max']) || $value <= $rules['max'];
        }

        return false;
    }

    private function __construct() {}
}
