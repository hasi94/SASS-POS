<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

/**
 * The bounds the payroll package enforces (T-048 plan Ruling 3).
 *
 * The three string widths are the column widths of the migrations
 * (`PayrollWidthsTest` pins each against its column).
 */
final class PayrollLimits
{
    public const CODE = 20;

    public const NAME = 150;

    public const DESCRIPTION = 500;

    public const REASON = 200;

    public const SEARCH = 100;

    public const MAX_LINES = 50;

    public const PAGE_DEFAULT = 50;

    public const PAGE_MAX = 200;

    public const DATE_MIN = '2000-01-01';

    public const DATE_MAX = '2099-12-31';

    public const TRANSACTION_ATTEMPTS = 2;

    public const MAX_PLACES = 4;

    private function __construct() {}
}
