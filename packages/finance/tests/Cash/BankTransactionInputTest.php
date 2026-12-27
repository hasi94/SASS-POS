<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Finance\Cash\BankTransactionDraft;
use Flexipos\Finance\Cash\BankTransactionHead;
use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionReversalDraft;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Cash\MovementDirection;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/*
|--------------------------------------------------------------------------
| Pure checks of a bank transaction and its reversal (T-043 plan step A2;
| AC-2, AC-5 to AC-13, AC-39 shape halves)
|--------------------------------------------------------------------------
|
| No database. The request-order rows are the point: a request with two wrong
| fields is refused on the first of them. `head` and `rest` are run together by
| `btiPost` except where the split itself is under test.
*/

const BTI_ID = '01HZ0000000000000000000061';
const BTI_ACCOUNT = '01HZ0000000000000000000062';
const BTI_COUNTER = '01HZ0000000000000000000063';

/**
 * A valid deposit body, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function btiBody(array $over = []): array
{
    return array_merge([
        'bank_transaction_id' => strtolower(BTI_ID),
        'financial_account_id' => BTI_ACCOUNT,
        'type' => 'deposit',
        'amount' => '125.5',
        'transaction_date' => '2026-03-15',
        'counter_account_id' => strtolower(BTI_COUNTER),
    ], $over);
}

/**
 * Head then rest, as the handler runs them with the adjust key in between.
 *
 * @param  array<string, mixed>  $body
 */
function btiPost(array $body): BankTransactionDraft
{
    return BankTransactionInput::rest(BankTransactionInput::head($body), $body);
}

/**
 * @param  array<string, mixed>  $body
 */
