<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Finance\Cash\BankTransactionDraft;
use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionRecord;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionSummary;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\BankTransactionView;
use RuntimeException;
use ValueError;

/*
|--------------------------------------------------------------------------
| One stored movement read as a bank transaction (T-043 plan step B1; Ruling 2;
| AC-20, AC-27, AC-28, AC-41)
|--------------------------------------------------------------------------
|
| Pure, over hand-built rows and lines. The counter account is derived from the
| entry's two lines (line 2 for money in, line 1 for money out); anything but
| exactly two lines numbered 1 and 2 is corrupt data and a RuntimeException.
*/

const BTR_ID = '01HZ0000000000000000000071';
const BTR_ACCOUNT = '01HZ0000000000000000000072';
const BTR_LEDGER = '01HZ0000000000000000000073';
const BTR_COUNTER = '01HZ0000000000000000000074';
const BTR_ENTRY = '01HZ0000000000000000000075';

/**
 * A stored movement as the builder returns it.
 *
 * @param  array<string, mixed>  $over
 */
function btrRow(array $over = []): object
{
    return (object) array_merge([
        'id' => BTR_ID, 'financial_account_id' => BTR_ACCOUNT, 'type' => 'deposit', 'transaction_date' => '2026-03-15', 'amount' => '125.5000',
        'reference' => 'REF-1', 'contra_financial_account_id' => null, 'description' => 'Owner top-up', 'status' => 'pending',
        'journal_entry_id' => BTR_ENTRY, 'transfer_id' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null,
        'reversed_at' => null, 'reversed_by' => null, 'created_by' => 'ACTOR', 'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
    ], $over);
}

/**
 * A stored line, as the builder returns it.
 */
function btrLine(int $number, string $account, string $debit, string $credit): object
{
    return (object) ['line_no' => $number, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit];
}

/**
 * The two lines of one entry: line 1 a debit, line 2 a credit, of 10.0000, which is the shape money in and money out both have.
 *
 * @return list<object>
 */
function btrLines(string $first, string $second, int $firstNo = 1, int $secondNo = 2): array
{
    return [btrLine($firstNo, $first, '10.0000', '0.0000'), btrLine($secondNo, $second, '0.0000', '10.0000')];
}

/**
 * The request that would have made the stored row, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 */
function btrDraft(array $over = []): BankTransactionDraft
{
    $body = array_merge([
        'bank_transaction_id' => BTR_ID, 'financial_account_id' => BTR_ACCOUNT, 'type' => 'deposit', 'amount' => '125.5', 'transaction_date' => '2026-03-15',
        'counter_account_id' => BTR_COUNTER, 'reference' => 'REF-1', 'description' => 'Owner top-up',
    ], $over);

    return BankTransactionInput::rest(BankTransactionInput::head($body), $body);
}

it('reads the counter account from line 2 for money in and line 1 for money out', function () {
    $in = BankTransactionRecord::of(btrRow(['amount' => '10.0000']), btrLines(BTR_LEDGER, BTR_COUNTER));
    $out = BankTransactionRecord::of(btrRow(['type' => 'withdrawal', 'amount' => '-10.0000']), btrLines(BTR_COUNTER, BTR_LEDGER));

    expect($in->counterAccountId())->toBe(BTR_COUNTER)
        ->and($in->isMoneyIn())->toBeTrue()
        ->and($out->counterAccountId())->toBe(BTR_COUNTER)
        ->and($out->isMoneyIn())->toBeFalse()
        ->and($in->magnitude()->__toString())->toBe('10.0000')
        ->and($out->magnitude()->__toString())->toBe('10.0000');
});

it('upper-cases the account it reads back', function () {
    $record = BankTransactionRecord::of(btrRow(), btrLines(BTR_LEDGER, strtolower(BTR_COUNTER)));

    expect($record->counterAccountId())->toBe(BTR_COUNTER);
});

it('treats an entry that is not exactly two lines numbered 1 and 2 as corrupt data (AC-20)', function (array $lines) {
    expect(fn () => BankTransactionRecord::of(btrRow(), $lines))->toThrow(RuntimeException::class);
})->with([
    'no lines' => [[]],
    'one line' => [[btrLine(1, BTR_LEDGER, '10.0000', '0.0000')]],
    'three lines' => [[btrLine(1, BTR_LEDGER, '10.0000', '0.0000'), btrLine(2, BTR_COUNTER, '0.0000', '10.0000'), btrLine(3, BTR_COUNTER, '0.0000', '10.0000')]],
    'numbers 1 and 3' => [btrLines(BTR_LEDGER, BTR_COUNTER, 1, 3)],
    'numbers 2 and 3' => [btrLines(BTR_LEDGER, BTR_COUNTER, 2, 3)],
    'numbers 2 and 1' => [btrLines(BTR_LEDGER, BTR_COUNTER, 2, 1)],
]);

