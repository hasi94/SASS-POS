<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryStructures;

use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureSummary;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Cursor;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\Page;
use Flexipos\Payroll\Support\PageSize;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * List salary structures (T-048 AC-24, AC-77): `payroll.structures.view` first,
 * then the filters (`is_active` a strict boolean, `q` 1 to 100 characters; any
 * other key is `unknown_field`), the page size, the keyset position; then **one**
 * plain statement. Live rows only, ordered by `code` then `id`; summary rows
 * carry no line, no amount and no percent. No lock, no transaction, no audit.
 */
final class ListSalaryStructuresHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly SalaryStructureRows $rows,
    ) {}

    /**
     * @return Page<SalaryStructureSummary>
     *
     * @throws PayrollRefused
     */
    public function handle(ListSalaryStructures $command): Page
    {
        $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);

        Fields::only($command->filters, ['is_active', 'q']);

        $filters = [];

        if (array_key_exists('is_active', $command->filters)) {
            $filters['is_active'] = Input::flag($command->filters['is_active'], 'is_active');
        }

        if (array_key_exists('q', $command->filters)) {
            $filters['q'] = (string) Input::text($command->filters['q'], PayrollLimits::SEARCH, true, 'q');
        }

        $size = PageSize::of($command->pageSize);
        $cursor = Cursor::of($command->afterCode, $command->afterId);

        $rows = $this->rows->pageUnlocked($filters, $size, $cursor);
        $more = count($rows) > $size;
        $page = array_slice($rows, 0, $size);
        $last = $page === [] ? null : $page[count($page) - 1];

        return new Page(
            array_map(SalaryStructureSummary::fromRow(...), $page),
            $more && $last !== null ? ['after_code' => (string) $last->code, 'after_id' => (string) $last->id] : null,
        );
    }
}
