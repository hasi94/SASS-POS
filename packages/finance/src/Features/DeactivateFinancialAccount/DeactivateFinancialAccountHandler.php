<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeactivateFinancialAccount;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Deactivate a financial account (T-042 plan Ruling 10 "Deactivate", AC-26,
 * AC-58, D-8).
 *
 * The row is read `FOR UPDATE` first; every refusal is then judged on the
 * locked row: not found, not live, already inactive, and a balance that is not
 * exactly `0.0000`. The balance is a plain read made **after** the row lock,
 * so a transfer that committed while this waited is seen (AC-58). Only the
 * status is written; the ledger account is untouched.
 */
final class DeactivateFinancialAccountHandler
{
    public const ACTION = 'financial_account_deactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly FinancialAccountWriter $writer,
        private readonly LedgerReads $ledger,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(DeactivateFinancialAccount $command): FinancialAccountView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_MANAGE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $id = Input::id($command->financialAccountId, 'financial_account_id');

        return $this->tenant->get()->transaction(fn (): FinancialAccountView => $this->deactivate($id, $actorId), 2);
    }

    private function deactivate(string $id, string $actorId): FinancialAccountView
    {
        $row = FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id');

        if (! (bool) $row->is_active) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyInactive,
                'The financial account is already inactive.',
                'financial_account_id',
            );
        }

        $balance = $this->ledger->balanceUnlocked((string) $row->account_id);

        if (! BigDecimal::of($balance)->isZero()) {
            throw FinanceRefused::because(
                FinanceRefusal::BalanceNotZero,
                'The financial account still holds a balance.',
                'financial_account_id',
                ['balance' => $balance],
            );
        }

        $this->writer->update($id, ['is_active' => false], $this->clock->timestamp());

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'financial_account',
            $id,
            ['is_active' => true],
            ['is_active' => false],
        );

        $fresh = FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id');

        return FinancialAccountView::fromRow($fresh, $balance, true);
    }
}
