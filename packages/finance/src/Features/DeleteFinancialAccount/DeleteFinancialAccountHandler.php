<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeleteFinancialAccount;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountUsage;
use Flexipos\Finance\Cash\BankDetails;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Soft-delete a financial account (T-042 plan Ruling 10 "Delete", AC-29, D-8).
 *
 * `FOR UPDATE` on the row first, then in order: not found, not live, any
 * movement that names the account as its account or its contra account
 * (`has_movements`, a shared-lock read that cannot miss a transfer being
 * posted), and any posting on its ledger account (`has_postings`, through the
 * `AccountUsage` port). There is no referrer port to ask yet: nothing refers
 * to a financial account in this task (plan Q-5), so `in_use` is unreachable
 * until the till linkage adds one.
 *
 * On success the row is soft-deleted: its code stays reserved and its ledger
 * account may be mapped again. There is no restore.
 */
final class DeleteFinancialAccountHandler
{
    public const ACTION = 'financial_account_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly FinancialAccountWriter $writer,
        private readonly BankTransactionRows $movements,
        private readonly AccountUsage $usage,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(DeleteFinancialAccount $command): void
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_MANAGE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $id = Input::id($command->financialAccountId, 'financial_account_id');

        $this->tenant->get()->transaction(function () use ($id, $actorId): void {
            $row = FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id');

            if ($this->movements->namesAccountSharedLock($id)) {
                throw FinanceRefused::because(
                    FinanceRefusal::HasMovements,
                    'The financial account has movements and cannot be deleted.',
                    'financial_account_id',
                );
            }

            if ($this->usage->hasPostings((string) $row->account_id)) {
                throw FinanceRefused::because(
                    FinanceRefusal::HasPostings,
                    'The financial account\'s ledger account has postings and the account cannot be deleted.',
                    'financial_account_id',
                );
            }

            $now = $this->clock->timestamp();

            $this->writer->softDelete($id, $now);

            $this->audit->record(
                FinancePermissions::MODULE,
                $actorId,
                self::ACTION,
                'financial_account',
                $id,
                BankDetails::forAudit((array) $row),
                ['deleted_at' => $now],
            );
        }, 2);
    }
}
