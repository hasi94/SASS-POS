<?php

namespace Flexipos\Finance\Tests\Contracts;

use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\FinancialAccountRefusal;
use Flexipos\Contracts\Finance\FinancialAccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\FinancialAccountSnapshot;
use Flexipos\Contracts\Finance\FinancialAccountType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| The published financial account contract (T-042 plan step B1; AC-1)
|--------------------------------------------------------------------------
|
| Shape and vocabulary only. Nothing here reads a table: the lookups are
| DatabaseFinancialAccountsTest's.
*/

/**
 * @return list<string>
 */
function fcPublicProperties(string $class): array
{
    return array_map(
        fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC),
    );
}

/**
 * One method's signature as `name(type $param = default): return`.
 */
function fcSignature(ReflectionMethod $method): string
{
    $parts = [];

    foreach ($method->getParameters() as $parameter) {
        $type = $parameter->getType();
        $text = ($type instanceof ReflectionNamedType ? ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '').$type->getName() : '?').' $'.$parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {
            $text .= ' = '.var_export($parameter->getDefaultValue(), true);
        }

        $parts[] = $text;
    }

    $return = $method->getReturnType();

    return $method->getName().'('.implode(', ', $parts).'): '.($return instanceof ReflectionNamedType ? $return->getName() : '?');
}

function fcSnapshot(string $id = '01hz0000000000000000000001'): FinancialAccountSnapshot
{
    return new FinancialAccountSnapshot($id, 'TILL-1', 'Front till', FinancialAccountType::CashDrawer, '01HZ0000000000000000000002', null, true, false);
}

it('lists the eight documented types in the documented order', function () {
    expect(array_map(fn (FinancialAccountType $case): string => $case->value, FinancialAccountType::cases()))->toBe([
        'cash_drawer', 'petty_cash', 'bank', 'credit_card', 'gateway', 'wallet', 'cheque_clearing', 'undeposited_funds',
    ]);
});

it('supports exactly cash_drawer, petty_cash and bank, and names the ledger subtype each needs (D-5, AC-9)', function () {
    $supported = array_values(array_map(
        fn (FinancialAccountType $case): string => $case->value,
        array_filter(FinancialAccountType::cases(), fn (FinancialAccountType $case): bool => $case->isSupported()),
    ));

    expect($supported)->toBe(['cash_drawer', 'petty_cash', 'bank'])
        ->and(FinancialAccountType::CashDrawer->requiredSubtype())->toBe(AccountSubtype::Cash)
        ->and(FinancialAccountType::PettyCash->requiredSubtype())->toBe(AccountSubtype::Cash)
        ->and(FinancialAccountType::Bank->requiredSubtype())->toBe(AccountSubtype::Bank);

    // Every unsupported type has no subtype to demand.
    foreach (FinancialAccountType::cases() as $case) {
        if (! $case->isSupported()) {
            expect($case->requiredSubtype())->toBeNull();
        }
    }
});

it('lists the four refusals', function () {
    expect(array_map(fn (FinancialAccountRefusal $case): string => $case->value, FinancialAccountRefusal::cases()))->toBe([
        'financial_account_not_found', 'financial_account_not_live', 'financial_account_inactive', 'invalid_date',
    ]);
});

it('carries a refusal with its reason and field, and cannot be built without a cause', function () {
    $refused = [
        FinancialAccountRefused::notFound('a', 'from_financial_account_id'),
        FinancialAccountRefused::notLive('b'),
        FinancialAccountRefused::inactive('c', 'to_financial_account_id'),
        FinancialAccountRefused::invalidDate('d', 'as_of'),
    ];

    expect(array_map(fn (FinancialAccountRefused $e): FinancialAccountRefusal => $e->reason, $refused))->toBe([
        FinancialAccountRefusal::FinancialAccountNotFound,
        FinancialAccountRefusal::FinancialAccountNotLive,
        FinancialAccountRefusal::FinancialAccountInactive,
        FinancialAccountRefusal::InvalidDate,
    ])->and(array_map(fn (FinancialAccountRefused $e): ?string => $e->field, $refused))->toBe([
        'from_financial_account_id', null, 'to_financial_account_id', 'as_of',
    ])->and(array_map(fn (FinancialAccountRefused $e): string => $e->getMessage(), $refused))->toBe(['a', 'b', 'c', 'd'])
        ->and($refused[0])->toBeInstanceOf(RuntimeException::class)
        ->and((new ReflectionClass(FinancialAccountRefused::class))->getConstructor()?->isPrivate())->toBeTrue();
});

it('folds the snapshot id to upper case and refuses anything that is not a 26-character ULID', function () {
    expect(fcSnapshot('01hz0000000000000000000001')->id)->toBe('01HZ0000000000000000000001');

    foreach (['', 'short', '01HZ00000000000000000000011', "01HZ0000000000000000000001\n", '01HZ000000000000000000000!', ' 01HZ0000000000000000000001'] as $bad) {
        expect(fn () => fcSnapshot($bad))->toThrow(InvalidArgumentException::class);
    }
});

it('carries exactly the eight properties of AC-1 and no bank detail of any kind', function () {
    $properties = fcPublicProperties(FinancialAccountSnapshot::class);

    expect($properties)->toBe(['id', 'code', 'name', 'type', 'ledgerAccountId', 'branchId', 'isActive', 'allowNegative']);

    foreach ($properties as $name) {
        foreach (['bank', 'account_no', 'accountno', 'iban', 'swift'] as $forbidden) {
            expect(str_contains(strtolower($name), $forbidden))->toBeFalse("{$name} names {$forbidden}");
        }
    }

    $snapshot = fcSnapshot();

    expect($snapshot->type)->toBe(FinancialAccountType::CashDrawer)
        ->and($snapshot->ledgerAccountId)->toBe('01HZ0000000000000000000002')
        ->and($snapshot->branchId)->toBeNull()
        ->and($snapshot->isActive)->toBeTrue()
        ->and($snapshot->allowNegative)->toBeFalse()
        ->and((new ReflectionClass($snapshot))->isReadOnly())->toBeTrue();
});

it('publishes the interface with exactly byId, usable and balance, with their exact signatures', function () {
    $methods = array_map(
        fn (ReflectionMethod $method): string => fcSignature($method),
        (new ReflectionClass(FinancialAccounts::class))->getMethods(),
    );

    expect(interface_exists(FinancialAccounts::class))->toBeTrue()
        ->and($methods)->toBe([
            'byId(string $id): '.FinancialAccountSnapshot::class,
            'usable(string $id): '.FinancialAccountSnapshot::class,
            'balance(string $id, ?string $asOf = NULL): string',
        ]);
});

it('imports nothing outside the contracts and PHP core in any of the five files', function () {
    $files = ['FinancialAccounts', 'FinancialAccountSnapshot', 'FinancialAccountType', 'FinancialAccountRefusal', 'FinancialAccountRefused'];
    $offenders = [];

    foreach ($files as $file) {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/contracts/src/Finance/'.$file.'.php');

        expect(str_contains($source, "\nnamespace Flexipos\\Contracts\\Finance;\n"))->toBeTrue($file);

        preg_match_all('/^use\s+([^;]+);/m', $source, $matches);

        foreach ($matches[1] as $import) {
            if (! str_starts_with($import, 'Flexipos\\Contracts\\') && ! in_array($import, ['InvalidArgumentException', 'LogicException', 'RuntimeException'], true)) {
                $offenders[] = $file.' imports '.$import;
            }
        }
    }

    expect($offenders)->toBe([]);
});
