<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Rows in a fixture tenant's cash and bank tables, written directly (T-042
 * plan step A2, the {@see JournalSeed} shape). It builds on {@see JournalSeed}:
 * the year, the accounts and the actors come from {@see FinanceSeed}, and this
 * class adds raw financial accounts, raw movement rows and raw journal entries
 * with their lines.
 *
 * **Why `clear()` exists.** `bank_transactions` keys onto `financial_accounts`
 * and onto `journal_entries`, and `financial_accounts` keys onto `accounts`,
 * all RESTRICT, so a test that wrote any of them cannot empty the journal or
 * the chart until they are gone. A test that seeds cash rows calls
 * {@see self::clear()} instead of {@see JournalSeed::clear()}.
 *
 * Direct inserts only, and only in tests: the application's writers are the
 * Finance package's own classes under `Cash/` and `Journal/`.
 */
final class CashSeed
{
    public static function connection(): Connection
    {
        return FinanceSeed::connection();
    }

    /**
     * Delete every movement and financial account, then everything
     * {@see JournalSeed::clear()} deletes.
     */
    public static function clear(): void
    {
        $connection = self::connection();

        $connection->table('bank_transactions')->delete();
        $connection->table('financial_accounts')->delete();

        JournalSeed::clear();
    }

    /**
     * One financial account row, written raw. The code defaults to a fresh
     * upper-case one so two calls never collide.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function financialAccount(string $ledgerAccountId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('financial_accounts')->insert(array_merge([
            'id' => $id,
            'code' => 'FA-'.substr($id, -8),
            'name' => 'Financial account '.substr($id, -8),
            'type' => 'cash_drawer',
            'account_id' => $ledgerAccountId,
            'branch_id' => null,
            'bank_name' => null,
            'branch_name' => null,
            'account_no' => null,
            'iban' => null,
            'swift' => null,
            'is_active' => true,
            'allow_negative' => false,
            'notes' => null,
            'created_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One movement row, written raw.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function leg(string $financialAccountId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('bank_transactions')->insert(array_merge([
            'id' => $id,
            'financial_account_id' => $financialAccountId,
            'type' => 'transfer_out',
            'transaction_date' => '2026-03-15',
            'amount' => '-10.0000',
            'reference' => null,
            'contra_financial_account_id' => null,
            'description' => null,
            'status' => 'pending',
            'journal_entry_id' => null,
            'transfer_id' => null,
            'reversal_entry_id' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'created_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One journal entry with its lines, written raw: the way a posting by any
     * other path would look to a balance read. `$lines` is a list of
     * `[account id, debit, credit]`. The entry's totals are the debits and
     * the credits as given, so an unbalanced fixture is possible on purpose.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     * @param  array<string, mixed>  $overrides
     */
    public static function entry(string $periodId, string $date, array $lines, string $status = 'posted', array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));
        $debit = '0';
        $credit = '0';

        foreach ($lines as [, $lineDebit, $lineCredit]) {
            $debit = bcadd($debit, $lineDebit, 4);
            $credit = bcadd($credit, $lineCredit, 4);
        }

        self::connection()->table('journal_entries')->insert(array_merge([
            'id' => $id,
            'number' => 'RAW-'.substr($id, -10),
            'entry_date' => $date,
            'period_id' => $periodId,
            'branch_id' => null,
            'source_type' => 'manual',
            'source_id' => null,
            'source_purpose' => null,
            'status' => $status,
            'total_debit' => $debit,
            'total_credit' => $credit,
            'description' => null,
            'reversal_of_id' => null,
            'reversed_by_id' => null,
            'payload_fingerprint' => str_repeat('0', 64),
            'posted_at' => FinanceSeed::NOW,
            'posted_by' => null,
            'is_auto' => true,
            'created_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
        ], $overrides));

        foreach ($lines as $index => [$accountId, $lineDebit, $lineCredit]) {
            self::connection()->table('journal_lines')->insert([
                'id' => strtoupper((string) Str::ulid()),
                'entry_id' => $id,
                'line_no' => $index + 1,
                'account_id' => $accountId,
                'debit' => $lineDebit,
                'credit' => $lineCredit,
                'created_at' => FinanceSeed::NOW,
            ]);
        }

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function financialAccountRow(string $id): ?array
    {
        $row = self::connection()->table('financial_accounts')->where('id', $id)->first();

        return $row === null ? null : (array) $row;
    }
}
