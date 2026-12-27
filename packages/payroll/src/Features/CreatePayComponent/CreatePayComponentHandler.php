<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CreatePayComponent;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Components\ComponentAudit;
use Flexipos\Payroll\Components\PayComponentDraft;
use Flexipos\Payroll\Components\PayComponentInput;
use Flexipos\Payroll\Components\PayComponentResult;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Create a pay component (T-048 AC-10 to AC-14, AC-72, AC-73, AC-81, plan
 * Ruling 5 "Create").
 *
 * **Order**: `payroll.structures.manage` and the actor first (a null or malformed
 * actor is refused with no statement); then the pure checks of
 * {@see PayComponentInput::forCreate()} in AC-14's order; then the **replay
 * look-up outside the transaction** (a stored row under this id is answered in
 * its present state, or refused `idempotency_conflict`); then one transaction in
 * which **the replay look-up is made again as the first read** (a request that
 * waited on a winner answers it instead of refusing for state), then the code
 * look-up (a plain read, never a locking read of a key that may be absent), the
 * insert and the audit row. The unique keys are the backstop: a violation is
 * caught outside the (rolled-back) transaction and answered as the replay or the
 * `code_in_use` the look would have given.
 */
final class CreatePayComponentHandler
{
    public const ACTION = 'pay_component_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly PayComponentRows $rows,
        private readonly PayComponentWriter $writer,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(CreatePayComponent $command): PayComponentResult
    {
        $actorId = $this->authorize->require($command->actorId, PayrollPermissions::STRUCTURES_MANAGE);

        $draft = PayComponentInput::forCreate($command->fields);

        $stored = $this->rows->byIdUnlocked($draft->componentId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        try {
            return $this->tenant->get()->transaction(fn (): PayComponentResult => $this->create($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $violation) {
            $winner = $this->rows->byIdUnlocked($draft->componentId);

            if ($winner !== null) {
                return $this->answer($winner, $draft);
            }

            $holder = $this->rows->byCodeUnlocked($draft->code);

            if ($holder !== null) {
                throw $this->codeInUse((string) $holder->id);
            }

            throw $violation;
        }
    }

    private function create(PayComponentDraft $draft, string $actorId): PayComponentResult
    {
        $stored = $this->rows->byIdUnlocked($draft->componentId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        $holder = $this->rows->byCodeUnlocked($draft->code);

        if ($holder !== null) {
            throw $this->codeInUse((string) $holder->id);
        }

        $now = $this->clock->timestamp();

        $row = [
            'id' => $draft->componentId,
            'code' => $draft->code,
            'name' => $draft->name,
            'kind' => $draft->kind->value,
            'calculation' => $draft->calculation->value,
            'is_taxable' => $draft->isTaxable,
            'is_active' => true,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];

        $this->writer->insert($row);

        $this->audit->record(
            PayrollAuditActions::MODULE,
            $actorId,
            self::ACTION,
            PayrollAuditActions::SUBJECT_COMPONENT,
            $draft->componentId,
            null,
            ComponentAudit::created($draft->code, $draft->name, $draft->kind->value, $draft->calculation->value, $draft->isTaxable),
        );

        return new PayComponentResult(PayComponentView::fromRow((object) $row), false);
    }

    /**
     * The stored row under this id, as a replay when its code, kind, calculation and taxable flag equal the
     * request's (the name may have been edited since and is not compared), else a conflict.
     */
    private function answer(object $stored, PayComponentDraft $draft): PayComponentResult
    {
        if ((string) $stored->code === $draft->code
            && (string) $stored->kind === $draft->kind->value
            && (string) $stored->calculation === $draft->calculation->value
            && (bool) $stored->is_taxable === $draft->isTaxable) {
            return new PayComponentResult(PayComponentView::fromRow($stored), true);
        }

        throw PayrollRefused::because(
            PayrollRefusal::IdempotencyConflict,
            'This component_id was already used for a different component.',
            'component_id',
        );
    }

    private function codeInUse(string $holderId): PayrollRefused
    {
        return PayrollRefused::because(
            PayrollRefusal::CodeInUse,
            'The code is already used by a pay component, live or deleted.',
            'code',
            ['holder_id' => $holderId],
        );
    }
}
