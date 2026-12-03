<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\UpdatePayComponent;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentAudit;
use Flexipos\Payroll\Components\ComponentCensus;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Components\PayComponentChanges;
use Flexipos\Payroll\Components\PayComponentInput;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;

/**
 * Update a pay component (T-048 AC-15, AC-61, plan Ruling 5 "Update").
 *
 * **Order**: key and actor; `component_id` (malformed is `validation`, judged
 * before the body); the body ({@see PayComponentInput::forUpdate()}); then one
 * transaction: **the component row's exclusive lock first** (it judges nothing),
 * then the plain read (`component_not_found` for an unknown or soft-deleted id),
 * the AC-13 rules on the resulting values, a no-change check (nothing written,
 * no audit row), and only for a changed `kind`, `calculation` or `is_taxable` the
 * census of uses (`field_immutable` with the counts as context). The census is a
 * plain read taken after the lock, so a concurrent line replacement either
 * committed first and is counted, or waits on the component's shared lock until
 * this update commits and then sees the new method.
 */
final class UpdatePayComponentHandler
{
    public const ACTION = 'pay_component_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly PayComponentRows $rows,
        private readonly PayComponentWriter $writer,
        private readonly ComponentCensus $census,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(UpdatePayComponent $command): PayComponentView
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);
        $id = Input::id($command->componentId, 'component_id');
        $changes = PayComponentInput::forUpdate($command->fields);

        return $this->tenant->get()->transaction(fn (): PayComponentView => $this->update($id, $changes, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
    }

    private function update(string $id, PayComponentChanges $changes, string $actorId): PayComponentView
    {
        $this->rows->byIdForUpdate($id);

        $row = $this->rows->byIdUnlocked($id);

        if ($row === null || $row->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::ComponentNotFound, 'The pay component does not exist.', 'component_id');
        }

        $kind = $changes->kind ?? ComponentKind::from((string) $row->kind);
        $calculation = $changes->calculation ?? CalculationMethod::from((string) $row->calculation);
        $taxable = $changes->isTaxable ?? (bool) $row->is_taxable;

        PayComponentInput::combination($kind, $calculation, $taxable);

        $before = [];
        $after = [];

        if ($changes->name !== null && $changes->name !== (string) $row->name) {
            $before['name'] = (string) $row->name;
            $after['name'] = $changes->name;
        }

        $methodChanged = [];

        if ($changes->kind !== null && $changes->kind->value !== (string) $row->kind) {
            $methodChanged['kind'] = [(string) $row->kind, $changes->kind->value];
        }

        if ($changes->calculation !== null && $changes->calculation->value !== (string) $row->calculation) {
            $methodChanged['calculation'] = [(string) $row->calculation, $changes->calculation->value];
        }

        if ($changes->isTaxable !== null && $changes->isTaxable !== (bool) $row->is_taxable) {
            $methodChanged['is_taxable'] = [(bool) $row->is_taxable, $changes->isTaxable];
        }

        if ($before === [] && $methodChanged === []) {
            return PayComponentView::fromRow($row);
        }

        if ($methodChanged !== []) {
            $uses = $this->census->countsUnlocked($id);

            if ($uses['lines'] > 0 || $uses['overrides'] > 0) {
                throw PayrollRefused::because(
                    PayrollRefusal::FieldImmutable,
                    'This field cannot change while the component is in use.',
                    array_key_first($methodChanged),
                    ['in_use' => $uses],
                );
            }
        }

        foreach ($methodChanged as $field => [$old, $new]) {
            $before[$field] = $old;
            $after[$field] = $new;
        }

        $this->writer->update($id, $after, $this->clock->timestamp());

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_COMPONENT,
            $id,
            ComponentAudit::updatedBefore($before),
            ComponentAudit::updatedAfter((string) $row->code, $after),
        );

        $fresh = $this->rows->byIdUnlocked($id);

        return PayComponentView::fromRow($fresh ?? $row);
    }
}
