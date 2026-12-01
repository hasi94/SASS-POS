<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\DecisionDraft;
use Flexipos\Finance\Expenses\ExpenseDraft;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\PaymentDraft;
use Flexipos\Finance\Expenses\PaymentReversalDraft;

/*
|--------------------------------------------------------------------------
| The pure checks of record, decide, pay and reverse, in request order
| (T-046 plan step B2; AC-11 to AC-19, AC-26 to AC-28, AC-32, AC-33, AC-48,
| AC-55, D-23)
|--------------------------------------------------------------------------
|
| No database. A refusal from `ExpenseInput` has issued no statement. Order is
| the contract (D-23): every adjacent pair of checks of AC-19, AC-33 and
| AC-48 has a row where the earlier failure must beat the next one.
*/

const EXI_EXPENSE = '01hz0000000000000000000081';
const EXI_CATEGORY = '01hz0000000000000000000082';
const EXI_BRANCH = '01hz0000000000000000000083';
const EXI_PAYMENT = '01hz0000000000000000000084';
const EXI_ACCOUNT = '01hz0000000000000000000085';

/**
 * @param  array<array-key, mixed>  $overrides
 * @return array<array-key, mixed>
 */
function exiRecordBody(array $overrides = []): array
{
    return array_merge([
        'expense_id' => EXI_EXPENSE,
        'category_id' => EXI_CATEGORY,
        'branch_id' => EXI_BRANCH,
        'expense_date' => '2026-03-10',
        'amount' => '25.5',
        'reference' => 'INV-1',
        'description' => 'Office rent',
    ], $overrides);
}

/**
 * @param  array<array-key, mixed>  $overrides
 * @return array<array-key, mixed>
 */
function exiPayBody(array $overrides = []): array
{
    return array_merge([
        'expense_payment_id' => EXI_PAYMENT,
        'expense_id' => EXI_EXPENSE,
        'financial_account_id' => EXI_ACCOUNT,
        'payment_date' => '2026-03-15',
        'reference' => 'CHQ-9',
    ], $overrides);
}

/**
 * @param  array<array-key, mixed>  $overrides
 * @return array<array-key, mixed>
 */
function exiReverseBody(array $overrides = []): array
{
    return array_merge(['expense_payment_id' => EXI_PAYMENT, 'reversal_date' => '2026-03-20', 'reason' => 'Wrong account'], $overrides);
}

