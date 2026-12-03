<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Settings;

use Flexipos\Contracts\Organization\EffectiveSettings;
use LogicException;

/**
 * Reads the one payroll setting, the number of decimal places every calculated
 * amount is rounded to (T-048 AC-6, D-8, D-46; T-050 plan Ruling 3, AC-58.a).
 *
 * One call of organization's published {@see EffectiveSettings} per read, at
 * company scope, and **never cached** (T-014 Ruling 15: two tenants share a
 * worker, and a cached value would carry one tenant's setting into another's
 * calculation). The calculation calls it once, after the assignment in force is
 * found.
 *
 * - **A key absent from the answer**, or stored as null, takes the declared
 *   default (2), so a tenant provisioned before the registry sync still
 *   calculates.
 * - **A stored value of the wrong type or outside its range fails closed**: a
 *   `LogicException` naming the key and never the value. Substituting the
 *   default would silently move every figure, so refusing is the only safe
 *   answer.
 */
final class RoundingPlacesReader
{
    public function __construct(private readonly EffectiveSettings $settings) {}

    /**
     * @throws LogicException a stored value is of the wrong type or out of range (names the key only)
     */
    public function read(): int
    {
        $key = PayrollSettings::ROUNDING_PLACES;
        $stored = $this->settings->valuesAt([$key], null, null);

        if (! array_key_exists($key, $stored) || $stored[$key] === null) {
            return PayrollSettings::DEFAULT_ROUNDING_PLACES;
        }

        $value = $stored[$key];

        if (! is_int($value) || ! PayrollSettings::accepts($key, $value)) {
            throw new LogicException("The stored value of the setting [{$key}] is of the wrong type or out of range.");
        }

        return $value;
    }
}
