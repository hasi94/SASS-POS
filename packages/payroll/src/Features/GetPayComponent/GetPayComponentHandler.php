<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetPayComponent;

use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Input;

/**
 * Read one pay component (T-048 AC-24, AC-77): `payroll.structures.view` first,
 * then the id (malformed is `validation`), then one plain read. A soft-deleted
 * component is returned with its deletion mark; an unknown id is
 * `component_not_found`. No lock, no transaction, no audit row.
 */
final class GetPayComponentHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly PayComponentRows $rows,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(GetPayComponent $command): PayComponentView
    {
        $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_VIEW);

        $id = Input::id($command->componentId, 'component_id');
        $row = $this->rows->byIdUnlocked($id);

        if ($row === null) {
            throw PayrollRefused::because(PayrollRefusal::ComponentNotFound, 'The pay component does not exist.', 'component_id');
        }

        return PayComponentView::fromRow($row);
    }
}
