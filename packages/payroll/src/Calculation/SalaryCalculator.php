<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use InvalidArgumentException;

/**
 * The pure salary calculation (T-048 AC-44, AC-46 to AC-48, AC-52, AC-55,
 * AC-56; plan Ruling 7).
 *
 * A function of one {@see CalculationInput} and nothing else: no table, no
 * setting, no clock, no random source, no container, no configuration, no
 * logger, no state between calls. Exact decimal arithmetic only (brick/math);
 * the one rounding step R is {@see Rounding::apply()}, applied once to each
 * calculated amount and never to a sum.
 *
 * **The steps, in this order and no other (AC-47).** The lines are sorted
 * (earnings first, then deductions, each by the byte order of the code), so the
 * order they arrive in cannot change a result. `basic` is R(basic salary). Each
 * earning is R(amount) or R(basic x percent / 100). `earnings_total` is the
 * exact sum of the earning amounts, `gross` is `basic` plus it, and
 * `taxable_gross` is `basic` plus the taxable earnings. Each deduction is
 * R(amount) or R(base x percent / 100) on `basic`, `gross` or `taxable_gross`.
 * `deductions_total` is the exact sum of the deductions and `net` is gross less
 * it. **A deduction never feeds a base.** A base is always an already-rounded
 * figure, so a payslip that adds its lines equals its totals to the last digit.
 *
 * **Overflow (AC-56).** Each figure is checked as it is computed, in the order
 * above; one whose absolute value is at least 10^14 is refused
 * `amount_too_large` naming it, with nothing returned and no context.
 *
 * An input that breaks the rules below is a programming error, not a refusal:
 * an `InvalidArgumentException` with a fixed message that carries no value.
 */
final class SalaryCalculator
{
    private const MONEY = '/\A(0|[1-9][0-9]{0,13})(\.[0-9]{1,4})?\z/';

    private const PERCENT = '/\A(0|[1-9][0-9]{0,2})(\.[0-9]{1,4})?\z/';

    private const LIMIT = '100000000000000';

