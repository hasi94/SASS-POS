<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Raw bank transaction rows with their raw two-line entries (T-043 plan
 * "Files to change", the {@see CashSeed} shape): the fixtures the handlers
 * cannot build themselves, a `reconciled` or `cleared` movement, an entry of
 * the wrong shape, a transfer leg beside a bank transaction.
 *
 * Direct inserts only, and only in tests. {@see CashSeed::clear()} already
 * deletes `bank_transactions` first, so a test that seeds through this class
 * is cleaned the same way.
 */
final class BankTransactionSeed
{
    public static function connection(): Connection
    {
        return FinanceSeed::connection();
    }

    /**
     * One movement of a single-account type and its entry, both written raw, the
     * way the post handler would write them: money in debits the financial
     * account's ledger account on line 1 and credits the counter account on
     * line 2; money out is the other way round. `$amount` is the stored signed
     * amount. Returns the movement id and its entry id.
     *
     * @param  array<string, mixed>  $overrides  columns of the movement row
     * @return array{id: string, entry: string}
     */
    public static function movement(
        string $periodId,
        string $financialAccountId,
        string $counterAccountId,
        string $type = 'deposit',
        string $amount = '10.0000',
        string $date = '2026-03-15',
        array $overrides = [],
    ): array {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));
        $ledger = (string) self::connection()->table('financial_accounts')->where('id', $financialAccountId)->value('account_id');
        $magnitude = ltrim($amount, '-');
        $in = ! str_starts_with($amount, '-');

        $entry = CashSeed::entry(
            $periodId,
            $date,
            $in
                ? [[$ledger, $magnitude, '0.0000'], [$counterAccountId, '0.0000', $magnitude]]
                : [[$counterAccountId, $magnitude, '0.0000'], [$ledger, '0.0000', $magnitude]],
            'posted',
            ['source_type' => 'bank_transaction', 'source_id' => $id, 'source_purpose' => $type],
        );

        CashSeed::leg($financialAccountId, array_merge([
            'id' => $id,
            'type' => $type,
            'amount' => $amount,
            'transaction_date' => $date,
            'journal_entry_id' => $entry,
        ], $overrides));

        return ['id' => $id, 'entry' => $entry];
    }

    /**
     * The entry of a movement, deleted line by line and rebuilt to a wrong
     * shape: `$lineNumbers` are the `line_no` values the entry is left with, each
     * line on `$accountId`. Corrupt data, on purpose.
     *
     * @param  list<int>  $lineNumbers
     */
    public static function reshapeLines(string $entryId, array $lineNumbers, string $accountId): void
    {
        self::connection()->table('journal_lines')->where('entry_id', $entryId)->delete();

        foreach ($lineNumbers as $number) {
            self::connection()->table('journal_lines')->insert([
                'id' => strtoupper((string) Str::ulid()),
                'entry_id' => $entryId,
                'line_no' => $number,
                'account_id' => $accountId,
                'debit' => '1.0000',
                'credit' => '0.0000',
                'created_at' => FinanceSeed::NOW,
            ]);
        }
    }

    /**
     * The movement row as stored, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function row(string $id): ?array
    {
        $row = self::connection()->table('bank_transactions')->where('id', $id)->first();

        return $row === null ? null : (array) $row;
    }
}
