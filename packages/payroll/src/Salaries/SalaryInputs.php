<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\LineSource;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;

/**
 * Stored rows into the pure core's input (T-048 AC-45, AC-54 resolution; T-050
 * plan Ruling 9). Pure: no statement, no clock, no container.
 *
 * 1. A map by component id of the structure's lines, source `structure`, the
 *    value from the line.
 * 2. For each override in force: mode amount or percent **replaces** the value
 *    of a mapped component (source `override`) or adds the component (source
 *    `employee`); a clear changes nothing: the structure's value stays, or the
 *    component stays absent. A zero is a value, never a clear.
 * 3. Kind, calculation, taxable flag and name always come from the component's
 *    row as stored now; an inactive component is used like an active one
 *    (AC-45 (5), (6)).
 * 4. Stored values pass through {@see Money::stored()} and leave as four-decimal
 *    strings, the grammar the core takes. **Nothing here multiplies a
 *    percentage**: the arithmetic lives in the calculation folder only.
 */
final class SalaryInputs
{
    /**
     * @param  object  $assignment  the assignment row in force (`id`, `employee_id`, `salary_structure_id`, `basic_salary`, `pay_frequency`)
     * @param  list<object>  $structureLines  the structure's lines joined to their components (empty when no structure is named)
     * @param  list<object>  $overridesInForce  the overrides in force joined to their components, cleared rows included
     */
    public static function build(object $assignment, array $structureLines, array $overridesInForce, int $places, string $date): CalculationInput
    {
        /** @var array<string, CalculationLine> $lines */
        $lines = [];

        foreach ($structureLines as $row) {
            $lines[(string) $row->component_id] = self::line($row, LineSource::Structure);
        }

        foreach ($overridesInForce as $row) {
            if ($row->amount === null && $row->percent === null) {
                continue;
            }

            $id = (string) $row->component_id;

            $lines[$id] = self::line($row, isset($lines[$id]) ? LineSource::Override : LineSource::Employee);
        }

        return new CalculationInput(
            (string) $assignment->employee_id,
            $date,
            (string) $assignment->id,
            $assignment->salary_structure_id === null ? null : (string) $assignment->salary_structure_id,
            PayFrequency::from((string) $assignment->pay_frequency),
            Money::format(Money::stored($assignment->basic_salary)),
            $places,
            array_values($lines),
        );
    }

    private static function line(object $row, LineSource $source): CalculationLine
    {
        return new CalculationLine(
            (string) $row->component_id,
            (string) $row->code,
            (string) $row->name,
            ComponentKind::from((string) $row->kind),
            CalculationMethod::from((string) $row->calculation),
            (bool) $row->is_taxable,
            $source,
            $row->amount === null ? null : Money::format(Money::stored($row->amount)),
            $row->percent === null ? null : Percent::format(Money::stored($row->percent)),
        );
    }

    private function __construct() {}
}