it('treats two lines that are not a debit then a credit on two different accounts as corrupt data, whatever the amount\'s sign (S-1)', function (array $lines) {
    foreach (['10.0000', '-10.0000'] as $amount) {
        expect(fn () => BankTransactionRecord::of(btrRow(['amount' => $amount]), $lines))->toThrow(RuntimeException::class, BTR_ID);
    }
})->with([
    'a credit on line 1 and a debit on line 2' => [[btrLine(1, BTR_LEDGER, '0.0000', '10.0000'), btrLine(2, BTR_COUNTER, '10.0000', '0.0000')]],
    'two debits' => [[btrLine(1, BTR_LEDGER, '10.0000', '0.0000'), btrLine(2, BTR_COUNTER, '10.0000', '0.0000')]],
    'two credits' => [[btrLine(1, BTR_LEDGER, '0.0000', '10.0000'), btrLine(2, BTR_COUNTER, '0.0000', '10.0000')]],
    'a zero line 1' => [[btrLine(1, BTR_LEDGER, '0.0000', '0.0000'), btrLine(2, BTR_COUNTER, '0.0000', '10.0000')]],
    'a zero line 2' => [[btrLine(1, BTR_LEDGER, '10.0000', '0.0000'), btrLine(2, BTR_COUNTER, '0.0000', '0.0000')]],
    'a line that is both a debit and a credit' => [[btrLine(1, BTR_LEDGER, '10.0000', '5.0000'), btrLine(2, BTR_COUNTER, '0.0000', '10.0000')]],
    'the same account on both lines' => [btrLines(BTR_LEDGER, BTR_LEDGER)],
    'the same account in another letter case' => [btrLines(BTR_LEDGER, strtolower(BTR_LEDGER))],
]);

it('reads the lines of either direction when line 1 is the debit and line 2 the credit on two different accounts (S-1)', function () {
    $in = BankTransactionRecord::of(btrRow(['amount' => '10.0000']), btrLines(BTR_LEDGER, BTR_COUNTER));
    $out = BankTransactionRecord::of(btrRow(['type' => 'withdrawal', 'amount' => '-10.0000']), btrLines(BTR_COUNTER, BTR_LEDGER));

    expect($in->counterAccountId())->toBe(BTR_COUNTER)->and($out->counterAccountId())->toBe(BTR_COUNTER);
});

it('reads no lines for a transfer leg and has no counter account for it', function (string $type) {
    $record = BankTransactionRecord::of(btrRow(['type' => $type, 'transfer_id' => BTR_ENTRY, 'contra_financial_account_id' => BTR_LEDGER]), []);

    expect($record->isTransferLeg())->toBeTrue()
        ->and($record->counterAccountId())->toBeNull();
})->with(['transfer_out', 'transfer_in']);

it('recognises a transfer row by its type or by its transfer id, and a bank transaction by neither', function () {
    expect(BankTransactionRecord::isTransferRow(btrRow(['type' => 'transfer_out', 'transfer_id' => BTR_ENTRY])))->toBeTrue()
        ->and(BankTransactionRecord::isTransferRow(btrRow(['type' => 'transfer_in', 'transfer_id' => null])))->toBeTrue()
        ->and(BankTransactionRecord::isTransferRow(btrRow(['type' => 'deposit', 'transfer_id' => BTR_ENTRY])))->toBeTrue()
        ->and(BankTransactionRecord::isTransferRow(btrRow()))->toBeFalse()
        ->and(BankTransactionRecord::of(btrRow(), btrLines(BTR_LEDGER, BTR_COUNTER))->isTransferLeg())->toBeFalse();
});

