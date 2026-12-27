<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CreateExpenseCategory;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\CategoryDraft;
use Flexipos\Finance\Expenses\CategoryInput;
use Flexipos\Finance\Expenses\ExpenseAccountRule;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Create an expense category (T-046 plan Ruling 5 "Create", AC-1 to AC-5, AC-62).
 *
 * **Order** (D-23, AC-5): `finance.expenses.categories` first, then the actor,
 * then the pure checks of {@see CategoryInput::forCreate()} in request order
 * (unknown keys, `code`, `name`, the shape of `account_id`), then one
 * transaction. Inside it: the account is resolved through
 * `ChartOfAccounts::postable`, which takes a shared lock on it (the chart's own
 * handlers lock an account and then read the referrers, so this order closes no
 * cycle with them), and judged by {@see ExpenseAccountRule}; then the code is
 * looked up with a **plain** read, because a locking read of a code that may not
 * exist takes a gap lock and two concurrent first writers deadlock (lesson 6);
 * then the row is inserted and the audit row written.
 *
 * **The unique key on `code` is the backstop** behind that look: a violation is
 * caught outside the transaction (it is already rolled back) and mapped to the
 * refusal the look would have given, with the holder read again, so a
 * duplicate-key error never reaches the caller (AC-2). A violation no holder
 * explains is rethrown rather than guessed at.
 */
final class CreateExpenseCategoryHandler
{
    public const ACTION = 'expense_category_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ExpenseCategoryWriter $writer,
        private readonly ChartOfAccounts $chart,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws AccountRefused
     */
    public function handle(CreateExpenseCategory $command): ExpenseCategoryView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CATEGORIES);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = CategoryInput::forCreate($command->body);
        $id = strtoupper((string) Str::ulid());

        try {
            return $this->tenant->get()->transaction(fn (): ExpenseCategoryView => $this->create($draft, $id, $actorId), 2);
        } catch (UniqueConstraintViolationException $violation) {
            $holder = $this->rows->byCodeUnlocked($draft->code);

            if ($holder === null) {
                throw $violation;
            }

            throw $this->codeInUse((string) $holder->id);
        }
    }

    private function create(CategoryDraft $draft, string $id, string $actorId): ExpenseCategoryView
    {
        $account = LedgerAccountCheck::postable($this->chart, $draft->accountId, 'account_id');
        ExpenseAccountRule::assert($account);

        $holder = $this->rows->byCodeUnlocked($draft->code);

        if ($holder !== null) {
            throw $this->codeInUse((string) $holder->id);
        }

        $now = $this->clock->timestamp();

        $row = [
            'id' => $id,
            'code' => $draft->code,
            'name' => $draft->name,
            'account_id' => $draft->accountId,
            'is_active' => true,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];

        $this->writer->insert($row);

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense_category',
            $id,
            null,
            ['code' => $draft->code, 'name' => $draft->name, 'account_id' => $draft->accountId],
        );

        return ExpenseCategoryView::fromRow((object) $row);
    }

    private function codeInUse(string $holderId): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::CodeInUse,
            "The code is already used by the expense category [{$holderId}].",
            'code',
            ['holder_id' => $holderId],
        );
    }
}
