<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Brick\Math\BigDecimal;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\Percent;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only class that writes `salary_structure_components` (T-048 AC-4, AC-22,
 * plan Ruling 8, source rule (a)); called by `ReplaceStructureLines` and
 * `CloneSalaryStructure` only. A line is never updated: it is deleted and
 * inserted again. Not final: tests subclass it to force a failure between the
 * deletes and the inserts. Every statement sits inside a `try`.
 */
class StructureLineWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * Insert lines. Each is `component_id`, `mode` (`amount` or `percent`) and the exact `value`.
     *
     * @param  list<array{component_id: string, mode: string, value: BigDecimal}>  $lines
     */
    public function insertLines(string $structureId, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $rows = array_map(fn (array $line): array => self::row($structureId, $line['component_id'], $line['mode'], $line['value']), $lines);

        try {
            $this->table()->insert($rows);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structure_components', 'insert');
        }
    }

    /**
     * Delete exactly these lines of the structure.
     *
     * @param  list<string>  $lineIds
     *
     * @throws RuntimeException when a different number of rows was deleted
     */
    public function deleteLines(string $structureId, array $lineIds): void
    {
        if ($lineIds === []) {
            return;
        }

        try {
            $deleted = $this->table()->where('structure_id', $structureId)->whereIn('id', $lineIds)->delete();
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structure_components', 'delete');
        }

        if ($deleted !== count($lineIds)) {
            throw new RuntimeException('A line delete removed an unexpected number of rows.');
        }
    }

    /**
     * The one place a line row is built: exactly one of `amount` and `percent` is set, the other is null.
     *
     * @return array{id: string, structure_id: string, component_id: string, amount: ?string, percent: ?string}
     */
    private static function row(string $structureId, string $componentId, string $mode, BigDecimal $value): array
    {
        if ($mode !== 'amount' && $mode !== 'percent') {
            throw new InvalidArgumentException('A line is an amount or a percent.');
        }

        return [
            'id' => strtoupper((string) Str::ulid()),
            'structure_id' => $structureId,
            'component_id' => $componentId,
            'amount' => $mode === 'amount' ? Money::format($value) : null,
            'percent' => $mode === 'percent' ? Percent::format($value) : null,
        ];
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('salary_structure_components');
    }
}
