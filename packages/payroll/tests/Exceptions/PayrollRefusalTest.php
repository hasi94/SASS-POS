<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Exceptions;

use Flexipos\Contracts\Access\AccessDecision;
use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Contracts\Access\RefusalReason;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Authorize;
use LogicException;
use ReflectionEnum;

/*
|--------------------------------------------------------------------------
| T-048 step B1 - the closed refusal vocabulary, the context fence, Authorize
| (AC-9, AC-64.a, AC-68, AC-70)
|--------------------------------------------------------------------------
*/

/** AC-9's list, written out in AC-9's own order. */
const PAYROLL_REFUSAL_CODES = [
    'validation', 'unknown_field', 'not_permitted', 'invalid_code', 'code_in_use', 'invalid_amount',
    'amount_not_positive', 'invalid_percent', 'percent_out_of_range', 'invalid_date', 'component_not_found',
    'structure_not_found', 'employee_not_found', 'component_inactive', 'structure_inactive', 'already_active',
    'already_inactive', 'in_use', 'field_immutable', 'not_updatable_here', 'base_not_allowed', 'value_mismatch',
    'duplicate_component', 'too_many_lines', 'self_change_not_allowed', 'backdated_before_latest', 'no_change',
    'day_locked', 'no_salary_in_force', 'amount_too_large', 'idempotency_conflict', 'page_size_invalid',
    'cursor_invalid',
];

/**
 * What a refusal shows, as plain values (or an empty list when nothing was refused).
 *
 * @return array{reason?: string, field?: ?string, context?: array<string, mixed>}
 */
function payrollShape(?PayrollRefused $refusal): array
{
    return $refusal === null ? [] : ['reason' => $refusal->reason->value, 'field' => $refusal->field, 'context' => $refusal->context];
}

it('has exactly the thirty-three codes of AC-9, in its order (AC-9)', function () {
    expect(array_map(static fn (PayrollRefusal $case): string => $case->value, PayrollRefusal::cases()))
        ->toBe(PAYROLL_REFUSAL_CODES)
        ->and(count(PAYROLL_REFUSAL_CODES))->toBe(33);
});

it('has snake_case unique values and a docblock on every case', function () {
    $values = array_map(static fn (PayrollRefusal $case): string => $case->value, PayrollRefusal::cases());

    expect(count(array_unique($values)))->toBe(count($values));

    foreach ($values as $value) {
        expect(preg_match('/\A[a-z]+(_[a-z]+)*\z/', $value))->toBe(1);
    }

    $reflection = new ReflectionEnum(PayrollRefusal::class);

    foreach ($reflection->getCases() as $case) {
        expect((string) $case->getDocComment())->toContain('/**');
    }
});

it('accepts every shape the context fence allows (Ruling 3)', function () {
    $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    $refusal = PayrollRefused::because(PayrollRefusal::InUse, 'In use.', 'component_id', [
        'holder_id' => $id,
        'in_use' => ['lines' => 2, 'overrides' => 0],
        'lines' => 3,
        'overrides' => 1,
        'assignments' => 4,
        'latest_effective_from' => '2026-07-01',
    ]);

    expect($refusal->context['in_use'])->toBe(['lines' => 2, 'overrides' => 0])
        ->and($refusal->context['latest_effective_from'])->toBe('2026-07-01')
        ->and($refusal->field)->toBe('component_id');
});

it('refuses to build a context that could carry a figure or free text (AC-68)', function (string $label, array $context) {
    expect(fn () => PayrollRefused::because(PayrollRefusal::InUse, 'In use.', null, $context))
        ->toThrow(LogicException::class);
})->with([
    'a key outside the closed set' => ['key', ['basic_salary' => 5]],
    'a float' => ['float', ['lines' => 1.5]],
    'a money-shaped string' => ['money', ['holder_id' => '987654.3210']],
    'a free-text string' => ['text', ['holder_id' => 'sentinel-salary-reason']],
    'a nested free-text value' => ['nested', ['in_use' => ['lines' => 'sentinel-salary-reason']]],
    'a date-time' => ['datetime', ['latest_effective_from' => '2026-07-01 10:00:00']],
    'an impossible date' => ['date', ['latest_effective_from' => '2026-02-30']],
    'null' => ['null', ['lines' => null]],
]);

it('builds a validation refusal with its field and no context', function () {
    $refusal = PayrollRefused::validation('name', 'The name must not be blank.');

    expect($refusal->reason)->toBe(PayrollRefusal::Validation)
        ->and($refusal->field)->toBe('name')
        ->and($refusal->context)->toBe([]);
});

/**
 * A resolver that counts its calls and answers a fixed decision.
 */
final class PayrollCountingResolver implements PermissionResolver
{
    public int $calls = 0;

    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly bool $allow) {}

    public function decide(string $employeeId, string $permissionKey, ?string $branchId): AccessDecision
    {
        $this->calls++;
        $this->asked[] = $employeeId.'|'.$permissionKey;

        return $this->allow ? AccessDecision::allow() : AccessDecision::refuse(RefusalReason::NotPermitted);
    }
}

it('refuses a null or malformed actor without reaching the resolver (AC-64.a)', function (?string $actor) {
    $resolver = new PayrollCountingResolver(true);

    try {
        (new Authorize($resolver))->require($actor, 'payroll.structures.manage');
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect(payrollShape($refusal))->toBe(['reason' => 'not_permitted', 'field' => null, 'context' => []]);
    expect($resolver->calls)->toBe(0);
})->with([
    'null' => [null],
    'not a ulid' => ['not-a-ulid'],
    'empty' => [''],
    '25 characters' => ['01ARZ3NDEKTSV4RRFFQ69G5FA'],
    '27 characters' => ['01ARZ3NDEKTSV4RRFFQ69G5FAVZ'],
    'a trailing newline' => ["01ARZ3NDEKTSV4RRFFQ69G5FAQ\n"],
]);

it('folds a lower-case ULID before asking the resolver and returns the upper-case actor', function () {
    $resolver = new PayrollCountingResolver(true);
    $actor = strtoupper('01arz3ndektsv4rrffq69g5fav');

    $returned = (new Authorize($resolver))->require(strtolower($actor), 'payroll.structures.view');

    expect($returned)->toBe($actor);
    expect($resolver->asked)->toBe([$actor.'|payroll.structures.view']);
});

it('refuses what the resolver refuses with no field and an empty context (AC-70)', function () {
    $resolver = new PayrollCountingResolver(false);

    try {
        (new Authorize($resolver))->require('01ARZ3NDEKTSV4RRFFQ69G5FAV', 'payroll.salaries.view');
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect(payrollShape($refusal))->toBe(['reason' => 'not_permitted', 'field' => null, 'context' => []]);
    $message = $refusal?->getMessage() ?? '';
    expect($message)->not->toContain('payroll.');
    expect($resolver->calls)->toBe(1);
});
