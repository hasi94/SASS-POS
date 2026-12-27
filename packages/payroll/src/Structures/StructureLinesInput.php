<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\Percent;

/**
 * The pure checks of a line replacement body (T-048 AC-21, AC-21.a, SP-4, plan
 * Ruling 6): everything that needs nothing but the request, in this order.
 *
 * Unknown keys of the body, `structure_id`, `lines` absent, null or not a list,
 * `too_many_lines` (before any line is looked at), then per line in position
 * order: the element is an array, its unknown keys, `component_id`,
 * `duplicate_component` (against earlier lines only), both or neither of
 * `amount` and `percent`, then the value's shape and range. The checks that need
 * the component (existence, the method, activity) run inside the transaction.
 */
final class StructureLinesInput
{
    /**
     * @param  array<array-key, mixed>  $fields
     * @return array{structure_id: string, lines: list<SuppliedLine>}
     *
     * @throws PayrollRefused
     */
    public static function parse(array $fields): array
    {
        Fields::only($fields, ['structure_id', 'lines']);

        $structureId = Input::id($fields['structure_id'] ?? null, 'structure_id');
        $lines = $fields['lines'] ?? null;

        if (! is_array($lines) || ! array_is_list($lines)) {
            throw PayrollRefused::validation('lines', 'The lines must be a list.');
        }

        if (count($lines) > PayrollLimits::MAX_LINES) {
            throw PayrollRefused::because(
                PayrollRefusal::TooManyLines,
                'A structure holds at most '.PayrollLimits::MAX_LINES.' lines.',
                'lines',
            );
        }

        $supplied = [];
        $seen = [];

        foreach ($lines as $position => $line) {
            $path = 'lines.'.$position;

            if (! is_array($line)) {
                throw PayrollRefused::validation($path, 'Each line must be an object.');
            }

            Fields::only($line, ['component_id', 'amount', 'percent'], $path.'.');

            $componentId = Input::id($line['component_id'] ?? null, $path.'.component_id');

            if (isset($seen[$componentId])) {
                throw PayrollRefused::because(
                    PayrollRefusal::DuplicateComponent,
                    'A component is named twice.',
                    $path.'.component_id',
                );
            }

            $seen[$componentId] = true;

            $hasAmount = array_key_exists('amount', $line);
            $hasPercent = array_key_exists('percent', $line);

            if ($hasAmount === $hasPercent) {
                throw PayrollRefused::because(
                    PayrollRefusal::ValueMismatch,
                    'A line takes either an amount or a percent.',
                    $path,
                );
            }

            $supplied[] = $hasAmount
                ? new SuppliedLine($position, $componentId, 'amount', Money::positive($line['amount'], $path.'.amount'))
                : new SuppliedLine($position, $componentId, 'percent', Percent::line($line['percent'], $path.'.percent'));
        }

        return ['structure_id' => $structureId, 'lines' => $supplied];
    }

    private function __construct() {}
}