function exiRefusal(callable $call): ?FinanceRefused
{
    try {
        $call();
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<array-key, mixed>  $body
 */
function exiRecord(array $body): ?FinanceRefused
{
    return exiRefusal(fn () => ExpenseInput::forRecord($body));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function exiPay(array $body): ?FinanceRefused
{
    return exiRefusal(fn () => ExpenseInput::forPay($body));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function exiReverse(array $body): ?FinanceRefused
{
    return exiRefusal(fn () => ExpenseInput::forReverse($body));
}

// ------------------------------------------------------------------ record

it('builds a record draft with ids folded to upper case, the amount exact and the texts trimmed (AC-11)', function () {
    $draft = ExpenseInput::forRecord(exiRecordBody(['description' => '  Office rent  ', 'reference' => ' INV-1 ']));

    expect($draft)->toBeInstanceOf(ExpenseDraft::class)
        ->and($draft->expenseId)->toBe('01HZ0000000000000000000081')
        ->and($draft->categoryId)->toBe('01HZ0000000000000000000082')
        ->and($draft->branchId)->toBe('01HZ0000000000000000000083')
        ->and($draft->expenseDate)->toBe('2026-03-10')
        ->and(Money::format($draft->amount))->toBe('25.5000')
        ->and($draft->reference)->toBe('INV-1')
        ->and($draft->description)->toBe('Office rent');
});

it('reads "12.5" as 12.5000 and stores a blank or absent reference as null (AC-16, AC-17)', function () {
    $body = exiRecordBody(['amount' => '12.5', 'reference' => "  \t "]);

    expect(Money::format(ExpenseInput::forRecord($body)->amount))->toBe('12.5000')
        ->and(ExpenseInput::forRecord($body)->reference)->toBeNull()
        ->and(ExpenseInput::forRecord(exiRecordBody(['reference' => null]))->reference)->toBeNull();

    $absent = exiRecordBody();
    unset($absent['reference']);

    expect(ExpenseInput::forRecord($absent)->reference)->toBeNull();
});

it('refuses every amount that is not a plain non-negative decimal string invalid_amount (AC-16)', function (mixed $amount) {
    $why = exiRecord(exiRecordBody(['amount' => $amount]));

    expect($why?->reason)->toBe(FinanceRefusal::InvalidAmount)->and($why?->field)->toBe('amount');
})->with([
    'exponent' => ['1e3'],
    'negative zero' => ['-0'],
    'negative' => ['-1'],
    'plus sign' => ['+5'],
    'leading dot' => ['.5'],
    'trailing dot' => ['5.'],
    'five decimals' => ['1.00001'],
    '15 integer digits' => ['123456789012345'],
    'arabic-indic digit' => ["\u{0663}"],
    'trailing null byte' => ["5\0"],
    'thousands separator' => ['1,000.00'],
    'leading space' => [' 5'],
    'empty' => [''],
    'float' => [5.5],
    'integer' => [5],
    'null' => [null],
    'leading zero' => ['05'],
]);

it('refuses a zero in any spelling amount_not_positive, before a bad reference or description (AC-16)', function (string $zero) {
    $why = exiRecord(exiRecordBody(['amount' => $zero, 'reference' => str_repeat('x', 101), 'description' => '']));

    expect($why?->reason)->toBe(FinanceRefusal::AmountNotPositive)->and($why?->field)->toBe('amount');
})->with(['zero' => ['0'], 'zero point zero' => ['0.0'], 'four zeros' => ['0.0000']]);

it('accepts the widest amount the journal accepts (AC-16)', function () {
    expect(Money::format(ExpenseInput::forRecord(exiRecordBody(['amount' => '99999999999999.9999']))->amount))->toBe('99999999999999.9999');
});

it('refuses a missing, null or malformed expense id invalid_expense_id, and a trailing newline too (AC-12)', function (mixed $id) {
    $why = exiRecord(exiRecordBody(['expense_id' => $id]));

    expect($why?->reason)->toBe(FinanceRefusal::InvalidExpenseId)->and($why?->field)->toBe('expense_id');
})->with([
    'null' => [null],
    'short' => ['01HZ'],
    'integer' => [7],
    'trailing newline' => ["01HZ0000000000000000000081\n"],
    'not base32' => ['01HZ000000000000000000008U'],
]);

it('refuses an absent expense id', function () {
    $body = exiRecordBody();
    unset($body['expense_id']);

    expect(exiRecord($body)?->reason)->toBe(FinanceRefusal::InvalidExpenseId);
});

it('refuses a missing or malformed category id validation, naming the field (AC-13)', function (mixed $id) {
    $why = exiRecord(exiRecordBody(['category_id' => $id]));

    expect($why?->reason)->toBe(FinanceRefusal::Validation)->and($why?->field)->toBe('category_id');
})->with([[null], ['x'], [3], ["01HZ0000000000000000000082\n"]]);

it('refuses a missing or null branch validation and a malformed one invalid_branch (AC-14)', function () {
    $missing = exiRecordBody();
    unset($missing['branch_id']);

    expect(exiRecord($missing)?->reason)->toBe(FinanceRefusal::Validation)
        ->and(exiRecord($missing)?->field)->toBe('branch_id')
        ->and(exiRecord(exiRecordBody(['branch_id' => null]))?->reason)->toBe(FinanceRefusal::Validation);

    foreach (['x', 7, '', "01HZ0000000000000000000083\n"] as $bad) {
        $why = exiRecord(exiRecordBody(['branch_id' => $bad]));

        expect($why?->reason)->toBe(FinanceRefusal::InvalidBranch)->and($why?->field)->toBe('branch_id');
    }
});

it('refuses a date that is not a real strict Y-m-d invalid_date, and never defaults to today (AC-15)', function (mixed $date) {
    $why = exiRecord(exiRecordBody(['expense_date' => $date]));

    expect($why?->reason)->toBe(FinanceRefusal::InvalidDate)->and($why?->field)->toBe('expense_date');
})->with([
    'feb 30' => ['2026-02-30'],
    'one digit month' => ['2026-1-1'],
    'date time' => ['2026-03-10 10:00:00'],
    'null' => [null],
    'integer' => [20260310],
    'trailing newline' => ["2026-03-10\n"],
    'empty' => [''],
]);

it('refuses a missing description, a blank one, a 501-character one and one with a control character validation (AC-17)', function (mixed $description) {
    $why = exiRecord(exiRecordBody(['description' => $description]));

    expect($why?->reason)->toBe(FinanceRefusal::Validation)->and($why?->field)->toBe('description');
})->with([[null], [''], ["  \t "], [str_repeat("\u{00E9}", 501)], ["a\0b"], [5], [['x']]]);

it('accepts a 500-character description counted in characters, and a 100-character reference (AC-17)', function () {
    $draft = ExpenseInput::forRecord(exiRecordBody(['description' => str_repeat("\u{00E9}", 500), 'reference' => str_repeat('r', 100)]));

    expect(mb_strlen($draft->description))->toBe(500)->and(strlen((string) $draft->reference))->toBe(100);

    $why = exiRecord(exiRecordBody(['reference' => str_repeat('r', 101)]));

    expect($why?->reason)->toBe(FinanceRefusal::Validation)->and($why?->field)->toBe('reference');
});

it('names every key a record does not define in one unknown_field (AC-18, D-2)', function () {
    $extra = [
        'id', 'number', 'status', 'recorded_by', 'approved_by', 'account_id', 'journal_entry_id', 'tax_group_id',
        'tax_amount', 'total', 'currency', 'exchange_rate', 'supplier_id', 'employee_id', 'customer_id', 'is_billable',
        'items', 'lines', 'attachments', 'receipt', 'payment_account_id',
    ];

    $why = exiRecord(exiRecordBody(array_fill_keys($extra, 'x')));

    expect($why?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($why?->context['fields'] ?? null)->toBe($extra);

    // A body naming attachments or receipts alone is refused too, whatever its value (not built).
    foreach (['attachments' => [], 'receipt' => null] as $key => $value) {
        expect(exiRecord(exiRecordBody([$key => $value]))?->reason)->toBe(FinanceRefusal::UnknownField, $key);
    }
});

it('judges a record in the AC-19 order, each earlier failure beating the next', function () {
    $wrong = [
        'bogus' => 1, 'expense_id' => 'x', 'category_id' => 'x', 'branch_id' => null,
        'expense_date' => 'x', 'amount' => 'x', 'reference' => str_repeat('r', 101), 'description' => '',
    ];

    $steps = [
        ['bogus', FinanceRefusal::UnknownField],
        ['expense_id', FinanceRefusal::InvalidExpenseId],
        ['category_id', FinanceRefusal::Validation],
        ['branch_id', FinanceRefusal::Validation],
        ['expense_date', FinanceRefusal::InvalidDate],
        ['amount', FinanceRefusal::InvalidAmount],
        ['reference', FinanceRefusal::Validation],
        ['description', FinanceRefusal::Validation],
    ];

    $fixes = [
        'bogus' => null, 'expense_id' => EXI_EXPENSE, 'category_id' => EXI_CATEGORY, 'branch_id' => EXI_BRANCH,
        'expense_date' => '2026-03-10', 'amount' => '1', 'reference' => 'r', 'description' => 'd',
    ];

    foreach ($steps as [$key, $reason]) {
        $why = exiRecord($wrong);

        expect($why?->reason)->toBe($reason, $key);

        if ($key !== 'bogus') {
            expect($why?->field)->toBe($key);
        }

        if ($key === 'bogus') {
            unset($wrong['bogus']);
        } else {
            $wrong[$key] = $fixes[$key];
        }
    }

    expect(exiRecord($wrong))->toBeNull();
});

it('judges a zero amount ahead of a bad description, and a bad amount shape ahead of a zero check (AC-16, AC-19)', function () {
    expect(exiRecord(exiRecordBody(['amount' => '0', 'description' => '']))?->reason)->toBe(FinanceRefusal::AmountNotPositive)
        ->and(exiRecord(exiRecordBody(['amount' => '0.00000', 'description' => '']))?->reason)->toBe(FinanceRefusal::InvalidAmount);
});

// ------------------------------------------------------------------ decisions

it('builds an approve draft from the expense id alone, and refuses a reason or any other key (AC-23, AC-28)', function () {
    $draft = ExpenseInput::forDecision(ExpenseInput::APPROVE, ['expense_id' => EXI_EXPENSE]);

    expect($draft)->toBeInstanceOf(DecisionDraft::class)
        ->and($draft->expenseId)->toBe('01HZ0000000000000000000081')
        ->and($draft->reason)->toBeNull();

    foreach (['reason', 'threshold', 'step', 'comment', 'approver_id'] as $key) {
        $why = exiRefusal(fn () => ExpenseInput::forDecision(ExpenseInput::APPROVE, ['expense_id' => EXI_EXPENSE, $key => 'x']));

        expect($why?->reason)->toBe(FinanceRefusal::UnknownField, $key)
            ->and($why?->context['fields'] ?? null)->toBe([$key]);
    }
});

it('builds a reject and a cancel draft with the reason trimmed, and refuses the decision keys that are not built (AC-26, AC-27, AC-28)', function (string $kind) {
    $draft = ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => '  Not needed  ']);

    expect($draft->reason)->toBe('Not needed');

    foreach (['threshold', 'step', 'comment', 'approver_id'] as $key) {
        $why = exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => 'x', $key => 'x']));

        expect($why?->reason)->toBe(FinanceRefusal::UnknownField, $key);
    }
})->with(['reject' => [ExpenseInput::REJECT], 'cancel' => [ExpenseInput::CANCEL]]);