it('reads an expense payment row as a money-out, not a transfer leg: its lines are read and the counter account is line 1 (T-046 AC-46, AC-69)', function () {
    $row = btrRow(['type' => 'expense_payment', 'amount' => '-10.0000']);
    $record = BankTransactionRecord::of($row, btrLines(BTR_COUNTER, BTR_LEDGER));

    expect(BankTransactionRecord::isTransferRow($row))->toBeFalse()
        ->and($record->isTransferLeg())->toBeFalse()
        ->and($record->type())->toBe(BankTransactionType::ExpensePayment)
        ->and($record->counterAccountId())->toBe(BTR_COUNTER)
        ->and($record->isMoneyIn())->toBeFalse()
        ->and($record->magnitude()->__toString())->toBe('10.0000');
});

it('still treats an expense payment row that names a transfer as a transfer row', function () {
    expect(BankTransactionRecord::isTransferRow(btrRow(['type' => 'expense_payment', 'transfer_id' => BTR_ENTRY])))->toBeTrue();
});

it('treats an expense payment whose entry is corrupt as corrupt data (T-046 AC-42)', function (array $lines) {
    expect(fn () => BankTransactionRecord::of(btrRow(['type' => 'expense_payment', 'amount' => '-10.0000']), $lines))->toThrow(RuntimeException::class, BTR_ID);
})->with([
    'no lines' => [[]],
    'one line' => [[btrLine(1, BTR_COUNTER, '10.0000', '0.0000')]],
    'numbers 1 and 3' => [btrLines(BTR_COUNTER, BTR_LEDGER, 1, 3)],
    'a credit first' => [[btrLine(1, BTR_COUNTER, '0.0000', '10.0000'), btrLine(2, BTR_LEDGER, '10.0000', '0.0000')]],
    'one account twice' => [btrLines(BTR_LEDGER, BTR_LEDGER)],
]);

it('treats a stored type the enum does not know as corrupt data, not as a refusal', function () {
    expect(fn () => BankTransactionRecord::isTransferRow(btrRow(['type' => 'mystery'])))->toThrow(ValueError::class);
});

it('says the status, the cancelled and reconciled flags and the type', function () {
    $pending = BankTransactionRecord::of(btrRow(), btrLines(BTR_LEDGER, BTR_COUNTER));
    $cancelled = BankTransactionRecord::of(btrRow(['status' => 'cancelled']), btrLines(BTR_LEDGER, BTR_COUNTER));
    $reconciled = BankTransactionRecord::of(btrRow(['status' => 'reconciled']), btrLines(BTR_LEDGER, BTR_COUNTER));

    expect($pending->status())->toBe(BankTransactionStatus::Pending)
        ->and($pending->isCancelled())->toBeFalse()->and($pending->isReconciled())->toBeFalse()
        ->and($cancelled->isCancelled())->toBeTrue()->and($reconciled->isReconciled())->toBeTrue()
        ->and($pending->type())->toBe(BankTransactionType::Deposit);
});

it('matches the request that made it, comparing the amount as a number and the text after trimming (AC-27)', function () {
    $record = BankTransactionRecord::of(btrRow(), btrLines(BTR_LEDGER, BTR_COUNTER));

    expect($record->matches(btrDraft()))->toBeTrue()
        ->and($record->matches(btrDraft(['amount' => '125.5000'])))->toBeTrue()
        ->and($record->matches(btrDraft(['amount' => '125.50'])))->toBeTrue()
        ->and($record->matches(btrDraft(['reference' => ' REF-1 ', 'description' => '  Owner top-up'])))->toBeTrue();
});

it('does not match when any single compared field differs (AC-28)', function (array $over) {
    $record = BankTransactionRecord::of(btrRow(), btrLines(BTR_LEDGER, BTR_COUNTER));

    expect($record->matches(btrDraft($over)))->toBeFalse();
})->with([
    'financial account' => [['financial_account_id' => BTR_COUNTER]],
    'type' => [['type' => 'interest']],
    'amount' => [['amount' => '125.5001']],
    'date' => [['transaction_date' => '2026-03-16']],
    'counter account' => [['counter_account_id' => BTR_LEDGER]],
    'reference' => [['reference' => 'REF-2']],
    'reference removed' => [['reference' => null]],
    'description' => [['description' => 'Other']],
    'description removed' => [['description' => '']],
]);

it('compares the direction through the sign: the same magnitude the other way does not match', function () {
    $out = BankTransactionRecord::of(btrRow(['type' => 'adjustment', 'amount' => '-9.0000', 'description' => 'Count']), btrLines(BTR_COUNTER, BTR_LEDGER));

    $sameWay = btrDraft(['type' => 'adjustment', 'direction' => 'out', 'amount' => '9', 'description' => 'Count']);
    $otherWay = btrDraft(['type' => 'adjustment', 'direction' => 'in', 'amount' => '9', 'description' => 'Count']);

    expect($out->matches($sameWay))->toBeTrue()->and($out->matches($otherWay))->toBeFalse();
});

