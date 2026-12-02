<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeactivateExpenseCategory;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRefusals;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Switch an expense category off (T-046 plan Ruling 5 "Deactivate", AC-7,
 * AC-62).
 *
 * **Order** (D-23, D-33): `finance.expenses.categories` first, then the actor,
 * then the category id; then one transaction. Inside it: L1, the category row for
 * update (Ruling 11); an unknown id is `expense_category_not_found`, a deleted
 * category `expense_category_not_live`, an inactive one `already_inactive`. The
 * flip is a compare-and-set that must change exactly one row. An inactive category
 * refuses new expenses and blocks nothing else: its existing expenses keep every
 * transition, including approval and payment, so nothing reads or touches them
 * here.
 */
final class DeactivateExpenseCategoryHandler
{
    public const ACTION = 'expense_category_deactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ExpenseCategoryWriter $writer,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(DeactivateExpenseCategory $command): ExpenseCategoryView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CATEGORIES);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $id = ExpenseInput::categoryId($command->categoryId);

        return $this->tenant->get()->transaction(fn (): ExpenseCategoryView => $this->deactivate($id, $actorId), 2);
    }

    private function deactivate(string $id, string $actorId): ExpenseCategoryView
    {
        $row = ExpenseCategoryRefusals::live($this->rows->byIdForUpdate($id), $id);

        if (! (bool) $row->is_active) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyInactive,
                'The expense category is already inactive.',
                'category_id',
            );
        }

        if ($this->writer->setActive($id, false, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('The expense category ['.$id.'] was not switched off, though it was locked live and active.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense_category',
            $id,
            ['is_active' => true],
            ['code' => (string) $row->code, 'is_active' => false],
        );

        $fresh = $this->rows->byIdForUpdate($id) ?? throw new RuntimeException('The expense category ['.$id.'] vanished under its own lock.');

        return ExpenseCategoryView::fromRow($fresh);
    }
}
