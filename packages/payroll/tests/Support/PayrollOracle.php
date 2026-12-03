<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

/**
 * The independent reference calculation (T-048 plan step C3, AC-44, AC-46,
 * AC-47).
 *
 * **It never calls `Flexipos\Payroll\Calculation`**, and it shares no
 * arithmetic with it: every value is an integer string scaled by 10^4 and the
 * arithmetic is bcmath on those integer strings (scale 0). Rounding is written
 * from the definition: add half a unit of the last kept place to the magnitude
 * and truncate, then restore the sign (half up, ties away from zero). The sort
 * is its own insertion sort on `strcmp`.
 *
 * Input lines: `['code' =>, 'kind' => 'earning'|'deduction', 'calculation' =>,
 * 'taxable' => bool, 'amount' => ?string, 'percent' => ?string]`.
 */
final class PayrollOracle
{
    /** Exact halves met while rounding: the ties the tests plant must show up here. */
    public int $ties = 0;

    /** Lines calculated. */
    public int $lines = 0;

    /**
     * @param  list<array{code: string, kind: string, calculation: string, taxable: bool, amount: ?string, percent: ?string}>  $lines
     * @return array{basic: string, earnings_total: string, gross: string, taxable_gross: string, deductions_total: string, net: string, net_negative: bool, lines: list<array{code: string, percent: ?string, base_amount: ?string, amount: string}>}
     */
    public function calculate(string $basicSalary, int $places, array $lines): array
    {
        $earnings = [];
        $deductions = [];

        foreach ($lines as $line) {
            if ($line['kind'] === 'earning') {
                $earnings[] = $line;
            } else {
                $deductions[] = $line;
            }
        }

        $earnings = $this->sorted($earnings);
        $deductions = $this->sorted($deductions);

        $basic = $this->round($this->scaled($basicSalary), 4, $places);
        $earningsTotal = '0';
        $taxableEarnings = '0';
        $out = [];

        foreach ($earnings as $line) {
            [$amount, $percent, $base] = $this->amountOf($line, $basic, null, null, $places);
            $earningsTotal = bcadd($earningsTotal, $amount, 0);

            if ($line['taxable']) {
                $taxableEarnings = bcadd($taxableEarnings, $amount, 0);
            }

            $out[] = ['code' => $line['code'], 'percent' => $percent, 'base_amount' => $base, 'amount' => $this->text($amount)];
            $this->lines++;
        }

        $gross = bcadd($basic, $earningsTotal, 0);
        $taxableGross = bcadd($basic, $taxableEarnings, 0);
        $deductionsTotal = '0';

        foreach ($deductions as $line) {
            [$amount, $percent, $base] = $this->amountOf($line, $basic, $gross, $taxableGross, $places);
            $deductionsTotal = bcadd($deductionsTotal, $amount, 0);
            $out[] = ['code' => $line['code'], 'percent' => $percent, 'base_amount' => $base, 'amount' => $this->text($amount)];
            $this->lines++;
        }

        $net = bcsub($gross, $deductionsTotal, 0);

        return [
            'basic' => $this->text($basic),
            'earnings_total' => $this->text($earningsTotal),
            'gross' => $this->text($gross),
            'taxable_gross' => $this->text($taxableGross),
            'deductions_total' => $this->text($deductionsTotal),
            'net' => $this->text($net),
            'net_negative' => bccomp($net, '0', 0) < 0,
            'lines' => $out,
        ];
    }

    /**
     * @param  array{code: string, kind: string, calculation: string, taxable: bool, amount: ?string, percent: ?string}  $line
     * @return array{0: string, 1: ?string, 2: ?string} the amount (scaled), the percent text, the base text
     */
    private function amountOf(array $line, string $basic, ?string $gross, ?string $taxableGross, int $places): array
    {
        if ($line['calculation'] === 'fixed') {
            return [$this->round($this->scaled((string) $line['amount']), 4, $places), null, null];
        }

        $base = match ($line['calculation']) {
            'percent_of_basic' => $basic,
            'percent_of_gross' => (string) $gross,
            default => (string) $taxableGross,
        };

        // base (x 10^4) times percent (x 10^4) over 100: the exact value is that product over 10^10.
        $product = bcmul($base, $this->scaled((string) $line['percent']), 0);

        return [$this->round($product, 10, $places), $this->text($this->scaled((string) $line['percent'])), $this->text($base)];
    }

    /**
     * Round `$numerator / 10^$k` to `$places` decimals, half up away from zero, and give it scaled by 10^4.
     */
    private function round(string $numerator, int $k, int $places): string
    {
        if ($k <= $places) {
            return bcmul($numerator, bcpow('10', (string) (4 - $k), 0), 0);
        }

        $unit = bcpow('10', (string) ($k - $places), 0);
        $half = bcdiv($unit, '2', 0);
        $negative = bccomp($numerator, '0', 0) < 0;
        $magnitude = ltrim($numerator, '-');

        $remainder = bcmod($magnitude, $unit);

        if (bccomp($remainder, $half, 0) === 0) {
            $this->ties++;
        }

        $units = bcdiv(bcadd($magnitude, $half, 0), $unit, 0);
        $scaled = bcmul($units, bcpow('10', (string) (4 - $places), 0), 0);

        return $negative && bccomp($scaled, '0', 0) !== 0 ? '-'.$scaled : $scaled;
    }

    /**
     * A decimal string with at most four places, as an integer string scaled by 10^4.
     */
    private function scaled(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = str_pad($fraction, 4, '0');

        return ltrim($whole.$fraction, '0') === '' ? '0' : ltrim($whole.$fraction, '0');
    }

    /**
     * An integer string scaled by 10^4, as a four-decimal string.
     */
    private function text(string $scaled): string
    {
        $negative = str_starts_with($scaled, '-');
        $digits = str_pad(ltrim($scaled, '-'), 5, '0', STR_PAD_LEFT);
        $text = substr($digits, 0, -4).'.'.substr($digits, -4);

        return ($negative && trim($digits, '0') !== '' ? '-' : '').$text;
    }

    /**
     * Insertion sort by the byte order of the code.
     *
     * @param  list<array{code: string, kind: string, calculation: string, taxable: bool, amount: ?string, percent: ?string}>  $lines
     * @return list<array{code: string, kind: string, calculation: string, taxable: bool, amount: ?string, percent: ?string}>
     */
    private function sorted(array $lines): array
    {
        $sorted = $lines;

        for ($i = 1; $i < count($sorted); $i++) {
            $current = $sorted[$i];
            $j = $i - 1;

            while ($j >= 0 && strcmp($sorted[$j]['code'], $current['code']) > 0) {
                $sorted[$j + 1] = $sorted[$j];
                $j--;
            }

            $sorted[$j + 1] = $current;
        }

        return $sorted;
    }
}
