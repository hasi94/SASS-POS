<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\DeletePayComponent;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Components\ComponentAudit;
use Flexipos\Payroll\Components\ComponentCensus;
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
 * Delete (soft-delete) a pay component (T-048 AC-16, AC-17, plan Ruling 5).
 *
 * **Order**: key and actor; the id (malformed is `validation`, judged first); one
 * transaction: the row's exclusive lock first (it judges nothing), then the plain
 * read (`component_not_found` for an unknown or soft-deleted id), then the census of uses (`in_use` with the counts as context); one audit row.
 */
final class DeletePayComponentHandler
{
    public const ACTION = 'pay_component_deleted';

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
    public function handle(DeletePayComponent $command): PayComponentView
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);
        $id = Input::id($command->componentId, 'component_id');

        return $this->tenant->get()->transaction(fn (): PayComponentView => $this->apply($id, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
    }

    private function apply(string $id, string $actorId): PayComponentView
    {
        $this->rows->byIdForUpdate($id);

        $row = $this->rows->byIdUnlocked($id);

        if ($row === null || $row->deleted_at !== null) {
            throw PayrollRefused::because(PayrollRefusal::ComponentNotFound, 'The pay component does not exist.', 'component_id');
        }

        $uses = $this->census->countsUnlocked($id);

        if ($uses['lines'] > 0 || $uses['overrides'] > 0) {
            throw PayrollRefused::because(
                PayrollRefusal::InUse,
                'The pay component is in use and cannot be deleted.',
                'component_id',
                ['lines' => $uses['lines'], 'overrides' => $uses['overrides']],
            );
        }

        $this->writer->softDelete($id, $this->clock->timestamp());

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_COMPONENT,
            $id,
            null,
            ComponentAudit::deleted((string) $row->code),
        );

        return PayComponentView::fromRow($this->rows->byIdUnlocked($id) ?? $row);
    }
}
