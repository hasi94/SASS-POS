<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\Money;

/**
 * What a line replacement changes (T-048 AC-22, AC-67.a, plan Ruling 6): the
 * stored set against the supplied set, as pure data.
 *
 * A line is **kept** when the component, the mode (amount or percent) and the
 * value (compared exactly, so `1000.5` and `1000.5000` are one value) are all
 * equal. A stored line that is not supplied is **removed**; a supplied line whose
 * component is not stored is **added**; a line whose value or mode changed is
 * both removed and added, and its component is also listed as **changed** (no
 * line row is ever updated). Empty `removeIds` and `add` mean nothing is written.
 */
final readonly class LineDiff
{
    /**
     * @param  list<string>  $removeIds  stored line ids to delete
     * @param  list<SuppliedLine>  $add  lines to insert
     * @param  list<string>  $componentsAdded  sorted component ids
     * @param  list<string>  $componentsRemoved  sorted component ids
     * @param  list<string>  $componentsChanged  sorted component ids
     */
    public function __construct(
        public array $removeIds,
        public array $add,
        public array $componentsAdded,
        public array $componentsRemoved,
        public array $componentsChanged,
    ) {}

    /**
     * @param  list<object>  $stored  rows with `id`, `component_id`, `amount`, `percent`
     * @param  list<SuppliedLine>  $supplied
     */
    public static function of(array $stored, array $supplied): self
    {
        $storedByComponent = [];

        foreach ($stored as $row) {
            $storedByComponent[strtoupper((string) $row->component_id)] = $row;
        }

        $removeIds = [];
        $add = [];
        $added = [];
        $removed = [];
        $changed = [];
        $suppliedComponents = [];

        foreach ($supplied as $line) {
            $suppliedComponents[$line->componentId] = true;
            $row = $storedByComponent[$line->componentId] ?? null;

            if ($row === null) {
                $add[] = $line;
                $added[] = $line->componentId;

                continue;
            }

            $mode = $row->amount !== null ? 'amount' : 'percent';
            $value = Money::stored($mode === 'amount' ? $row->amount : $row->percent);

            if ($mode === $line->mode && $value->compareTo($line->value) === 0) {
                continue;
            }

            $removeIds[] = (string) $row->id;
            $add[] = $line;
            $changed[] = $line->componentId;
        }

        foreach ($storedByComponent as $componentId => $row) {
            if (! isset($suppliedComponents[$componentId])) {
                $removeIds[] = (string) $row->id;
                $removed[] = $componentId;
            }
        }

        sort($added, SORT_STRING);
        sort($removed, SORT_STRING);
        sort($changed, SORT_STRING);

        return new self($removeIds, $add, $added, $removed, $changed);
    }

    /**
     * Whether the supplied set equals the stored set: nothing to write.
     */
    public function isEmpty(): bool
    {
        return $this->removeIds === [] && $this->add === [];
    }
}
