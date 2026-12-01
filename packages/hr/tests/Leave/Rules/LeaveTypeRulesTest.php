<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Rules\TypeInput;
use Flexipos\Hr\Leave\Rules\TypeRules;
use Flexipos\Hr\Leave\Support\CountsAs;

/*
|--------------------------------------------------------------------------
| TypeRules: the shape of a leave type (T-044 plan step 5; AC-14, AC-15,
| AC-16)
|--------------------------------------------------------------------------
|
| Pure. Every refusal is paired with the single change that removes the cause,
| so the cause is the field and nothing else. A refusal names the failing field
| and never echoes the value. An update is judged on the **merged** result.
*/

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaveTrBody(array $overrides = []): array
{
    return array_merge([
        'code' => 'ann-1', 'name' => 'Annual leave', 'is_paid' => true, 'requires_balance' => true,
        'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false,
    ], $overrides);
}

/**
 * The refusal a body gets on create, as `reason:field`, or `ok`.
 *
 * @param  array<array-key, mixed>  $body
 */
function leaveTrCreate(array $body): string
{
    try {
        TypeRules::forCreate($body);

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

/**
 * The refusal a body gets on update, as `reason:field`, or `ok`.
 *
 * @param  array<array-key, mixed>  $body
 */
function leaveTrUpdate(array $body, ?TypeInput $current = null): string
{
    try {
        TypeRules::forUpdate($body, $current ?? leaveTrCurrent());

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

function leaveTrCurrent(): TypeInput
{
    return TypeRules::forCreate(leaveTrBody(['annual_entitlement' => 20, 'max_consecutive_days' => 10]));
}

it('AC-14: accepts the minimal valid body, with an upper-cased code, no entitlement and no limit', function () {
    $type = TypeRules::forCreate(leaveTrBody());

    expect($type->code)->toBe('ANN-1')
        ->and($type->name)->toBe('Annual leave')
        ->and([$type->isPaid, $type->requiresBalance, $type->allowsHalfDay, $type->allowsNegativeBalance])->toBe([true, true, true, false])
        ->and($type->countsAs)->toBe(CountsAs::WorkingDay)
        ->and($type->annualEntitlement->toStored())->toBe('0.0000')
        ->and($type->maxConsecutiveDays)->toBeNull();

    $full = TypeRules::forCreate(leaveTrBody(['annual_entitlement' => '14.5', 'max_consecutive_days' => 14, 'counts_as' => 'calendar_day']));

    expect($full->annualEntitlement->toStored())->toBe('14.5000')
        ->and($full->maxConsecutiveDays)->toBe(14)
        ->and($full->countsAs)->toBe(CountsAs::CalendarDay);
});

it('AC-15: refuses a code outside the pattern, with the controls that remove the cause', function () {
    expect(leaveTrCreate(leaveTrBody(['code' => 'ANN 1'])))->toBe('validation:code')
        ->and(leaveTrCreate(leaveTrBody(['code' => '.AB'])))->toBe('validation:code')
        ->and(leaveTrCreate(leaveTrBody(['code' => ''])))->toBe('validation:code')
        ->and(leaveTrCreate(leaveTrBody(['code' => ' ANN'])))->toBe('validation:code')
        ->and(leaveTrCreate(leaveTrBody(['code' => str_repeat('A', 21)])))->toBe('validation:code')
        ->and(leaveTrCreate(leaveTrBody(['code' => str_repeat('A', 20)])))->toBe('ok')
        ->and(leaveTrCreate(leaveTrBody(['code' => 'ann-1'])))->toBe('ok')
        ->and(leaveTrCreate(leaveTrBody(['code' => 7])))->toBe('validation:code');
});

it('AC-15: refuses a blank or over-long name, and trims a good one', function () {
    expect(leaveTrCreate(leaveTrBody(['name' => ''])))->toBe('validation:name')
        ->and(leaveTrCreate(leaveTrBody(['name' => '   '])))->toBe('validation:name')
        ->and(leaveTrCreate(leaveTrBody(['name' => str_repeat('n', 151)])))->toBe('validation:name')
        ->and(leaveTrCreate(leaveTrBody(['name' => str_repeat('n', 150)])))->toBe('ok')
        ->and(TypeRules::forCreate(leaveTrBody(['name' => '  Sick  ']))->name)->toBe('Sick');
});

it('AC-15: refuses each required flag missing or not a boolean, and counts_as outside its set', function () {
    foreach (['is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance'] as $field) {
        $body = leaveTrBody();
        unset($body[$field]);

        expect([$field => leaveTrCreate($body)])->toBe([$field => 'validation:'.$field]);
    }

    foreach (['is_paid', 'requires_balance', 'allows_half_day', 'allows_negative_balance'] as $field) {
        foreach (['yes', 1, 0, 'true', null] as $bad) {
            expect([$field => leaveTrCreate(leaveTrBody([$field => $bad]))])->toBe([$field => 'validation:'.$field]);
        }
    }

    expect(leaveTrCreate(leaveTrBody(['counts_as' => 'hourly'])))->toBe('validation:counts_as')
        ->and(leaveTrCreate(leaveTrBody(['counts_as' => 'WORKING_DAY'])))->toBe('validation:counts_as')
        ->and(leaveTrCreate(leaveTrBody(['counts_as' => 'calendar_day'])))->toBe('ok');
});

it('AC-15: accepts an entitlement of 0, 0.5 and 366 and refuses 0.3, 366.5, a negative and a non-number', function () {
    foreach ([0, 0.5, 366, '0.5', '366.0000'] as $ok) {
        expect([var_export($ok, true) => leaveTrCreate(leaveTrBody(['annual_entitlement' => $ok]))])->toBe([var_export($ok, true) => 'ok']);
    }

    foreach ([0.3, 366.5, -0.5, -1, '12 days', true, null, 367] as $bad) {
        expect([var_export($bad, true) => leaveTrCreate(leaveTrBody(['annual_entitlement' => $bad]))])
            ->toBe([var_export($bad, true) => 'validation:annual_entitlement']);
    }
});

it('AC-15: refuses a positive entitlement or a negative allowance on a type that uses no balance', function () {
    $noBalance = ['requires_balance' => false, 'allows_negative_balance' => false];

    expect(leaveTrCreate(leaveTrBody($noBalance + ['annual_entitlement' => 5])))->toBe('validation:annual_entitlement')
        ->and(leaveTrCreate(leaveTrBody($noBalance + ['annual_entitlement' => 0])))->toBe('ok')
        ->and(leaveTrCreate(leaveTrBody($noBalance)))->toBe('ok')
        ->and(leaveTrCreate(leaveTrBody(['requires_balance' => false, 'allows_negative_balance' => true])))->toBe('validation:allows_negative_balance')
        // Controls: the same two fields are fine on a type that uses a balance.
        ->and(leaveTrCreate(leaveTrBody(['annual_entitlement' => 5])))->toBe('ok')
        ->and(leaveTrCreate(leaveTrBody(['allows_negative_balance' => true])))->toBe('ok');
});

it('AC-15: accepts max_consecutive_days 1 and 366, refuses 0 and 367 and a non-integer, and null means no limit', function () {
    foreach ([1, 366] as $ok) {
        expect([$ok => leaveTrCreate(leaveTrBody(['max_consecutive_days' => $ok]))])->toBe([$ok => 'ok']);
    }

    foreach ([0, 367, -1, '10', 7.5, true] as $bad) {
        expect([var_export($bad, true) => leaveTrCreate(leaveTrBody(['max_consecutive_days' => $bad]))])
            ->toBe([var_export($bad, true) => 'validation:max_consecutive_days']);
    }

    expect(TypeRules::forCreate(leaveTrBody(['max_consecutive_days' => null]))->maxConsecutiveDays)->toBeNull();
});

it('AC-15: refuses a supplied is_active, id or deleted_at and any unknown field, naming every offender', function () {
    foreach (['is_active', 'id', 'deleted_at', 'colour'] as $field) {
        expect([$field => leaveTrCreate(leaveTrBody([$field => true]))])->toBe([$field => 'validation:']);
    }

    try {
        TypeRules::forCreate(leaveTrBody(['is_active' => true, 'colour' => 'red']));
        $fields = [];
    } catch (HrRefused $refused) {
        $fields = $refused->context['fields'] ?? [];
    }

    expect($fields)->toBe(['is_active', 'colour']);
});

it('AC-15: never echoes a submitted value in a refusal', function () {
    foreach ([['code' => 'bad code!'], ['name' => str_repeat('secret-name', 20)], ['annual_entitlement' => '0.123456']] as $override) {
        try {
            TypeRules::forCreate(leaveTrBody($override));
            $message = '';
        } catch (HrRefused $refused) {
            $message = $refused->getMessage();
        }

        expect($message)->not->toBe('');

        foreach ($override as $value) {
            expect($message)->not->toContain((string) $value);
        }
    }
});

it('AC-16: an update changing only name, entitlement, max_consecutive_days or allows_negative_balance is judged on the merged result', function () {
    $current = leaveTrCurrent();

    $renamed = TypeRules::forUpdate(['name' => 'Annual'], $current);

    expect($renamed->name)->toBe('Annual')
        ->and($renamed->changedFrom($current))->toBe(['name'])
        ->and($renamed->lockedFieldsChangedFrom($current))->toBe([]);

    $moved = TypeRules::forUpdate(['annual_entitlement' => 25, 'max_consecutive_days' => null, 'allows_negative_balance' => true], $current);

    expect($moved->changedFrom($current))->toBe(['allows_negative_balance', 'annual_entitlement', 'max_consecutive_days'])
        ->and($moved->lockedFieldsChangedFrom($current))->toBe([]);

    // allows_negative_balance off is a free field on a balance type.
    $on = TypeRules::forUpdate(['allows_negative_balance' => true], $current);

    expect(TypeRules::forUpdate(['allows_negative_balance' => false], $on)->allowsNegativeBalance)->toBeFalse();
});

it('AC-16: a merged result that breaks a rule is refused, though each field is fine alone', function () {
    $current = leaveTrCurrent();

    // requires_balance off while the carried entitlement is 20: the merged type is invalid.
    expect(leaveTrUpdate(['requires_balance' => false], $current))->toBe('validation:annual_entitlement')
        // Control: switching the balance off together with the entitlement is fine.
        ->and(leaveTrUpdate(['requires_balance' => false, 'annual_entitlement' => 0], $current))->toBe('ok');

    $negative = TypeRules::forUpdate(['allows_negative_balance' => true], $current);

    expect(leaveTrUpdate(['requires_balance' => false, 'annual_entitlement' => 0], $negative))->toBe('validation:allows_negative_balance')
        ->and(leaveTrUpdate(['requires_balance' => false, 'annual_entitlement' => 0, 'allows_negative_balance' => false], $negative))->toBe('ok');
});

it('AC-16: names the four fields locked while the type is in use, and only when they change', function () {
    $current = leaveTrCurrent();

    expect(TypeInput::LOCKED_WHILE_IN_USE)->toBe(['is_paid', 'requires_balance', 'counts_as', 'allows_half_day']);

    foreach ([['is_paid', false], ['counts_as', 'calendar_day'], ['allows_half_day', false]] as [$field, $value]) {
        $changed = TypeRules::forUpdate([$field => $value], $current);

        expect([$field => $changed->lockedFieldsChangedFrom($current)])->toBe([$field => [$field]]);
    }

    $changed = TypeRules::forUpdate(['requires_balance' => false, 'annual_entitlement' => 0], $current);

    expect($changed->lockedFieldsChangedFrom($current))->toBe(['requires_balance']);

    // A body that repeats the stored values changes nothing.
    $same = TypeRules::forUpdate(['is_paid' => true, 'counts_as' => 'working_day', 'name' => 'Annual leave'], $current);

    expect($same->changedFrom($current))->toBe([])
        ->and($same->lockedFieldsChangedFrom($current))->toBe([]);
});

it('AC-16: refuses code, is_active, id and deleted_at on an update as not_updatable_here, and any unknown field as validation', function () {
    foreach (['code', 'is_active', 'id', 'deleted_at'] as $field) {
        expect([$field => leaveTrUpdate([$field => 'X'])])->toBe([$field => 'not_updatable_here:']);
    }

    expect(leaveTrUpdate(['colour' => 'red']))->toBe('validation:')
        // One offender of each kind: the one that has its own operation decides the reason.
        ->and(leaveTrUpdate(['colour' => 'red', 'code' => 'X']))->toBe('not_updatable_here:')
        ->and(leaveTrUpdate(['name' => 'Annual']))->toBe('ok');
});

it('AC-16: an empty update is accepted and changes nothing', function () {
    $current = leaveTrCurrent();
    $same = TypeRules::forUpdate([], $current);

    expect($same->changedFrom($current))->toBe([])
        ->and($same->fields())->toBe($current->fields());
});
