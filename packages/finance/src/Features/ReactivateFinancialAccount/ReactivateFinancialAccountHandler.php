<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReactivateFinancialAccount;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Reactivate a financial account (T-042 plan Ruling 10 "Reactivate", AC-27,
 * Ruling 9).
 *
 * **Lock order**: the mapped ledger account is read once **before** the
 * transaction (a plain peek: `account_id` never changes after creation, D-7)
 * so that it can be locked shared first, then the financial account `FOR
 * UPDATE`, which is the order the chart's own handlers use (they lock an
 * account, then read the register as a referrer). Then not found, not live,
 * already active, and the ledger account must still be live, active and
 * postable and of the kind the type needs: the chart's refusal comes back
 * unchanged with the field `account_id`.
 */
final class ReactivateFinancialAccountHandler
{
    public const ACTION = 'financial_account_reactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly FinancialAccountWriter $writer,
        private readonly AccountRows $accounts,
        private readonly ChartOfAccounts $chart,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws AccountRefused
     */
    public function handle(ReactivateFinancialAccount $command): void
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_MANAGE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $id = Input::id($command->financialAccountId, 'financial_account_id');
        $peeked = $this->rows->ledgerAccountsUnlocked([$id]);

        $this->tenant->get()->transaction(function () use ($id, $actorId, $peeked): void {
            if (isset($peeked[$id])) {
                $this->accounts->anySharedLock($peeked[$id]);
            }

            $row = FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id');

            if ((bool) $row->is_active) {
                throw FinanceRefused::because(
                    FinanceRefusal::AlreadyActive,
                    'The financial account is already active.',
                    'financial_account_id',
                );
            }

            if (($peeked[$id] ?? null) !== (string) $row->account_id) {
                throw new LogicException('A financial account\'s ledger account changed under its own lock.');
            }

            $ledger = LedgerAccountCheck::postable($this->chart, (string) $row->account_id, 'account_id');
            LedgerAccountCheck::assertHolds($ledger, FinancialAccountType::from((string) $row->type), 'account_id');

            $this->writer->update($id, ['is_active' => true], $this->clock->timestamp());

            $this->audit->record(
                FinancePermissions::MODULE,
                $actorId,
                self::ACTION,
                'financial_account',
                $id,
                ['is_active' => false],
                ['is_active' => true],
            );
        }, 2);
    }
}
