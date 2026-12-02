<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseDraft;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseRecord;
use Flexipos\Finance\Expenses\ExpenseSummary;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\PaymentDraft;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| The expense record: what a view may say, and when the data is corrupt
| (T-046 plan step C3; AC-20, AC-21, AC-39, AC-42, AC-47, AC-57, AC-58)
|--------------------------------------------------------------------------
|
| Pure, over hand-built rows. An unpaid expense carries no payment fact; a paid
| one names every fact of AC-47. A payment whose movement is missing, whose
| movement or entry id is null, or whose entry is not exactly two lines numbered
| 1 and 2, a debit then a credit, on two different accounts, is corrupt data and
| a RuntimeException, never a refusal and never a guess (the K04 lesson: a
| both-sided second line and a zero second line included).
*/

const EXREC_EXPENSE = '01HZ000000000000000000EX01';
const EXREC_CATEGORY = '01HZ000000000000000000CA01';
const EXREC_BRANCH = '01HZ000000000000000000BR01';
const EXREC_PAYMENT = '01HZ000000000000000000PA01';
const EXREC_ACCOUNT = '01HZ000000000000000000FA01';
const EXREC_MOVEMENT = '01HZ000000000000000000MV01';
const EXREC_ENTRY = '01HZ000000000000000000EN01';
const EXREC_REVERSAL = '01HZ000000000000000000EN02';
const EXREC_RECORDER = '01HZ000000000000000000EM01';
const EXREC_PAYER = '01HZ000000000000000000EM02';
const EXREC_ACCOUNT_A = '01HZ000000000000000000AC01';
const EXREC_ACCOUNT_B = '01HZ000000000000000000AC02';

/**
 * @param  array<string, mixed>  $overrides
 */
