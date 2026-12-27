<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Cash\ReversalDraft;
use Flexipos\Finance\Cash\TransferDraft;
use Flexipos\Finance\Cash\TransferInput;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/*
|--------------------------------------------------------------------------
| Pure checks of a transfer and a reversal request (T-042 plan step B2;
| AC-39 to AC-44, AC-61 shape halves, Rulings 7 and 8)
|--------------------------------------------------------------------------
|
| No database. The request-order rows are the point: a request with two
| wrong fields is refused on the first of them, and the cross-field checks
| (`amount_not_positive`, then `same_account`) come only after every shape
| check has passed.
*/

const TRI_TRANSFER = '01HZ0000000000000000000011';
const TRI_FROM = '01HZ0000000000000000000012';
const TRI_TO = '01HZ0000000000000000000013';

/**
 * A valid transfer body, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function triBody(array $over = []): array
{
    return array_merge([
        'transfer_id' => strtolower(TRI_TRANSFER),
        'from_financial_account_id' => TRI_FROM,
        'to_financial_account_id' => strtolower(TRI_TO),
        'amount' => '125.5',
        'transfer_date' => '2026-03-15',
    ], $over);
}

/**
 * @param  array<string, mixed>  $body
 */
function triPostRefusal(array $body): ?FinanceRefused
{
    try {
        TransferInput::forPost($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $body
 */
function triReverseRefusal(array $body): ?FinanceRefused
{
    try {
        TransferInput::forReverse($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @return array{0: ?string, 1: ?string}
 */
function triWhy(?FinanceRefused $refused): array
{
    return [$refused?->reason->value, $refused?->field];
}

it('accepts a valid body and folds the three ids, formats nothing it does not store', function () {
    $draft = TransferInput::forPost(triBody(['reference' => ' INV-9 ', 'description' => '']));

    expect($draft)->toBeInstanceOf(TransferDraft::class)
        ->and($draft->transferId)->toBe(TRI_TRANSFER)
        ->and($draft->fromId)->toBe(TRI_FROM)
        ->and($draft->toId)->toBe(TRI_TO)
        ->and(Money::format($draft->amount))->toBe('125.5000')
        ->and($draft->transferDate)->toBe('2026-03-15')
        ->and($draft->reference)->toBe('INV-9')
        ->and($draft->description)->toBeNull();
});

it('AC-39: refuses an absent, null or malformed transfer id as invalid_transfer_id', function () {
    foreach ([null, '', 'x', TRI_TRANSFER.'1', TRI_TRANSFER."\n", 5] as $bad) {
        expect(triWhy(triPostRefusal(triBody(['transfer_id' => $bad]))))->toBe(['invalid_transfer_id', 'transfer_id']);
    }

    $without = triBody();
    unset($without['transfer_id']);

    expect(triWhy(triPostRefusal($without)))->toBe(['invalid_transfer_id', 'transfer_id'])
        ->and(TransferInput::id(strtolower(TRI_TRANSFER)))->toBe(TRI_TRANSFER);
});

it('AC-40: refuses a malformed account id as validation naming the field', function () {
    foreach (['from_financial_account_id', 'to_financial_account_id'] as $field) {
        foreach ([null, '', 'x', TRI_FROM."\n", 5] as $bad) {
            expect(triWhy(triPostRefusal(triBody([$field => $bad]))))->toBe(['validation', $field]);
        }
    }
});

it('AC-40: refuses equal accounts as same_account after upper-casing, and not before the shape checks', function () {
    expect(triWhy(triPostRefusal(triBody(['to_financial_account_id' => strtolower(TRI_FROM)]))))->toBe(['same_account', 'to_financial_account_id'])
        ->and(triWhy(triPostRefusal(triBody(['to_financial_account_id' => TRI_FROM]))))->toBe(['same_account', 'to_financial_account_id']);
});

it('AC-41: refuses every malformed amount as invalid_amount and every zero spelling as amount_not_positive', function () {
    foreach ([1, 1.5, null, '', '-1', '-0', '+5', '1e3', '1,000.00', ' 5', '.5', '5.', '1.00001', '123456789012345', '٣', true] as $bad) {
        expect(triWhy(triPostRefusal(triBody(['amount' => $bad]))))->toBe(['invalid_amount', 'amount']);
    }

    foreach (['0', '0.0', '0.0000'] as $zero) {
        expect(triWhy(triPostRefusal(triBody(['amount' => $zero]))))->toBe(['amount_not_positive', 'amount']);
    }

    expect(Money::format(TransferInput::forPost(triBody(['amount' => '99999999999999.9999']))->amount))->toBe('99999999999999.9999');
});

it('AC-42: refuses an absent, null or non-calendar date as invalid_date', function () {
    foreach ([null, '', '2026-02-30', '2026-1-1', '2026-03-15 10:00:00', 20260315] as $bad) {
        expect(triWhy(triPostRefusal(triBody(['transfer_date' => $bad]))))->toBe(['invalid_date', 'transfer_date']);
    }

    $without = triBody();
    unset($without['transfer_date']);

    expect(triWhy(triPostRefusal($without)))->toBe(['invalid_date', 'transfer_date']);
});

it('AC-43: trims reference and description, stores blank as null and refuses over-length and control characters', function () {
    $draft = TransferInput::forPost(triBody(['reference' => '   ', 'description' => "  A\u{00e9}  "]));

    expect($draft->reference)->toBeNull()
        ->and($draft->description)->toBe("A\u{00e9}")
        ->and(TransferInput::forPost(triBody(['reference' => str_repeat('r', 100), 'description' => str_repeat('d', 500)]))->reference)->toBe(str_repeat('r', 100));

    expect(triWhy(triPostRefusal(triBody(['reference' => str_repeat('r', 101)]))))->toBe(['validation', 'reference'])
        ->and(triWhy(triPostRefusal(triBody(['description' => str_repeat('d', 501)]))))->toBe(['validation', 'description'])
        ->and(triWhy(triPostRefusal(triBody(['reference' => "a\nb"]))))->toBe(['validation', 'reference'])
        ->and(triWhy(triPostRefusal(triBody(['description' => "a\x00b"]))))->toBe(['validation', 'description'])
        ->and(triWhy(triPostRefusal(triBody(['reference' => 5]))))->toBe(['validation', 'reference']);
});

it('AC-44: names every key the operation does not define in one unknown_field refusal, before any value is read', function () {
    $refused = triPostRefusal(triBody(['status' => 'posted', 'amount' => 'x', 'journal_entry_id' => 'x', 'legs' => [], 'fee' => '1', 'currency' => 'LKR', 'amount_out' => '1', 'amount_in' => '1', 'posted_by' => 'x', 'period_id' => 'x']));

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->context['fields'] ?? null)->toBe(['status', 'journal_entry_id', 'legs', 'fee', 'currency', 'amount_out', 'amount_in', 'posted_by', 'period_id']);
});

it('orders the checks in request order: transfer_id, accounts, amount, date, reference, description', function (array $first, array $second, string $field) {
    expect(triPostRefusal(triBody($second)))->not->toBeNull();
    expect(triPostRefusal(triBody($first + $second))?->field)->toBe($field);
})->with([
    'a bad id and a bad amount give invalid_transfer_id' => [['transfer_id' => 'x'], ['amount' => 'x'], 'transfer_id'],
    'transfer_id before the source' => [['transfer_id' => 'x'], ['from_financial_account_id' => 'x'], 'transfer_id'],
    'source before destination' => [['from_financial_account_id' => 'x'], ['to_financial_account_id' => 'x'], 'from_financial_account_id'],
    'destination before amount' => [['to_financial_account_id' => 'x'], ['amount' => 'x'], 'to_financial_account_id'],
    'amount before date' => [['amount' => 'x'], ['transfer_date' => 'x'], 'amount'],
    'date before reference' => [['transfer_date' => 'x'], ['reference' => str_repeat('r', 101)], 'transfer_date'],
    'reference before description' => [['reference' => str_repeat('r', 101)], ['description' => str_repeat('d', 501)], 'reference'],
]);

it('puts amount_not_positive after the shape checks and same_account after that', function () {
    // A zero amount with equal accounts is amount_not_positive.
    expect(triWhy(triPostRefusal(triBody(['amount' => '0', 'to_financial_account_id' => TRI_FROM]))))->toBe(['amount_not_positive', 'amount']);

    // A shape error in a later field beats both cross-field checks.
    expect(triWhy(triPostRefusal(triBody(['amount' => '0', 'to_financial_account_id' => TRI_FROM, 'reference' => str_repeat('r', 101)]))))->toBe(['validation', 'reference'])
        ->and(triWhy(triPostRefusal(triBody(['to_financial_account_id' => TRI_FROM, 'transfer_date' => 'x']))))->toBe(['invalid_date', 'transfer_date']);
});

// ---------------------------------------------------------------- reversal

/**
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function triReversal(array $over = []): array
{
    return array_merge([
        'transfer_id' => strtolower(TRI_TRANSFER),
        'reversal_date' => '2026-03-20',
        'reason' => ' Sent to the wrong account ',
    ], $over);
}

it('AC-61: accepts a reversal and trims the reason', function () {
    $draft = TransferInput::forReverse(triReversal());

    expect($draft)->toBeInstanceOf(ReversalDraft::class)
        ->and($draft->transferId)->toBe(TRI_TRANSFER)
        ->and($draft->reversalDate)->toBe('2026-03-20')
        ->and($draft->reason)->toBe('Sent to the wrong account')
        ->and(TransferInput::forReverse(triReversal(['reason' => str_repeat('r', 500)]))->reason)->toBe(str_repeat('r', 500));
});

it('AC-61: refuses a missing, null or blank reason as reason_required', function () {
    foreach ([null, '', '   ', "\t "] as $bad) {
        expect(triWhy(triReverseRefusal(triReversal(['reason' => $bad]))))->toBe(['reason_required', 'reason']);
    }

    $without = triReversal();
    unset($without['reason']);

    expect(triWhy(triReverseRefusal($without)))->toBe(['reason_required', 'reason']);
});

it('AC-61: refuses an over-long, control-character or non-string reason as invalid_reason', function () {
    foreach ([str_repeat('r', 501), "a\nb", "a\x00b", 5, ['x']] as $bad) {
        expect(triWhy(triReverseRefusal(triReversal(['reason' => $bad]))))->toBe(['invalid_reason', 'reason']);
    }
});

it('AC-61 and Q-4 d: refuses a malformed transfer id as invalid_transfer_id and a bad date as invalid_date, and orders them', function () {
    expect(triWhy(triReverseRefusal(triReversal(['transfer_id' => 'x']))))->toBe(['invalid_transfer_id', 'transfer_id'])
        ->and(triWhy(triReverseRefusal(triReversal(['reversal_date' => '2026-02-30']))))->toBe(['invalid_date', 'reversal_date'])
        ->and(triWhy(triReverseRefusal(triReversal(['reversal_date' => null]))))->toBe(['invalid_date', 'reversal_date'])
        ->and(triWhy(triReverseRefusal(triReversal(['transfer_id' => 'x', 'reversal_date' => 'x', 'reason' => '']))))->toBe(['invalid_transfer_id', 'transfer_id'])
        ->and(triWhy(triReverseRefusal(triReversal(['reversal_date' => 'x', 'reason' => '']))))->toBe(['invalid_date', 'reversal_date']);
});

it('AC-61: names every unknown key of a reversal, before any value is read', function () {
    $refused = triReverseRefusal(triReversal(['status' => 'x', 'amount' => '1', 'reason' => '']));

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->context['fields'] ?? null)->toBe(['status', 'amount']);
});

it('M3: refuses a trailing newline on every id, date and amount, because the patterns end at the end of the string', function () {
    expect(triPostRefusal(triBody(['transfer_id' => TRI_TRANSFER."\n"]))?->reason)->toBe(FinanceRefusal::InvalidTransferId)
        ->and(triPostRefusal(triBody(['amount' => "5\n"]))?->reason)->toBe(FinanceRefusal::InvalidAmount)
        ->and(triPostRefusal(triBody(['transfer_date' => "2026-03-15\n"]))?->reason)->toBe(FinanceRefusal::InvalidDate)
        ->and(triPostRefusal(triBody(['from_financial_account_id' => TRI_FROM."\n"]))?->reason)->toBe(FinanceRefusal::Validation);
});
