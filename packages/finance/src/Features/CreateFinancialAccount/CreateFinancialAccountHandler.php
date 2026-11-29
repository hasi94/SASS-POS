<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CreateFinancialAccount;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Organization\BranchDirectory;
use Flexipos\Contracts\Organization\BranchState;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankDetails;
use Flexipos\Finance\Cash\FinancialAccountDraft;
use Flexipos\Finance\Cash\FinancialAccountInput;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Cash\FinancialAccountWriter;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Register a financial account (T-042 plan Ruling 10 "Create", AC-5 to AC-23,
 * AC-31, AC-72, AC-73).
 *
 * **Order** (D-21): `finance.cash.manage` first, then the pure checks of
 * {@see FinancialAccountInput::forCreate()} in request order, then, for a
 * positive opening balance, `finance.journal.post_manual` (before any
 * statement, AC-22), then one transaction. Inside it: the ledger account and
 * the offset account are locked shared in ascending id order first (Ruling 9
 * L1: the chart's own handlers lock an account and then read the register as a
 * referrer, so this order closes no cycle with them), then the code, the
 * holder of the ledger account, the ledger account's own state and kind, the
 * branch, and the offset. Then the row is inserted, then the opening entry is
 * posted ("post last"), then the audit row.
 *
 * **Two backstops sit behind the pre-checks**: the unique index on `code` and
 * the generated `live_account_key`. A violation is caught and mapped to the
 * refusal the pre-check would have given, with the holder re-read **under a
 * lock** (the T-032 `CreateAccountHandler` shape), so a duplicate-key error
 * never reaches the caller (AC-31).
 *
 * The opening entry and the account commit together or not at all (AC-21):
 * every refusal of the posting service, the period gate or the chart passes
 * through unchanged and rolls the row back with it.
 */
final class CreateFinancialAccountHandler
{
    public const ACTION = 'financial_account_created';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly FinancialAccountWriter $writer,
        private readonly AccountRows $accounts,
        private readonly ChartOfAccounts $chart,
        private readonly BranchDirectory $branches,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws AccountRefused
     * @throws PostingRefused
     */
    public function handle(CreateFinancialAccount $command): FinancialAccountView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_MANAGE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $draft = FinancialAccountInput::forCreate($command->body);

        if ($draft->hasOpening()) {
            $this->authorize->require($actorId, FinancePermissions::JOURNAL_POST_MANUAL);
        }

        $id = strtoupper((string) Str::ulid());

        return $this->tenant->get()->transaction(fn (): FinancialAccountView => $this->create($draft, $id, $actorId), 2);
    }

    private function create(FinancialAccountDraft $draft, string $id, string $actorId): FinancialAccountView
    {
        $this->lockLedgerAccounts($draft);

        $holder = $this->rows->byCodeSharedLock($draft->code);

        if ($holder !== null) {
            throw $this->codeInUse((string) $holder->id);
        }

        $holder = $this->rows->liveHolderOfLedgerSharedLock($draft->accountId);

        if ($holder !== null) {
            throw $this->ledgerAccountInUse((string) $holder->id);
        }

        $ledger = LedgerAccountCheck::postable($this->chart, $draft->accountId, 'account_id');
        LedgerAccountCheck::assertHolds($ledger, $draft->type, 'account_id');

        $this->assertBranchLive($draft->branchId);

        if ($draft->openingOffsetAccountId !== null) {
            $offset = LedgerAccountCheck::postable($this->chart, $draft->openingOffsetAccountId, 'opening_offset_account_id');
            LedgerAccountCheck::assertEquity($offset, 'opening_offset_account_id');
        }

        $now = $this->clock->timestamp();

        $row = [
            'id' => $id,
            'code' => $draft->code,
            'name' => $draft->name,
            'type' => $draft->type->value,
            'account_id' => $draft->accountId,
            'branch_id' => $draft->branchId,
            'bank_name' => $draft->bankName,
            'branch_name' => $draft->bankBranchName,
            'account_no' => $draft->accountNo,
            'iban' => $draft->iban,
            'swift' => $draft->swift,
            'is_active' => true,
            'allow_negative' => $draft->allowNegative,
            'notes' => $draft->notes,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];

        try {
            $this->writer->insert($row);
        } catch (UniqueConstraintViolationException) {
            throw $this->backstopRefusal($draft);
        }

        $audit = BankDetails::forAudit($row);
        $balance = Money::format(BigDecimal::zero());

        if ($draft->openingBalance !== null) {
            $balance = Money::format($draft->openingBalance);

            $posted = $this->posting->post($this->openingEntry($draft, $id, $balance, $actorId));

            $audit['opening_balance'] = $balance;
            $audit['opening_date'] = $draft->openingDate;
            $audit['opening_journal_entry_id'] = $posted->id;
        }

        $this->audit->record(FinancePermissions::MODULE, $actorId, self::ACTION, 'financial_account', $id, null, $audit);

        return FinancialAccountView::fromRow((object) $row, $balance, true);
    }

    /**
     * Shared locks on the ledger account and the offset, ascending, before
     * anything is judged (Ruling 9 L1).
     */
    private function lockLedgerAccounts(FinancialAccountDraft $draft): void
    {
        $ids = array_values(array_unique(array_filter([$draft->accountId, $draft->openingOffsetAccountId])));

        sort($ids, SORT_STRING);

        foreach ($ids as $accountId) {
            $this->accounts->anySharedLock($accountId);
        }
    }

    /**
     * An inactive branch is live and accepted; an unknown or soft-deleted one
     * is not (AC-11, Q-4 g).
     */
    private function assertBranchLive(?string $branchId): void
    {
        if ($branchId === null || $this->branches->state($branchId) !== BranchState::Unknown) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::UnknownReference,
            'There is no live branch with that id.',
            'branch_id',
        );
    }

    private function openingEntry(FinancialAccountDraft $draft, string $id, string $amount, string $actorId): PostingRequest
    {
        return new PostingRequest(
            'opening',
            $id,
            null,
            $draft->openingDate,
            null,
            null,
            [
                new PostingLine($draft->accountId, $amount, '0', null, $draft->branchId === null ? [] : ['branch_id' => $draft->branchId]),
                new PostingLine($draft->openingOffsetAccountId, '0', $amount),
            ],
            $actorId,
        );
    }

    /**
     * The unique index fired: work out which one by asking, under a lock.
     */
    private function backstopRefusal(FinancialAccountDraft $draft): FinanceRefused
    {
        $byCode = $this->rows->byCodeSharedLock($draft->code);

        if ($byCode !== null) {
            return $this->codeInUse((string) $byCode->id);
        }

        $holder = $this->rows->liveHolderOfLedgerSharedLock($draft->accountId);

        if ($holder !== null) {
            return $this->ledgerAccountInUse((string) $holder->id);
        }

        return FinanceRefused::because(
            FinanceRefusal::CodeInUse,
            'The financial account could not be created because it collides with another one.',
            'code',
        );
    }

    private function codeInUse(string $holderId): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::CodeInUse,
            "The code is already used by the financial account [{$holderId}].",
            'code',
            ['holder' => $holderId],
        );
    }

    private function ledgerAccountInUse(string $holderId): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::LedgerAccountInUse,
            "The ledger account is already held by the financial account [{$holderId}].",
            'account_id',
            ['holder' => $holderId],
        );
    }
}