function exrecExpense(array $overrides = []): object
{
    return (object) array_merge([
        'id' => EXREC_EXPENSE, 'category_id' => EXREC_CATEGORY, 'category_code' => 'RENT', 'branch_id' => EXREC_BRANCH,
        'expense_date' => '2026-03-10', 'amount' => '25.5000', 'reference' => 'INV-1', 'description' => 'Office rent',
        'status' => 'submitted', 'created_by' => EXREC_RECORDER, 'created_at' => '2026-03-10 09:00:00.000',
        'approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'rejected_at' => null, 'rejected_reason' => null,
        'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null, 'posted_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function exrecPayment(array $overrides = []): object
{
    return (object) array_merge([
        'id' => EXREC_PAYMENT, 'expense_id' => EXREC_EXPENSE, 'financial_account_id' => EXREC_ACCOUNT, 'payment_date' => '2026-03-15',
        'amount' => '25.5000', 'reference' => 'CHQ-9', 'status' => 'paid', 'bank_transaction_id' => EXREC_MOVEMENT,
        'journal_entry_id' => EXREC_ENTRY, 'created_by' => EXREC_PAYER, 'reversal_entry_id' => null, 'reversal_date' => null,
        'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null,
    ], $overrides);
}

function exrecMovement(): object
{
    return (object) ['id' => EXREC_MOVEMENT, 'type' => 'expense_payment', 'status' => 'pending'];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function exrecLine(int $number, string $account, string $debit, string $credit, array $overrides = []): object
{
    return (object) array_merge(['line_no' => $number, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit], $overrides);
}

/**
 * The two lines of a payment: the expense account debited, the financial account's ledger account credited.
 *
 * @return list<object>
 */
function exrecLines(): array
{
    return [exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '25.5000')];
}

function exrecPaidRecord(): ExpenseRecord
{
    return ExpenseRecord::of(
        exrecExpense(['status' => 'paid', 'approved_by' => EXREC_PAYER, 'approved_at' => '2026-03-11 09:00:00.000', 'posted_at' => '2026-03-15 10:00:00.000']),
        exrecPayment(),
        exrecMovement(),
        exrecLines(),
    );
}

it('builds an unpaid expense with no payment fact at all (AC-47, AC-57)', function () {
    $view = ExpenseView::fromRecord(ExpenseRecord::of(exrecExpense(), null, null, []), [], false)->toArray();

    foreach (['paid_at', 'expense_payment_id', 'financial_account_id', 'payment_date', 'payment_reference', 'payment_status', 'bank_transaction_id', 'journal_entry_id', 'journal_entry_number', 'paid_by', 'reversal_date', 'reversal_reason', 'reversal_entry_id', 'reversal_entry_number', 'reversed_at', 'reversed_by'] as $key) {
        expect(array_key_exists($key, $view))->toBeTrue($key)
            ->and(array_key_exists($key, $view) ? $view[$key] : 'missing')->toBeNull($key);
    }

    expect($view['expense_id'])->toBe(EXREC_EXPENSE)
        ->and($view['category_code'])->toBe('RENT')
        ->and($view['amount'])->toBe('25.5000')
        ->and($view['recorded_by'])->toBe(EXREC_RECORDER)
        ->and($view['recorded_at'])->toBe('2026-03-10 09:00:00.000')
        ->and($view['status'])->toBe('submitted')
        ->and($view['replayed'])->toBeFalse();
});

it('names every fact of AC-47 on a paid expense, with the entry number read from the numbers it is given', function () {
    $view = ExpenseView::fromRecord(exrecPaidRecord(), [EXREC_ENTRY => 'JE-000007'], true)->toArray();

    expect($view['status'])->toBe('paid')
        ->and($view['paid_at'])->toBe('2026-03-15 10:00:00.000')
        ->and($view['expense_payment_id'])->toBe(EXREC_PAYMENT)
        ->and($view['financial_account_id'])->toBe(EXREC_ACCOUNT)
        ->and($view['payment_date'])->toBe('2026-03-15')
        ->and($view['payment_reference'])->toBe('CHQ-9')
        ->and($view['payment_status'])->toBe('paid')
        ->and($view['bank_transaction_id'])->toBe(EXREC_MOVEMENT)
        ->and($view['journal_entry_id'])->toBe(EXREC_ENTRY)
        ->and($view['journal_entry_number'])->toBe('JE-000007')
        ->and($view['paid_by'])->toBe(EXREC_PAYER)
        ->and($view['approved_by'])->toBe(EXREC_PAYER)
        ->and($view['approved_at'])->toBe('2026-03-11 09:00:00.000')
        ->and($view['reversal_entry_id'])->toBeNull()
        ->and($view['replayed'])->toBeTrue();
});

it('names the reversal record and both entry numbers on a reversed expense (AC-57)', function () {
    $record = ExpenseRecord::of(
        exrecExpense(['status' => 'reversed', 'posted_at' => '2026-03-15 10:00:00.000']),
        exrecPayment([
            'status' => 'cancelled', 'reversal_entry_id' => EXREC_REVERSAL, 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Wrong account',
            'reversed_at' => '2026-03-20 08:00:00.000', 'reversed_by' => EXREC_RECORDER,
        ]),
        exrecMovement(),
        exrecLines(),
    );

    $view = ExpenseView::fromRecord($record, [EXREC_ENTRY => 'JE-000007', EXREC_REVERSAL => 'JE-000009'], false)->toArray();

    expect($view['payment_status'])->toBe('cancelled')
        ->and($view['reversal_date'])->toBe('2026-03-20')
        ->and($view['reversal_reason'])->toBe('Wrong account')
        ->and($view['reversal_entry_id'])->toBe(EXREC_REVERSAL)
        ->and($view['reversal_entry_number'])->toBe('JE-000009')
        ->and($view['reversed_at'])->toBe('2026-03-20 08:00:00.000')
        ->and($view['reversed_by'])->toBe(EXREC_RECORDER)
        ->and($view['journal_entry_number'])->toBe('JE-000007');
});

it('names the decision facts of a rejected and of a cancelled expense (AC-57)', function () {
    $rejected = ExpenseView::fromRecord(ExpenseRecord::of(exrecExpense([
        'status' => 'rejected', 'rejected_by' => EXREC_PAYER, 'rejected_at' => '2026-03-11 09:00:00.000', 'rejected_reason' => 'Not needed',
    ]), null, null, []), [], false)->toArray();

    $cancelled = ExpenseView::fromRecord(ExpenseRecord::of(exrecExpense([
        'status' => 'cancelled', 'cancelled_by' => EXREC_RECORDER, 'cancelled_at' => '2026-03-12 09:00:00.000', 'cancel_reason' => 'Withdrawn',
    ]), null, null, []), [], false)->toArray();

    expect($rejected['rejected_by'])->toBe(EXREC_PAYER)
        ->and($rejected['rejected_at'])->toBe('2026-03-11 09:00:00.000')
        ->and($rejected['rejected_reason'])->toBe('Not needed')
        ->and($rejected['approved_by'])->toBeNull()
        ->and($cancelled['cancelled_by'])->toBe(EXREC_RECORDER)
        ->and($cancelled['cancelled_at'])->toBe('2026-03-12 09:00:00.000')
        ->and($cancelled['cancel_reason'])->toBe('Withdrawn');
});

it('is corrupt data, a RuntimeException, when the movement or an id of a payment is missing (AC-42)', function (string $what) {
    $payment = exrecPayment($what === 'null movement id' ? ['bank_transaction_id' => null] : ($what === 'null entry id' ? ['journal_entry_id' => null] : []));
    $movement = $what === 'no movement row' ? null : exrecMovement();

    expect(fn () => ExpenseRecord::of(exrecExpense(['status' => 'paid']), $payment, $movement, exrecLines()))->toThrow(RuntimeException::class);
})->with(['no movement row' => ['no movement row'], 'null movement id' => ['null movement id'], 'null entry id' => ['null entry id']]);

/**
 * Every wrong shape of a payment's entry, each a RuntimeException (AC-42, the K04 lesson).
 *
 * @return array<string, array{0: list<object>}>
 */
function exrecCorruptLines(): array
{
    return [
        'no lines' => [[]],
        'one line' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000')]],
        'three lines' => [[...exrecLines(), exrecLine(3, EXREC_ACCOUNT_A, '1.0000', '0.0000')]],
        'numbered 1 and 3' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(3, EXREC_ACCOUNT_B, '0.0000', '25.5000')]],
        'numbered 2 and 1' => [[exrecLine(2, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(1, EXREC_ACCOUNT_B, '0.0000', '25.5000')]],
        'a credit first' => [[exrecLine(1, EXREC_ACCOUNT_A, '0.0000', '25.5000'), exrecLine(2, EXREC_ACCOUNT_B, '25.5000', '0.0000')]],
        'two debits' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '25.5000', '0.0000')]],
        'two credits' => [[exrecLine(1, EXREC_ACCOUNT_A, '0.0000', '25.5000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '25.5000')]],
        'one account twice' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_A, '0.0000', '25.5000')]],
        'one account twice in another case' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, strtolower(EXREC_ACCOUNT_A), '0.0000', '25.5000')]],
        'a zero second line' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '0.0000')]],
        'a both-sided second line' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '5.0000', '25.5000')]],
        'a zero first line' => [[exrecLine(1, EXREC_ACCOUNT_A, '0.0000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '25.5000')]],
        'a both-sided first line' => [[exrecLine(1, EXREC_ACCOUNT_A, '25.5000', '5.0000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '25.5000')]],
    ];
}

it('is corrupt data, a RuntimeException, when the entry of a payment is not exactly its two lines (AC-42)', function (array $lines) {
    expect(fn () => ExpenseRecord::of(exrecExpense(['status' => 'paid']), exrecPayment(), exrecMovement(), $lines))->toThrow(RuntimeException::class);
})->with(exrecCorruptLines());

it('accepts the two lines of a payment whatever the case of their account ids, and an unpaid expense ignores the lines it is given', function () {
    $lower = [exrecLine(1, strtolower(EXREC_ACCOUNT_A), '25.5000', '0.0000'), exrecLine(2, EXREC_ACCOUNT_B, '0.0000', '25.5000')];

    expect(ExpenseRecord::of(exrecExpense(['status' => 'paid']), exrecPayment(), exrecMovement(), $lower)->payment)->not->toBeNull()
        ->and(ExpenseRecord::of(exrecExpense(), null, null, [])->payment)->toBeNull();
});

it('holds exactly the keys the plan lists, in order, and no key naming a bank detail (AC-57)', function () {
    $view = ExpenseView::fromRecord(exrecPaidRecord(), [EXREC_ENTRY => 'JE-000007'], false)->toArray();

    expect(array_keys($view))->toBe([
        'expense_id', 'category_id', 'category_code', 'branch_id', 'expense_date', 'amount', 'reference', 'description', 'status',
        'recorded_by', 'recorded_at', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejected_reason', 'cancelled_by',
        'cancelled_at', 'cancel_reason', 'paid_at', 'expense_payment_id', 'financial_account_id', 'payment_date', 'payment_reference',
        'payment_status', 'bank_transaction_id', 'journal_entry_id', 'journal_entry_number', 'paid_by', 'reversal_date',
        'reversal_reason', 'reversal_entry_id', 'reversal_entry_number', 'reversed_at', 'reversed_by', 'replayed',
    ]);

    foreach (array_keys($view) as $key) {
        foreach (['iban', 'swift', 'account_no', 'bank_name', 'branch_name'] as $bank) {
            expect(str_contains($key, $bank))->toBeFalse("{$key} names a bank detail");
        }
    }
});

it('says every stored amount as a four-decimal string, and a stored float as the same string (AC-57)', function () {
    $float = ExpenseView::fromRecord(ExpenseRecord::of(exrecExpense(['amount' => 25.5]), null, null, []), [], false)->toArray();
    $whole = ExpenseView::fromRecord(ExpenseRecord::of(exrecExpense(['amount' => '25']), null, null, []), [], false)->toArray();

    expect($float['amount'])->toBe('25.5000')->and($whole['amount'])->toBe('25.0000');
});

// ------------------------------------------------------------------ the replay comparisons

/**
 * @param  array<array-key, mixed>  $overrides
 */
function exrecDraft(array $overrides = []): ExpenseDraft
{
    return ExpenseInput::forRecord(array_merge([
        'expense_id' => EXREC_EXPENSE, 'category_id' => EXREC_CATEGORY, 'branch_id' => EXREC_BRANCH, 'expense_date' => '2026-03-10',
        'amount' => '25.5', 'reference' => 'INV-1', 'description' => 'Office rent',
    ], $overrides));
}

it('matches a record replay on category, branch, date, amount, reference and description, and on nothing else (AC-20, AC-21)', function () {
    $row = exrecExpense();

    expect(ExpenseRecord::recordMatches($row, exrecDraft()))->toBeTrue()
        // "12.5" and "12.5000" are one amount, "x" and " x " one text, and an id's case is not a difference.
        ->and(ExpenseRecord::recordMatches(exrecExpense(['amount' => '12.5000']), exrecDraft(['amount' => '12.5'])))->toBeTrue()
        ->and(ExpenseRecord::recordMatches(exrecExpense(['amount' => 12.5]), exrecDraft(['amount' => '12.50'])))->toBeTrue()
        ->and(ExpenseRecord::recordMatches(exrecExpense(['description' => 'x']), exrecDraft(['description' => ' x '])))->toBeTrue()
        ->and(ExpenseRecord::recordMatches(exrecExpense(['reference' => null]), exrecDraft(['reference' => '  '])))->toBeTrue()
        ->and(ExpenseRecord::recordMatches(exrecExpense(['category_id' => strtolower(EXREC_CATEGORY)]), exrecDraft()))->toBeFalse();
});

it('does not match a record replay when any one compared field differs (AC-21)', function (string $field, mixed $stored) {
    expect(ExpenseRecord::recordMatches(exrecExpense([$field => $stored]), exrecDraft()))->toBeFalse();
})->with([
    'category' => ['category_id', '01HZ000000000000000000CA02'],
    'branch' => ['branch_id', '01HZ000000000000000000BR02'],
    'date' => ['expense_date', '2026-03-11'],
    'amount, one unit of the last place' => ['amount', '25.5001'],
    'amount, a different value' => ['amount', '25.0000'],
    'reference' => ['reference', 'INV-2'],
    'reference, absent' => ['reference', null],
    'description' => ['description', 'Office rent!'],
]);

it('ignores the status, the actor and the clock when it matches a record replay (AC-20)', function () {
    $row = exrecExpense(['status' => 'paid', 'created_by' => EXREC_PAYER, 'created_at' => '2030-01-01 00:00:00.000', 'posted_at' => '2030-01-02 00:00:00.000']);

    expect(ExpenseRecord::recordMatches($row, exrecDraft()))->toBeTrue();
});

/**
 * @param  array<array-key, mixed>  $overrides
 */
function exrecPayDraft(array $overrides = []): PaymentDraft
{
    return ExpenseInput::forPay(array_merge([
        'expense_payment_id' => EXREC_PAYMENT, 'expense_id' => EXREC_EXPENSE, 'financial_account_id' => EXREC_ACCOUNT,
        'payment_date' => '2026-03-15', 'reference' => 'CHQ-9',
    ], $overrides));
}

it('matches a pay replay on expense, financial account, date and reference, trimmed, and on nothing else (AC-39)', function () {
    expect(ExpenseRecord::paymentMatches(exrecPayment(), exrecPayDraft()))->toBeTrue()
        ->and(ExpenseRecord::paymentMatches(exrecPayment(['reference' => 'x']), exrecPayDraft(['reference' => ' x '])))->toBeTrue()
        ->and(ExpenseRecord::paymentMatches(exrecPayment(['reference' => null]), exrecPayDraft(['reference' => ''])))->toBeTrue()
        // A reversed payment still matches the request that made it (AC-40); the actor and the clock are not compared.
        ->and(ExpenseRecord::paymentMatches(exrecPayment(['status' => 'cancelled', 'created_by' => EXREC_RECORDER, 'created_at' => '2031-01-01 00:00:00.000']), exrecPayDraft()))->toBeTrue();
});

it('does not match a pay replay when any one compared field differs (AC-39)', function (string $field, mixed $stored) {
    expect(ExpenseRecord::paymentMatches(exrecPayment([$field => $stored]), exrecPayDraft()))->toBeFalse();
})->with([
    'expense' => ['expense_id', '01HZ000000000000000000EX02'],
    'financial account' => ['financial_account_id', '01HZ000000000000000000FA02'],
    'date' => ['payment_date', '2026-03-16'],
    'reference' => ['reference', 'CHQ-8'],
    'reference, absent' => ['reference', null],
]);

// ------------------------------------------------------------------ the other views

it('says a category with its mark of deletion and its flag as a boolean (AC-10)', function () {
    $view = ExpenseCategoryView::fromRow((object) [
        'id' => EXREC_CATEGORY, 'code' => 'RENT', 'name' => 'Rent', 'account_id' => EXREC_ACCOUNT_A, 'is_active' => 1,
        'created_by' => EXREC_RECORDER, 'created_at' => '2026-03-10 09:00:00.000', 'updated_at' => '2026-03-11 09:00:00.000', 'deleted_at' => null,
    ])->toArray();

    expect(array_keys($view))->toBe(['category_id', 'code', 'name', 'account_id', 'is_active', 'created_by', 'created_at', 'updated_at', 'deleted_at'])
        ->and($view['is_active'])->toBeTrue()
        ->and($view['deleted_at'])->toBeNull()
        ->and(ExpenseCategoryView::fromRow((object) [
            'id' => EXREC_CATEGORY, 'code' => 'RENT', 'name' => 'Rent', 'account_id' => EXREC_ACCOUNT_A, 'is_active' => 0,
            'created_by' => null, 'created_at' => '2026-03-10 09:00:00.000', 'updated_at' => '2026-03-11 09:00:00.000', 'deleted_at' => '2026-03-12 09:00:00.000',
        ])->toArray())->toMatchArray(['is_active' => false, 'created_by' => null, 'deleted_at' => '2026-03-12 09:00:00.000']);
});

it('says an expense summary with exactly the keys of AC-55 and the payment id or null', function () {
    $row = exrecExpense(['expense_payment_id' => null]);
    $summary = ExpenseSummary::fromRow($row)->toArray();

    expect(array_keys($summary))->toBe([
        'expense_id', 'category_id', 'category_code', 'branch_id', 'expense_date', 'amount', 'reference', 'description', 'status',
        'recorded_by', 'expense_payment_id',
    ])->and($summary['expense_payment_id'])->toBeNull()
        ->and($summary['amount'])->toBe('25.5000')
        ->and(ExpenseSummary::fromRow(exrecExpense(['expense_payment_id' => EXREC_PAYMENT]))->toArray()['expense_payment_id'])->toBe(EXREC_PAYMENT);
});