    /**
     * @throws PayrollRefused amount_too_large
     * @throws InvalidArgumentException when the input breaks the core's rules
     */
    public function calculate(CalculationInput $input): SalaryCalculation
    {
        $places = $input->roundingPlaces;

        if ($places < 0 || $places > 4) {
            throw new InvalidArgumentException('The rounding places must be from 0 to 4.');
        }

        if (preg_match(self::MONEY, $input->basicSalary) !== 1) {
            throw new InvalidArgumentException('The basic salary is not a money string.');
        }

        $seen = [];
        $earnings = [];
        $deductions = [];

        foreach ($input->lines as $line) {
            self::assertLine($line);

            if (isset($seen[$line->componentId])) {
                throw new InvalidArgumentException('A component is named twice.');
            }

            $seen[$line->componentId] = true;

            if ($line->kind === ComponentKind::Earning) {
                $earnings[] = $line;
            } else {
                $deductions[] = $line;
            }
        }

        usort($earnings, self::byCode(...));
        usort($deductions, self::byCode(...));

        $basic = Rounding::apply(BigDecimal::of($input->basicSalary), $places);
        self::check($basic, 'basic');

        $position = 0;
        $earningsTotal = BigDecimal::zero();
        $taxableEarnings = BigDecimal::zero();
        $calculated = [];

        foreach ($earnings as $line) {
            $base = $line->calculation->isPercent() ? $basic : null;
            $amount = self::amountOf($line, $base, $places);
            self::check($amount, 'lines.'.$position.'.amount');
            $position++;

            $earningsTotal = $earningsTotal->plus($amount);

            if ($line->isTaxable) {
                $taxableEarnings = $taxableEarnings->plus($amount);
            }

            $calculated[] = self::resultLine($line, $base, $amount);
        }

        self::check($earningsTotal, 'earnings_total');

        $gross = $basic->plus($earningsTotal);
        self::check($gross, 'gross');

        $taxableGross = $basic->plus($taxableEarnings);
        self::check($taxableGross, 'taxable_gross');

        $deductionsTotal = BigDecimal::zero();

        foreach ($deductions as $line) {
            $base = match ($line->calculation) {
                CalculationMethod::Fixed => null,
                CalculationMethod::PercentOfBasic => $basic,
                CalculationMethod::PercentOfGross => $gross,
                CalculationMethod::PercentOfTaxableGross => $taxableGross,
            };
            $amount = self::amountOf($line, $base, $places);
            self::check($amount, 'lines.'.$position.'.amount');
            $position++;

            $deductionsTotal = $deductionsTotal->plus($amount);
            $calculated[] = self::resultLine($line, $base, $amount);
        }

        self::check($deductionsTotal, 'deductions_total');

        $net = $gross->minus($deductionsTotal);
        self::check($net, 'net');

        return new SalaryCalculation(
            $input->employeeId,
            $input->date,
            $input->assignmentId,
            $input->structureId,
            $input->payFrequency->value,
            $places,
            self::format($basic),
            self::format($earningsTotal),
            self::format($gross),
            self::format($taxableGross),
            self::format($deductionsTotal),
            self::format($net),
            $net->isNegative(),
            $calculated,
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function assertLine(CalculationLine $line): void
    {
        if (! $line->calculation->allowedFor($line->kind)) {
            throw new InvalidArgumentException('An earning cannot use a gross-based method.');
        }

        if ($line->kind === ComponentKind::Deduction && $line->isTaxable) {
            throw new InvalidArgumentException('A deduction cannot be marked taxable.');
        }

        if ($line->calculation->isPercent()) {
            if ($line->amount !== null || $line->percent === null) {
                throw new InvalidArgumentException('A percentage line takes a percent and no amount.');
            }

            if (preg_match(self::PERCENT, $line->percent) !== 1) {
                throw new InvalidArgumentException('A percent is not a percentage string.');
            }

            if (BigDecimal::of($line->percent)->isGreaterThan(100)) {
                throw new InvalidArgumentException('A percent is above 100.');
            }

            return;
        }

        if ($line->percent !== null || $line->amount === null) {
            throw new InvalidArgumentException('A fixed line takes an amount and no percent.');
        }

        if (preg_match(self::MONEY, $line->amount) !== 1) {
            throw new InvalidArgumentException('An amount is not a money string.');
        }
    }

    private static function amountOf(CalculationLine $line, ?BigDecimal $base, int $places): BigDecimal
    {
        if ($base === null) {
            return Rounding::apply(BigDecimal::of((string) $line->amount), $places);
        }

        $exact = $base->multipliedBy(BigDecimal::of((string) $line->percent))->dividedByExact(100);

        return Rounding::apply($exact, $places);
    }

    private static function resultLine(CalculationLine $line, ?BigDecimal $base, BigDecimal $amount): CalculatedLine
    {
        return new CalculatedLine(
            $line->componentId,
            $line->code,
            $line->name,
            $line->kind,
            $line->calculation,
            $line->isTaxable,
            $line->source,
            $base === null ? null : self::format(BigDecimal::of((string) $line->percent)),
            $base === null ? null : self::format($base),
            self::format($amount),
        );
    }

    private static function byCode(CalculationLine $a, CalculationLine $b): int
    {
        $byCode = strcmp($a->code, $b->code);

        return $byCode !== 0 ? $byCode : strcmp($a->componentId, $b->componentId);
    }

    /**
     * @throws PayrollRefused amount_too_large
     */
    private static function check(BigDecimal $figure, string $name): void
    {
        if ($figure->abs()->isGreaterThanOrEqualTo(self::LIMIT)) {
            throw PayrollRefused::because(PayrollRefusal::AmountTooLarge, 'A calculated figure is too large.', $name);
        }
    }

    private static function format(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::Unnecessary);
    }
}
