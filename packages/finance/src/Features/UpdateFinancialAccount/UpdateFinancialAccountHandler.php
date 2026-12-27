<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\UpdateFinancialAccount;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Cash\BankDetails;
use Flexipos\Finance\Cash\FinancialAccountChanges;
use Flexipos\Finance\Cash\FinancialAccountInput;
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
 * Update a financial account (T-042 plan Ruling 10 "Update", AC-24, AC-25,
 * AC-72, AC-73, Q-4 a and b).
 *
 * **Order**: `finance.cash.manage` first; the pure checks of
 * {@see FinancialAccountInput::forUpdate()} (an immutable field before an
 * unknown one, an empty body is `validation`); the id; then one transaction in
 * which the row is read `FOR UPDATE` and **every rule is judged on the locked
 * values** (D-21): not found, not live, a bank detail on an account that is
 * not a bank account, and `allow_negative` turned off while the balance is
 * below zero. The balance is a plain read made after the row lock, which is
 * the one place this write may make it (Ruling 9 L4).
 *
 * **A change that changes nothing writes nothing**: no row update and no audit
 * row (Q-4 a). The audit row names each changed field with its before and
 * after value, except `account_no`, `iban` and `swift`, which are named as
 * changed and never carry a value (AC-73).
 */
final class UpdateFinancialAccountHandler
{
    public const ACTION = 'financial_account_updated';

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
    public function handle(UpdateFinancialAccount $command): FinancialAccountView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_MANAGE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $changes = FinancialAccountInput::forUpdate($command->body);
        $id = Input::id($command->financialAccountId, 'financial_account_id');

        return $this->tenant->get()->transaction(fn (): FinancialAccountView => $this->update($changes, $id, $actorId), 2);
    }

    private function update(FinancialAccountChanges $changes, string $id, string $actorId): FinancialAccountView
    {
        $row = FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id');

        $this->assertBankDetailsAllowed($changes, $row);

        $diff = $this->diff($changes, $row);

        if (array_key_exists('allow_negative', $diff) && $diff['allow_negative'] === false) {
            $balance = $this->ledger->balanceUnlocked((string) $row->account_id);

            if (BigDecimal::of($balance)->isNegative()) {
                throw FinanceRefused::because(
                    FinanceRefusal::BalanceNegative,
                    'The balance is below zero, so the account cannot be made to refuse a negative balance.',
                    'allow_negative',
                    ['balance' => $balance],
                );
            }
        }

        if ($diff === []) {
            return $this->view($row);
        }

        $this->writer->update($id, $diff, $this->clock->timestamp());

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'financial_account',
            $id,
            null,
            ['changes' => $this->auditChanges($changes, $row, $diff)],
        );

        return $this->view(FinancialAccountRefusals::live($this->rows->anyForUpdate($id), $id, 'financial_account_id'));
    }

    /**
     * A bank detail is a value only a bank account may carry (AC-12); clearing
     * one on any type is accepted.
     */
    private function assertBankDetailsAllowed(FinancialAccountChanges $changes, object $row): void
    {
        if ($row->type === 'bank' || ! $changes->setsBankDetails()) {
            return;
        }

        foreach (FinancialAccountInput::BANK_FIELDS as $field) {
            if (($changes->values[$field] ?? null) !== null) {
                throw FinanceRefused::validation($field, "The {$field} is accepted for a bank account only.");
            }
        }
    }

    /**
     * The columns whose supplied value differs from the stored one.
     *
     * @return array<string, string|bool|null>
     */
    private function diff(FinancialAccountChanges $changes, object $row): array
    {
        $diff = [];

        foreach ($changes->columns() as $column => $value) {
            $stored = $row->{$column};

            $current = $column === 'allow_negative' ? (bool) $stored : ($stored === null ? null : (string) $stored);

            if ($current !== $value) {
                $diff[$column] = $value;
            }
        }

        return $diff;
    }

    /**
     * `{field: {before, after}}` keyed by request field, and `{changed: true}`
     * with no value for the three secret ones (AC-73).
     *
     * @param  array<string, string|bool|null>  $diff
     * @return array<string, array<string, mixed>>
     */
    private function auditChanges(FinancialAccountChanges $changes, object $row, array $diff): array
    {
        $audited = [];

        foreach (array_keys($changes->values) as $field) {
            $column = FinancialAccountChanges::column($field);

            if (! array_key_exists($column, $diff)) {
                continue;
            }

            if (in_array($column, BankDetails::SECRET, true)) {
                $audited[$field] = ['changed' => true];

                continue;
            }

            $before = $row->{$column};

            $audited[$field] = [
                'before' => $column === 'allow_negative' ? (bool) $before : ($before === null ? null : (string) $before),
                'after' => $diff[$column],
            ];
        }

        return $audited;
    }

    private function view(object $row): FinancialAccountView
    {
        return FinancialAccountView::fromRow($row, $this->ledger->balanceUnlocked((string) $row->account_id), true);
    }
}
