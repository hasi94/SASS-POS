<?php

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use ReflectionClass;

/*
|--------------------------------------------------------------------------
| The four refusal codes of the financial statements (T-049 plan step A1; AC-62)
|--------------------------------------------------------------------------
|
| No database. The vocabulary is closed: exactly four codes are added, each
| with a docblock, and the eight codes the criteria reuse keep their strings.
*/

it('adds the four refusal codes of AC-62, each with its string, snake case', function () {
    $codes = [
        'invalid_range' => FinanceRefusal::InvalidRange,
        'range_too_large' => FinanceRefusal::RangeTooLarge,
        'account_not_postable' => FinanceRefusal::AccountNotPostable,
        'branch_filter_not_supported' => FinanceRefusal::BranchFilterNotSupported,
    ];

    expect($codes)->toHaveCount(4);

    foreach ($codes as $string => $case) {
        expect($case->value)->toBe($string)->and(preg_match('/\A[a-z]+(_[a-z]+)*\z/', $case->value))->toBe(1);
    }
});

it('keeps every refusal string unique across the whole vocabulary', function () {
    $all = array_map(static fn (FinanceRefusal $case): string => $case->value, FinanceRefusal::cases());

    expect(count($all))->toBe(count(array_unique($all)));
});

it('gives account_not_postable the string and meaning of the chart\'s published refusal', function () {
    expect(FinanceRefusal::AccountNotPostable->value)->toBe(AccountRefusal::AccountNotPostable->value);
});

it('keeps the eight reused codes of AC-62 with their strings', function () {
    $reused = [
        'not_permitted' => FinanceRefusal::NotPermitted,
        'validation' => FinanceRefusal::Validation,
        'invalid_date' => FinanceRefusal::InvalidDate,
        'unknown_field' => FinanceRefusal::UnknownField,
        'invalid_branch' => FinanceRefusal::InvalidBranch,
        'account_not_found' => FinanceRefusal::AccountNotFound,
        'page_size_invalid' => FinanceRefusal::PageSizeInvalid,
        'cursor_invalid' => FinanceRefusal::CursorInvalid,
    ];

    foreach ($reused as $string => $case) {
        expect($case->value)->toBe($string);
    }
});

it('documents every new refusal code with a docblock (AC-62)', function () {
    $source = (string) file_get_contents((new ReflectionClass(FinanceRefusal::class))->getFileName());

    foreach (['InvalidRange', 'RangeTooLarge', 'AccountNotPostable', 'BranchFilterNotSupported'] as $case) {
        expect(preg_match('/\*\/\s*case '.$case.' = /', $source))->toBe(1, $case);
    }
});