it('refuses a missing, null or blank reason reason_required, and a long or control-character one invalid_reason (AC-26, AC-27)', function (string $kind) {
    $missing = exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE]));

    expect($missing?->reason)->toBe(FinanceRefusal::ReasonRequired)->and($missing?->field)->toBe('reason');

    foreach ([null, '', "  \t "] as $blank) {
        expect(exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => $blank]))?->reason)
            ->toBe(FinanceRefusal::ReasonRequired);
    }

    foreach ([str_repeat('r', 501), "a\0b", 5, ['x']] as $bad) {
        $why = exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => $bad]));

        expect($why?->reason)->toBe(FinanceRefusal::InvalidReason)->and($why?->field)->toBe('reason');
    }

    expect(strlen(ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => str_repeat('r', 500)])->reason ?? ''))->toBe(500);
})->with(['reject' => [ExpenseInput::REJECT], 'cancel' => [ExpenseInput::CANCEL]]);

it('judges a decision in the order unknown keys, expense id, reason (AC-31)', function () {
    $kind = ExpenseInput::REJECT;

    expect(exiRefusal(fn () => ExpenseInput::forDecision($kind, ['bogus' => 1, 'expense_id' => 'x', 'reason' => '']))?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and(exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => 'x', 'reason' => '']))?->reason)->toBe(FinanceRefusal::InvalidExpenseId)
        ->and(exiRefusal(fn () => ExpenseInput::forDecision($kind, ['expense_id' => EXI_EXPENSE, 'reason' => '']))?->reason)->toBe(FinanceRefusal::ReasonRequired);
});

