<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListPayComponents;

use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Cursor;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\Page;
use Flexipos\Payroll\Support\PageSize;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * List pay components (T-048 AC-24, AC-77): `payroll.structures.view` first, then
 * the filters (`is_active` a strict boolean, `kind` and `calculation` exact
 * values, `q` 1 to 100 characters; any other key is `unknown_field`), the page
 * size (1 to 200, an integer, default 50), the keyset position (both halves or
 * neither); then **one** plain statement asking for one row more than the page.
 * Live rows only, ordered by `code` then `id`. No lock, no transaction, no audit.
 */
final class ListPayComponentsHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly PayComponentRows $rows,
    ) {}

    /**
     * @return Page<PayComponentView>
     *
     * @throws PayrollRefused
     */
    public function handle(ListPayComponents $command): Page
    {
        $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);

        Fields::only($command->filters, ['is_active', 'kind', 'calculation', 'q']);

        $filters = [];

        if (array_key_exists('is_active', $command->filters)) {
            $filters['is_active'] = Input::flag($command->filters['is_active'], 'is_active');
        }

        if (array_key_exists('kind', $command->filters)) {
            $filters['kind'] = Input::enum($command->filters['kind'], ComponentKind::class, 'kind')->value;
        }

        if (array_key_exists('calculation', $command->filters)) {
            $filters['calculation'] = Input::enum($command->filters['calculation'], CalculationMethod::class, 'calculation')->value;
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
            array_map(PayComponentView::fromRow(...), $page),
            $more && $last !== null ? ['after_code' => (string) $last->code, 'after_id' => (string) $last->id] : null,
        );
    }
}
