<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa\Support;

use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\LineSource;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Salaries\PayFrequency;

/**
 * The vectors of `fixtures/core-vectors.json` and the core input each one describes (QA T-048).
 *
 * The file was produced by an independent script (exact rational arithmetic, its own half-away-from-zero
 * rounding, written from the spec and not from the PHP); each vector holds the input and either every
 * expected figure or the name of the first figure that is too large.
 */
final class QaVectors
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $vectors = json_decode((string) file_get_contents(dirname(__DIR__).'/fixtures/core-vectors.json'), true, 512, JSON_THROW_ON_ERROR);

        return $vectors;
    }

    /**
     * @param  array<string, mixed>  $vector
     */
    public static function input(array $vector, bool $reverse = false): CalculationInput
    {
        $lines = [];

        foreach ($vector['lines'] as $line) {
            $isFixed = $line['calc'] === 'fixed';
            $lines[] = new CalculationLine(
                str_pad(bin2hex($line['code']), 26, '0'),
                $line['code'],
                'Name '.$line['code'],
                ComponentKind::from($line['kind']),
                CalculationMethod::from($line['calc']),
                $line['taxable'],
                LineSource::Structure,
                $isFixed ? $line['value'] : null,
                $isFixed ? null : $line['value'],
            );
        }

        if ($reverse) {
            $lines = array_reverse($lines);
        }

        return new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, $vector['basic'], $vector['places'], $lines);
    }

    private function __construct() {}
}