it('refuses an unknown decision kind with a LogicException', function () {
    expect(fn () => ExpenseInput::forDecision('pay', ['expense_id' => EXI_EXPENSE]))->toThrow(\LogicException::class);
});

// ------------------------------------------------------------------ pay

it('builds a pay draft with ids folded to upper case and a blank reference as null (AC-32)', function () {
    $draft = ExpenseInput::forPay(exiPayBody(['reference' => '  ']));

    expect($draft)->toBeInstanceOf(PaymentDraft::class)
        ->and($draft->paymentId)->toBe('01HZ0000000000000000000084')
        ->and($draft->expenseId)->toBe('01HZ0000000000000000000081')
        ->and($draft->financialAccountId)->toBe('01HZ0000000000000000000085')
        ->and($draft->paymentDate)->toBe('2026-03-15')
        ->and($draft->reference)->toBeNull();
});

it('refuses amount, method, description and branch_id on a pay as unknown_field, naming every offender (AC-32, D-9)', function () {
    $why = exiPay(exiPayBody(['amount' => '1', 'method' => 'cash', 'description' => 'x', 'branch_id' => EXI_BRANCH, 'bogus' => 1]));

    expect($why?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($why?->context['fields'] ?? null)->toBe(['amount', 'method', 'description', 'branch_id', 'bogus']);
});

it('refuses the ids of a pay with the codes AC-32 names, and a trailing newline too', function () {
    $paymentId = exiPay(exiPayBody(['expense_payment_id' => null]));
    $expenseId = exiPay(exiPayBody(['expense_id' => 'x']));
    $account = exiPay(exiPayBody(['financial_account_id' => null]));

    expect($paymentId?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId)->and($paymentId?->field)->toBe('expense_payment_id')
        ->and($expenseId?->reason)->toBe(FinanceRefusal::InvalidExpenseId)->and($expenseId?->field)->toBe('expense_id')
        ->and($account?->reason)->toBe(FinanceRefusal::Validation)->and($account?->field)->toBe('financial_account_id')
        ->and(exiPay(exiPayBody(['expense_payment_id' => "01HZ0000000000000000000084\n"]))?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId);

    $absent = exiPayBody();
    unset($absent['expense_payment_id']);

    expect(exiPay($absent)?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId);
});

it('refuses a missing or malformed payment date invalid_date and never defaults it (AC-32)', function (mixed $date) {
    $why = exiPay(exiPayBody(['payment_date' => $date]));

    expect($why?->reason)->toBe(FinanceRefusal::InvalidDate)->and($why?->field)->toBe('payment_date');
})->with([[null], ['2026-02-30'], ['2026-1-1'], ['2026-03-15T00:00:00'], [20260315]]);

it('judges a pay in the AC-33 order, each earlier failure beating the next', function () {
    $wrong = [
        'bogus' => 1, 'expense_payment_id' => 'x', 'expense_id' => 'x', 'financial_account_id' => 'x',
        'payment_date' => 'x', 'reference' => str_repeat('r', 101),
    ];

    $steps = [
        ['bogus', FinanceRefusal::UnknownField],
        ['expense_payment_id', FinanceRefusal::InvalidExpensePaymentId],
        ['expense_id', FinanceRefusal::InvalidExpenseId],
        ['financial_account_id', FinanceRefusal::Validation],
        ['payment_date', FinanceRefusal::InvalidDate],
        ['reference', FinanceRefusal::Validation],
    ];

    $fixes = [
        'expense_payment_id' => EXI_PAYMENT, 'expense_id' => EXI_EXPENSE, 'financial_account_id' => EXI_ACCOUNT,
        'payment_date' => '2026-03-15', 'reference' => 'r',
    ];

    foreach ($steps as [$key, $reason]) {
        $why = exiPay($wrong);

        expect($why?->reason)->toBe($reason, $key);

        if ($key === 'bogus') {
            unset($wrong['bogus']);
        } else {
            expect($why?->field)->toBe($key);
            $wrong[$key] = $fixes[$key];
        }
    }

    expect(exiPay($wrong))->toBeNull();
});

// ------------------------------------------------------------------ reverse

it('builds a reversal draft with the reason trimmed (AC-48)', function () {
    $draft = ExpenseInput::forReverse(exiReverseBody(['reason' => '  Wrong account  ']));

    expect($draft)->toBeInstanceOf(PaymentReversalDraft::class)
        ->and($draft->paymentId)->toBe('01HZ0000000000000000000084')
        ->and($draft->reversalDate)->toBe('2026-03-20')
        ->and($draft->reason)->toBe('Wrong account');
});

it('refuses any other key on a reversal unknown_field, and the id, date and reason with the AC-48 codes', function () {
    expect(exiReverse(exiReverseBody(['amount' => '1']))?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and(exiReverse(exiReverseBody(['expense_payment_id' => 'x']))?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId)
        ->and(exiReverse(exiReverseBody(['reversal_date' => '2026-02-30']))?->reason)->toBe(FinanceRefusal::InvalidDate)
        ->and(exiReverse(exiReverseBody(['reason' => null]))?->reason)->toBe(FinanceRefusal::ReasonRequired)
        ->and(exiReverse(exiReverseBody(['reason' => '   ']))?->reason)->toBe(FinanceRefusal::ReasonRequired)
        ->and(exiReverse(exiReverseBody(['reason' => str_repeat('r', 501)]))?->reason)->toBe(FinanceRefusal::InvalidReason)
        ->and(exiReverse(exiReverseBody(['reason' => "a\x07b"]))?->reason)->toBe(FinanceRefusal::InvalidReason);

    $absent = exiReverseBody();
    unset($absent['reason']);

    expect(exiReverse($absent)?->reason)->toBe(FinanceRefusal::ReasonRequired);
});

it('judges a reversal in the AC-48 order: unknown keys, id, date, reason', function () {
    expect(exiReverse(['bogus' => 1, 'expense_payment_id' => 'x', 'reversal_date' => 'x', 'reason' => ''])?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and(exiReverse(['expense_payment_id' => 'x', 'reversal_date' => 'x', 'reason' => ''])?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId)
        ->and(exiReverse(['expense_payment_id' => EXI_PAYMENT, 'reversal_date' => 'x', 'reason' => ''])?->reason)->toBe(FinanceRefusal::InvalidDate)
        ->and(exiReverse(['expense_payment_id' => EXI_PAYMENT, 'reversal_date' => '2026-03-20', 'reason' => ''])?->reason)->toBe(FinanceRefusal::ReasonRequired);
});

// ------------------------------------------------------------------ ids on their own

it('exposes the id checks the read slices use, folding to upper case', function () {
    expect(ExpenseInput::expenseId(EXI_EXPENSE))->toBe('01HZ0000000000000000000081')
        ->and(ExpenseInput::paymentId(EXI_PAYMENT))->toBe('01HZ0000000000000000000084')
        ->and(ExpenseInput::categoryId(EXI_CATEGORY))->toBe('01HZ0000000000000000000082')
        ->and(exiRefusal(fn () => ExpenseInput::expenseId('x'))?->reason)->toBe(FinanceRefusal::InvalidExpenseId)
        ->and(exiRefusal(fn () => ExpenseInput::paymentId(null))?->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId)
        ->and(exiRefusal(fn () => ExpenseInput::categoryId("01HZ0000000000000000000082\n"))?->reason)->toBe(FinanceRefusal::Validation)
        ->and(exiRefusal(fn () => ExpenseInput::categoryId(5))?->field)->toBe('category_id');
});
