<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;

/**
 * The page size of a list: an integer from 1 to 200, 50 when not asked (AC-24).
 */
final class PageSize
{
    /**
     * @throws PayrollRefused page_size_invalid
     */
    public static function of(mixed $asked): int
    {
        if ($asked === null) {
            return PayrollLimits::PAGE_DEFAULT;
        }

        if (! is_int($asked) || $asked < 1 || $asked > PayrollLimits::PAGE_MAX) {
            throw PayrollRefused::because(
                PayrollRefusal::PageSizeInvalid,
                'The page size must be an integer from 1 to '.PayrollLimits::PAGE_MAX.'.',
                'page_size',
            );
        }

        return $asked;
    }

    private function __construct() {}
}