function btiPostRefusal(array $body): ?FinanceRefused
{
    try {
        btiPost($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $body
 */
function btiReverseRefusal(array $body): ?FinanceRefused
{
    try {
        BankTransactionInput::forReverse($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @return array{0: ?string, 1: ?string}
 */
function btiWhy(?FinanceRefused $refused): array
{
    return [$refused?->reason->value, $refused?->field];
}

it('accepts a valid body and folds the three ids, trims and formats nothing it does not store', function () {
    $draft = btiPost(btiBody(['reference' => ' INV-9 ', 'description' => '']));

    expect($draft)->toBeInstanceOf(BankTransactionDraft::class)
        ->and($draft->bankTransactionId)->toBe(BTI_ID)
        ->and($draft->financialAccountId)->toBe(BTI_ACCOUNT)
        ->and($draft->counterAccountId)->toBe(BTI_COUNTER)
        ->and($draft->type)->toBe(BankTransactionType::Deposit)
        ->and($draft->direction)->toBe(MovementDirection::In)
        ->and(Money::format($draft->amount))->toBe('125.5000')
        ->and($draft->signedAmount())->toBe('125.5000')
        ->and($draft->transactionDate)->toBe('2026-03-15')
        ->and($draft->reference)->toBe('INV-9')
        ->and($draft->description)->toBeNull();
});

it('signs the stored amount from the type, never from the request (AC-4)', function () {
    foreach ([
        'deposit' => '125.5000', 'interest' => '125.5000', 'cash_in' => '125.5000',
        'withdrawal' => '-125.5000', 'bank_charge' => '-125.5000', 'cash_out' => '-125.5000',
    ] as $type => $stored) {
        expect(btiPost(btiBody(['type' => $type]))->signedAmount())->toBe($stored, $type);
    }

    $in = btiPost(btiBody(['type' => 'adjustment', 'direction' => 'in', 'description' => 'Till count']));
    $out = btiPost(btiBody(['type' => 'adjustment', 'direction' => 'out', 'description' => 'Till count']));

    expect($in->signedAmount())->toBe('125.5000')->and($out->signedAmount())->toBe('-125.5000');
});

it('AC-2: refuses an unknown, mis-cased, padded, absent or non-string type as invalid_transaction_type', function () {
    foreach (['Deposit', 'DEPOSIT', 'deposit ', ' deposit', 'cheque', 'bounced', '', null, 5, true, ['deposit']] as $type) {
        expect(btiWhy(btiPostRefusal(btiBody(['type' => $type]))))->toBe(['invalid_transaction_type', 'type'], json_encode($type));
    }

    $absent = btiBody();
    unset($absent['type']);

    expect(btiWhy(btiPostRefusal($absent)))->toBe(['invalid_transaction_type', 'type']);
});

it('AC-2: refuses the two transfer types as transaction_type_not_supported', function () {
    foreach (['transfer_in', 'transfer_out'] as $type) {
        expect(btiWhy(btiPostRefusal(btiBody(['type' => $type]))))->toBe(['transaction_type_not_supported', 'type']);
    }
});

it('T-046 AC-69: refuses the expense payment type as transaction_type_not_supported, naming type', function () {
    expect(btiWhy(btiPostRefusal(btiBody(['type' => 'expense_payment']))))->toBe(['transaction_type_not_supported', 'type']);
});

it('AC-5: an adjustment needs a direction of exactly in or out', function () {
    foreach ([null, 'IN', 'in ', ' out', 'both', '', 1, true, ['in']] as $direction) {
        $body = btiBody(['type' => 'adjustment', 'direction' => $direction, 'description' => 'Reason']);

        expect(btiWhy(btiPostRefusal($body)))->toBe(['invalid_direction', 'direction'], json_encode($direction));
    }

    $absent = btiBody(['type' => 'adjustment', 'description' => 'Reason']);

    expect(btiWhy(btiPostRefusal($absent)))->toBe(['invalid_direction', 'direction']);
});

it('AC-5: any other type with a direction key, null included, is refused validation', function () {
    foreach (['deposit', 'withdrawal', 'bank_charge', 'interest', 'cash_in', 'cash_out'] as $type) {
        foreach ([null, 'in', 'out', ''] as $direction) {
            expect(btiWhy(btiPostRefusal(btiBody(['type' => $type, 'direction' => $direction]))))->toBe(['validation', 'direction'], "{$type} / ".json_encode($direction));
        }
    }
});

it('AC-6: an adjustment needs a non-blank description, and any other type does not', function () {
    foreach ([null, '', '   ', "\t\n"] as $description) {
        expect(btiWhy(btiPostRefusal(btiBody(['type' => 'adjustment', 'direction' => 'in', 'description' => $description]))))
            ->toBe(['validation', 'description'], json_encode($description));
    }

    $absent = btiBody(['type' => 'adjustment', 'direction' => 'in']);

    expect(btiWhy(btiPostRefusal($absent)))->toBe(['validation', 'description'])
        ->and(btiPost(btiBody(['type' => 'deposit']))->description)->toBeNull()
        ->and(btiPost(btiBody(['type' => 'adjustment', 'direction' => 'in', 'description' => ' Till short '])))->toBeInstanceOf(BankTransactionDraft::class);
});

it('AC-7, AC-8: refuses a bad transaction id as invalid_bank_transaction_id and a bad account as validation', function () {
    foreach ([null, '', 'x', BTI_ID.'0', BTI_ID."\n", 5, ['a']] as $id) {
        expect(btiWhy(btiPostRefusal(btiBody(['bank_transaction_id' => $id]))))->toBe(['invalid_bank_transaction_id', 'bank_transaction_id'], json_encode($id));
    }

    foreach (['financial_account_id', 'counter_account_id'] as $field) {
        foreach ([null, '', 'x', BTI_ACCOUNT."\n", 5] as $id) {
            expect(btiWhy(btiPostRefusal(btiBody([$field => $id]))))->toBe(['validation', $field], $field.' '.json_encode($id));
        }
    }

    expect(BankTransactionInput::id(strtolower(BTI_ID)))->toBe(BTI_ID);
});

it('AC-9: refuses every malformed amount as invalid_amount', function () {
    $bad = [12.5, 5, null, '', '-1', '-0', '+5', '1e3', '1,000.00', ' 5', '5 ', '.5', '5.', '1.00001', '123456789012345', '٣', "5\0", "5\n", [], true, '0x10', '00', '01'];

    foreach ($bad as $amount) {
        expect(btiWhy(btiPostRefusal(btiBody(['amount' => $amount]))))->toBe(['invalid_amount', 'amount'], json_encode($amount));
    }
});

it('AC-9: refuses a zero in any spelling as amount_not_positive, and keeps four decimals', function () {
    foreach (['0', '0.0', '0.0000'] as $zero) {
        expect(btiWhy(btiPostRefusal(btiBody(['amount' => $zero]))))->toBe(['amount_not_positive', 'amount'], $zero);
    }

    expect(Money::format(btiPost(btiBody(['amount' => '12.5']))->amount))->toBe('12.5000')
        ->and(Money::format(btiPost(btiBody(['amount' => '99999999999999.9999']))->amount))->toBe('99999999999999.9999')
        ->and(Money::format(btiPost(btiBody(['amount' => '0.0001']))->amount))->toBe('0.0001');
});

it('AC-10: refuses a date that is absent, null, impossible or not strict Y-m-d as invalid_date', function () {
    foreach ([null, '', '2026-02-30', '2026-1-1', '2026-03-15 10:00:00', '2026-03-15T10:00', '15/03/2026', 20260315, "2026-03-15\n"] as $date) {
        expect(btiWhy(btiPostRefusal(btiBody(['transaction_date' => $date]))))->toBe(['invalid_date', 'transaction_date'], json_encode($date));
    }

    $absent = btiBody();
    unset($absent['transaction_date']);

    expect(btiWhy(btiPostRefusal($absent)))->toBe(['invalid_date', 'transaction_date']);
});

it('AC-11: counts reference at 100 and description at 500 characters, not bytes', function () {
    $reference100 = str_repeat('é', 100);
    $description500 = str_repeat('語', 500);

    $draft = btiPost(btiBody(['reference' => $reference100, 'description' => $description500]));

    expect($draft->reference)->toBe($reference100)->and($draft->description)->toBe($description500)
        ->and(btiWhy(btiPostRefusal(btiBody(['reference' => str_repeat('é', 101)]))))->toBe(['validation', 'reference'])
        ->and(btiWhy(btiPostRefusal(btiBody(['description' => str_repeat('語', 501)]))))->toBe(['validation', 'description']);
});

it('AC-11: refuses a control character or a non-string in reference and description, and stores blank as null', function () {
    foreach (['reference', 'description'] as $field) {
        foreach (["a\x01b", "a\0b", "a\nb", 5, ['x'], true] as $value) {
            expect(btiWhy(btiPostRefusal(btiBody([$field => $value]))))->toBe(['validation', $field], $field.' '.json_encode($value));
        }

        foreach ([null, '', '   ', "\t"] as $blank) {
            expect(btiPost(btiBody([$field => $blank]))->{$field})->toBeNull();
        }
    }
});

it('AC-12: names every unknown key together, the first as the field', function () {
    $refused = btiPostRefusal(btiBody([
        'id' => 'x', 'status' => 'pending', 'journal_entry_id' => 'x', 'contra_financial_account_id' => 'x', 'counterparty' => 'x',
        'payment_id' => 'x', 'currency' => 'x', 'cleared_date' => 'x', 'amount_in' => 'x', 'posted_by' => 'x', 'period_id' => 'x',
        'transfer_id' => 'x',
    ]));

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->field)->toBe('id')
        ->and($refused?->context['fields'] ?? null)->toBe([
            'id', 'status', 'journal_entry_id', 'contra_financial_account_id', 'counterparty', 'payment_id', 'currency', 'cleared_date',
            'amount_in', 'posted_by', 'period_id', 'transfer_id',
        ]);
});

it('AC-12: unknown keys are refused before any field, even a bad one', function () {
    $refused = btiPostRefusal(btiBody(['bank_transaction_id' => 'x', 'amount' => 'x', 'extra' => 1]));

    expect(btiWhy($refused))->toBe(['unknown_field', 'extra']);
});

it('AC-13: reports the first failing field in the fixed order, one row per adjacent pair', function () {
    // The order: bank_transaction_id, financial_account_id, type, direction, amount, transaction_date, counter_account_id,
    // reference, description. Each row breaks two neighbouring fields and expects the earlier one.
    $rows = [
        'id before account' => [['bank_transaction_id' => 'x', 'financial_account_id' => 'x'], ['invalid_bank_transaction_id', 'bank_transaction_id']],
        'account before type' => [['financial_account_id' => 'x', 'type' => 'cheque'], ['validation', 'financial_account_id']],
        'type before direction' => [['type' => 'cheque', 'direction' => 'x'], ['invalid_transaction_type', 'type']],
        'amount before date' => [['amount' => 'x', 'transaction_date' => 'x'], ['invalid_amount', 'amount']],
        'zero amount before date' => [['amount' => '0', 'transaction_date' => 'x'], ['amount_not_positive', 'amount']],
        'date before counter' => [['transaction_date' => 'x', 'counter_account_id' => 'x'], ['invalid_date', 'transaction_date']],
        'counter before reference' => [['counter_account_id' => 'x', 'reference' => str_repeat('r', 101)], ['validation', 'counter_account_id']],
        'reference before description' => [['reference' => str_repeat('r', 101), 'description' => str_repeat('d', 501)], ['validation', 'reference']],
    ];

    foreach ($rows as $name => [$over, $expected]) {
        expect(btiWhy(btiPostRefusal(btiBody($over))))->toBe($expected, $name);
    }

    expect(btiWhy(btiPostRefusal(btiBody(['type' => 'adjustment', 'direction' => 'x', 'description' => 'Reason', 'amount' => 'x']))))->toBe(['invalid_direction', 'direction'])
        ->and(btiWhy(btiPostRefusal(btiBody(['type' => 'adjustment', 'direction' => 'in', 'description' => ' ', 'reference' => str_repeat('r', 101)]))))->toBe(['validation', 'reference'])
        ->and(btiWhy(btiPostRefusal(btiBody(['type' => 'adjustment', 'direction' => 'in', 'description' => ' ']))))->toBe(['validation', 'description']);
});

it('AC-13: head reads only the id, the account and the type, so the adjust key can stand before the rest', function () {
    // A body whose every later field is malformed still yields a head: nothing after `type` was read.
    $head = BankTransactionInput::head([
        'bank_transaction_id' => strtolower(BTI_ID), 'financial_account_id' => BTI_ACCOUNT, 'type' => 'adjustment',
        'direction' => 'sideways', 'amount' => 7.5, 'transaction_date' => 'x', 'counter_account_id' => 'x',
    ]);

    expect($head)->toBeInstanceOf(BankTransactionHead::class)
        ->and($head->bankTransactionId)->toBe(BTI_ID)
        ->and($head->financialAccountId)->toBe(BTI_ACCOUNT)
        ->and($head->type)->toBe(BankTransactionType::Adjustment);
});

it('AC-39: accepts a reversal, folds the id and trims the reason', function () {
    $draft = BankTransactionInput::forReverse(['bank_transaction_id' => strtolower(BTI_ID), 'reversal_date' => '2026-04-01', 'reason' => ' Entered twice ']);

    expect($draft)->toBeInstanceOf(BankTransactionReversalDraft::class)
        ->and($draft->bankTransactionId)->toBe(BTI_ID)
        ->and($draft->reversalDate)->toBe('2026-04-01')
        ->and($draft->reason)->toBe('Entered twice')
        ->and(BankTransactionInput::forReverse(['bank_transaction_id' => BTI_ID, 'reversal_date' => '2026-04-01', 'reason' => str_repeat('r', 500)])->reason)->toBe(str_repeat('r', 500));
});

it('AC-39: refuses a missing, null or blank reason as reason_required and a bad one as invalid_reason', function () {
    $good = ['bank_transaction_id' => BTI_ID, 'reversal_date' => '2026-04-01'];

    foreach ([null, '', '   ', "\n"] as $reason) {
        expect(btiWhy(btiReverseRefusal($good + ['reason' => $reason])))->toBe(['reason_required', 'reason'], json_encode($reason));
    }

    expect(btiWhy(btiReverseRefusal($good)))->toBe(['reason_required', 'reason']);

    foreach ([str_repeat('r', 501), "a\x01b", 5, ['x']] as $reason) {
        expect(btiWhy(btiReverseRefusal($good + ['reason' => $reason])))->toBe(['invalid_reason', 'reason'], json_encode($reason));
    }
});

it('AC-39: refuses unknown keys first, then the id, then the date, then the reason', function () {
    $refused = btiReverseRefusal(['bank_transaction_id' => 'x', 'reversal_date' => 'x', 'reason' => '', 'status' => 'x', 'amount' => '1']);

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->context['fields'] ?? null)->toBe(['status', 'amount'])
        ->and(btiWhy(btiReverseRefusal(['bank_transaction_id' => 'x', 'reversal_date' => 'x', 'reason' => ''])))->toBe(['invalid_bank_transaction_id', 'bank_transaction_id'])
        ->and(btiWhy(btiReverseRefusal(['bank_transaction_id' => BTI_ID, 'reversal_date' => 'x', 'reason' => ''])))->toBe(['invalid_date', 'reversal_date'])
        ->and(btiWhy(btiReverseRefusal(['bank_transaction_id' => BTI_ID, 'reversal_date' => "2026-04-01\n", 'reason' => 'x'])))->toBe(['invalid_date', 'reversal_date']);
});

it('anchors every pattern at the end of the string, so a trailing newline is never accepted', function () {
    expect(btiPostRefusal(btiBody(['bank_transaction_id' => BTI_ID."\n"]))?->reason)->toBe(FinanceRefusal::InvalidBankTransactionId)
        ->and(btiPostRefusal(btiBody(['amount' => "5\n"]))?->reason)->toBe(FinanceRefusal::InvalidAmount)
        ->and(btiPostRefusal(btiBody(['transaction_date' => "2026-03-15\n"]))?->reason)->toBe(FinanceRefusal::InvalidDate)
        ->and(btiPostRefusal(btiBody(['financial_account_id' => BTI_ACCOUNT."\n"]))?->reason)->toBe(FinanceRefusal::Validation)
        ->and(btiPostRefusal(btiBody(['type' => "deposit\n"]))?->reason)->toBe(FinanceRefusal::InvalidTransactionType)
        ->and(btiReverseRefusal(['bank_transaction_id' => BTI_ID."\n", 'reversal_date' => '2026-04-01', 'reason' => 'x'])?->reason)->toBe(FinanceRefusal::InvalidBankTransactionId);
});
