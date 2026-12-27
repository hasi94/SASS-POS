<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Finance\Cash\BankDetails;

/*
|--------------------------------------------------------------------------
| Bank detail masking and audit redaction (T-042 plan step B2; AC-32, AC-73,
| Ruling 11)
|--------------------------------------------------------------------------
|
| Pure. `mask` is what a caller holding only `finance.cash.view` sees;
| `forAudit` is the only way a financial account row reaches an audit
| `after` document.
*/

it('masks all but the last four characters, keeping the length', function (?string $given, ?string $masked) {
    expect(BankDetails::mask($given))->toBe($masked);
})->with([
    'eight characters' => ['12345678', '****5678'],
    'five characters' => ['12345', '*2345'],
    'exactly four' => ['1234', '****'],
    'three' => ['123', '***'],
    'one' => ['1', '*'],
    'an iban' => ['LK12ABCD0000123456789012', '********************9012'],
    'multi-byte' => ['éééééé12', '****éé12'],
    'null stays null' => [null, null],
]);

it('M4: shows exactly four characters of a long value, not five and not three', function () {
    $masked = (string) BankDetails::mask('ABCDEFGHIJ');

    expect(substr_count($masked, '*'))->toBe(6)
        ->and(substr($masked, -4))->toBe('GHIJ')
        ->and(strlen($masked))->toBe(10);
});

it('drops the three secret values from an audit document and names the ones that were set, in a fixed order', function () {
    $audit = BankDetails::forAudit([
        'code' => 'BANK-1', 'name' => 'Main', 'type' => 'bank', 'bank_name' => 'Sampath', 'branch_name' => 'Fort',
        'account_no' => '123456789', 'iban' => null, 'swift' => 'BCEYLKLX', 'allow_negative' => false,
    ]);

    expect($audit)->toBe([
        'code' => 'BANK-1', 'name' => 'Main', 'type' => 'bank', 'bank_name' => 'Sampath', 'branch_name' => 'Fort',
        'allow_negative' => false, 'bank_details_set' => ['account_no', 'swift'],
    ]);

    // No secret value survives anywhere in the document, at any depth.
    expect(json_encode($audit))->not->toContain('123456789');
});

it('lists no bank details when none was set, and leaves a row with no secret column alone', function () {
    expect(BankDetails::forAudit(['code' => 'T1', 'account_no' => null, 'iban' => null, 'swift' => null]))
        ->toBe(['code' => 'T1', 'bank_details_set' => []])
        ->and(BankDetails::forAudit(['code' => 'T1']))->toBe(['code' => 'T1', 'bank_details_set' => []]);
});

it('keeps the three secret column names in one list', function () {
    expect(BankDetails::SECRET)->toBe(['account_no', 'iban', 'swift'])
        ->and(BankDetails::MASKED)->toBe(['account_no', 'iban']);
});