it('ignores the actor and the timestamps when it compares', function () {
    $record = BankTransactionRecord::of(
        btrRow(['created_by' => 'SOMEONE-ELSE', 'created_at' => '2020-01-01 00:00:00.000', 'updated_at' => '2020-01-02 00:00:00.000', 'status' => 'cancelled']),
        btrLines(BTR_LEDGER, BTR_COUNTER),
    );

    expect($record->matches(btrDraft()))->toBeTrue();
});

it('says a reversal request carries the stored date and reason only for a cancelled movement (AC-41)', function () {
    $cancelled = BankTransactionRecord::of(
        btrRow(['status' => 'cancelled', 'reversal_date' => '2026-04-01', 'reversal_reason' => 'Entered twice']),
        btrLines(BTR_LEDGER, BTR_COUNTER),
    );
    $pending = BankTransactionRecord::of(btrRow(['reversal_date' => '2026-04-01', 'reversal_reason' => 'Entered twice']), btrLines(BTR_LEDGER, BTR_COUNTER));

    $same = BankTransactionInput::forReverse(['bank_transaction_id' => BTR_ID, 'reversal_date' => '2026-04-01', 'reason' => ' Entered twice ']);
    $otherDate = BankTransactionInput::forReverse(['bank_transaction_id' => BTR_ID, 'reversal_date' => '2026-04-02', 'reason' => 'Entered twice']);
    $otherReason = BankTransactionInput::forReverse(['bank_transaction_id' => BTR_ID, 'reversal_date' => '2026-04-01', 'reason' => 'Another']);

    expect($cancelled->reversedAs($same))->toBeTrue()
        ->and($cancelled->reversedAs($otherDate))->toBeFalse()
        ->and($cancelled->reversedAs($otherReason))->toBeFalse()
        ->and($pending->reversedAs($same))->toBeFalse();
});

it('builds the view and the summary from the stored row, signed and in four decimals, with no bank detail', function () {
    $record = BankTransactionRecord::of(btrRow(['type' => 'bank_charge', 'amount' => '-3.5']), btrLines(BTR_COUNTER, BTR_LEDGER));
    $view = BankTransactionView::fromRecord($record, [BTR_ENTRY => 'JE-000007'], true);

    expect($view->amount)->toBe('-3.5000')
        ->and($view->counterAccountId)->toBe(BTR_COUNTER)
        ->and($view->journalEntryNumber)->toBe('JE-000007')
        ->and($view->replayed)->toBeTrue()
        ->and($view->transferId)->toBeNull()
        ->and($view->contraFinancialAccountId)->toBeNull()
        ->and(array_keys($view->toArray()))->toBe([
            'bank_transaction_id', 'financial_account_id', 'type', 'amount', 'transaction_date', 'counter_account_id', 'reference', 'description',
            'status', 'journal_entry_id', 'journal_entry_number', 'created_by', 'created_at', 'reversal_entry_id', 'reversal_entry_number',
            'reversal_date', 'reversal_reason', 'reversed_at', 'reversed_by', 'transfer_id', 'contra_financial_account_id', 'replayed',
        ]);

    $summary = BankTransactionSummary::fromRow(btrRow(['amount' => '-3.5']));

    expect($summary->toArray())->toBe([
        'bank_transaction_id' => BTR_ID, 'type' => 'deposit', 'amount' => '-3.5000', 'transaction_date' => '2026-03-15', 'reference' => 'REF-1',
        'status' => 'pending', 'journal_entry_id' => BTR_ENTRY, 'transfer_id' => null,
    ]);
});

it('shows a transfer leg through the view with its transfer and contra account and no counter account', function () {
    $leg = btrRow(['type' => 'transfer_in', 'amount' => '2.0000', 'transfer_id' => BTR_ENTRY, 'contra_financial_account_id' => BTR_LEDGER]);
    $view = BankTransactionView::fromRecord(BankTransactionRecord::of($leg, []), [], false);

    expect($view->transferId)->toBe(BTR_ENTRY)
        ->and($view->contraFinancialAccountId)->toBe(BTR_LEDGER)
        ->and($view->counterAccountId)->toBeNull()
        ->and($view->journalEntryNumber)->toBeNull();
});
