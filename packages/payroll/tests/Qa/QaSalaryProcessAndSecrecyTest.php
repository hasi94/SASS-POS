<?php

declare(strict_types=1);

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\RecordingPayLock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA: T-050 writes under other process settings, and figures that stay out
|--------------------------------------------------------------------------
|
| AC-78 names "the calculation and the writes"; the slice test drives the
| calculation. Here the two writes run under another timezone, a comma-decimal
| locale and a low float precision. And the two answers that depend on a stored
| salary (a conflict and a no_change) carry no figure (AC-68, AC-73).
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Write one assignment, one amount and one percent override for a new employee, and return what was stored and
 * returned, without the ids.
 *
 * @return array<string, mixed>
 */
function qsalpWrite(string $code, string $amountComponent, string $percentComponent): array
{
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee($code);
    $assignment = PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['basic_salary' => '1234567.8905']), $actor)->view;
    $amount = PayrollOps::setOverride(PayrollOps::overrideBody($employee, $amountComponent, ['amount' => '7654.3215']), $actor)->view;
    $percent = PayrollOps::setOverride(PayrollOps::overrideBody($employee, $percentComponent, ['percent' => '12.3456']), $actor)->view;
    $calculated = PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-01'], $actor)->toArray();

    return [
        'views' => [$assignment->basicSalary, $amount->value, $percent->value, $assignment->effectiveFrom, $assignment->createdAt],
        'stored' => [
            sprintf('%.4F', (float) PayrollSeed::row('employee_salary_assignments', $assignment->assignmentId)['basic_salary']),
            sprintf('%.4F', (float) PayrollSeed::row('employee_salary_components', $amount->overrideId)['amount']),
            sprintf('%.4F', (float) PayrollSeed::row('employee_salary_components', $percent->overrideId)['percent']),
        ],
        'calculated' => [$calculated['basic'], array_column($calculated['lines'], 'amount'), $calculated['net']],
        // The same requests again are replays and a new equal one changes nothing: the comparisons are exact too.
        'again' => [
            PayrollOps::refusal(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['basic_salary' => '1234567.8905']), $actor))[0] ?? null,
            PayrollOps::refusal(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, $percentComponent, ['percent' => '12.3456']), $actor))[0] ?? null,
        ],
    ];
}

it('QA stores and returns identical figures from the writes under another timezone, a comma locale and a low float precision (AC-78)', function () {
    $amount = PayrollSeed::component('AMT');
    $percent = PayrollSeed::component('PCT', ['calculation' => 'percent_of_basic']);
    $expected = qsalpWrite('qsalp-base', $amount, $percent);
    $zone = date_default_timezone_get();
    $numeric = (string) setlocale(LC_NUMERIC, '0');
    $precision = (string) ini_get('precision');

    try {
        date_default_timezone_set('Pacific/Kiritimati');
        $comma = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de-DE', 'German_Germany.1252') !== false && localeconv()['decimal_point'] === ',';
        ini_set('precision', '4');
        $other = qsalpWrite('qsalp-other', $amount, $percent);
    } finally {
        date_default_timezone_set($zone);
        setlocale(LC_NUMERIC, $numeric);
        ini_set('precision', $precision);
    }

    fwrite(STDOUT, "\nwrites: comma-decimal locale took effect: ".($comma ? 'yes' : 'NO')."\n");

    expect($expected['views'])->toBe(['1234567.8905', '7654.3215', '12.3456', '2026-10-01', PayrollSeed::NOW])
        ->and($expected['again'])->toBe(['no_change', 'no_change'])
        ->and($other)->toBe($expected);
});

it('QA carries no stored or submitted figure or reason in a conflict, a no_change or a backdating refusal (AC-68, AC-73)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsalp-secret');
    $component = PayrollSeed::component('AMT');
    $assignment = PayrollOps::assignmentBody($employee, ['basic_salary' => '987654.321', 'reason' => 'qsalp-secret-reason']);
    $override = PayrollOps::overrideBody($employee, $component, ['amount' => '55555.5555', 'reason' => 'qsalp-secret-reason']);
    PayrollOps::assignSalary($assignment, $actor);
    PayrollOps::setOverride($override, $actor);
    $seen = [];

    foreach ([
        fn () => PayrollOps::assignSalary([...$assignment, 'basic_salary' => '1'], $actor),
        fn () => PayrollOps::assignSalary([...$assignment, 'assignment_id' => PayrollOps::ulid()], $actor),
        fn () => PayrollOps::assignSalary([...$assignment, 'assignment_id' => PayrollOps::ulid(), 'effective_from' => '2026-01-01'], $actor),
        fn () => PayrollOps::setOverride([...$override, 'amount' => '1'], $actor),
        fn () => PayrollOps::setOverride([...$override, 'override_id' => PayrollOps::ulid()], $actor),
        fn () => PayrollOps::setOverride([...$override, 'override_id' => PayrollOps::ulid(), 'effective_from' => '2026-01-01'], $actor),
    ] as $call) {
        try {
            $call();
            $seen[] = 'accepted';
        } catch (PayrollRefused $refused) {
            $seen[] = $refused->reason->value;
            $text = $refused->getMessage().' '.$refused->field.' '.json_encode($refused->context);

            foreach (['987654', '55555', 'qsalp-secret'] as $needle) {
                expect($text)->not->toContain($needle);
            }
        }
    }

    expect($seen)->toBe(['idempotency_conflict', 'no_change', 'backdated_before_latest', 'idempotency_conflict', 'no_change', 'backdated_before_latest']);
});

it('QA refuses day_locked on an employee\'s first assignment and on a clear, not only on a later figure (AC-32, AC-87)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsalp-locked');
    $component = PayrollSeed::component('AMT');
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['effective_from' => '2026-01-01', 'amount' => '5']), $actor);
    $first = PayrollOps::assignmentBody($employee, ['effective_from' => '2026-10-01']);
    $clear = PayrollOps::overrideBody($employee, $component, ['effective_from' => '2026-10-01', 'clear' => true]);
    $unbound = app(PayLock::class);
    app()->instance(PayLock::class, new RecordingPayLock($employee, '2026-10-01'));
    $before = PayrollWorld::snapshot();

    // No assignment exists yet, so nothing but the lock itself can refuse the first one.
    expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary($first, $actor)))->toBe(['day_locked', 'effective_from', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::setOverride($clear, $actor)))->toBe(['day_locked', 'effective_from', []])
        ->and(PayrollWorld::snapshot())->toBe($before);

    app()->instance(PayLock::class, $unbound);

    expect(PayrollOps::assignSalary($first, $actor)->view->revision)->toBe(1)
        ->and(PayrollOps::setOverride($clear, $actor)->view->mode)->toBe('clear');
});

it('QA does not mark an override superseded because another component was corrected on the same date (AC-41, AC-43)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsalp-keys');
    $one = PayrollSeed::component('ONCE');
    $two = PayrollSeed::component('TWICE');

    foreach ([[$one, '1'], [$two, '2'], [$two, '3']] as [$component, $amount]) {
        PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => $amount]), $actor);
    }

    $items = PayrollOps::listOverrides(['employee_id' => $employee], null, null, $actor)->items;

    expect(array_map(static fn ($view): array => [$view->componentCode, $view->revision, $view->superseded], $items))
        ->toBe([['ONCE', 1, false], ['TWICE', 2, false], ['TWICE', 1, true]]);
});

it('QA takes a window of one day, from equal to to, on both histories (AC-36, AC-43, D-59)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsalp-day');
    $component = PayrollSeed::component('AMT');
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor);
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => '1']), $actor);
    $window = ['employee_id' => $employee, 'from' => '2026-10-01', 'to' => '2026-10-01'];

    expect(PayrollOps::listAssignments($window, null, null, $actor)->items)->toHaveCount(1)
        ->and(PayrollOps::listOverrides($window, null, null, $actor)->items)->toHaveCount(1)
        ->and(PayrollOps::refusal(fn () => PayrollOps::listAssignments([...$window, 'to' => '2026-09-30'], null, null, $actor)))->toBe(['validation', 'to', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listOverrides([...$window, 'to' => '2026-09-30'], null, null, $actor)))->toBe(['validation', 'to', []]);
});

it('QA carries each of the five pay frequencies from the assignment into the calculation (AC-26, AC-52)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsalp-frequency');

    foreach (['monthly' => '01', 'biweekly' => '02', 'weekly' => '03', 'daily' => '04', 'hourly' => '05'] as $frequency => $day) {
        PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-10-'.$day, 'pay_frequency' => $frequency]), $actor);

        expect(PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-'.$day], $actor)->toArray()['pay_frequency'])->toBe($frequency);
    }
});

it('QA returns the in-force row and the calculation of a soft-deleted creator\'s rows unchanged (AC-84)', function () {
    $creator = PayrollSeed::actor('qsalp-creator', ['payroll.salaries.manage']);
    $reader = PayrollWorld::salaryReader();
    $employee = PayrollSeed::employee('qsalp-paid');
    $component = PayrollSeed::component('AMT');
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $creator);
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => '5']), $creator);
    $read = static fn (): array => [
        PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-01'], $reader)->toArray(),
        PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-01'], $reader)->toArray(),
    ];
    $before = $read();

    PayrollSeed::connection()->table('employees')->where('id', $creator)->update(['deleted_at' => PayrollSeed::NOW]);

    expect($before[0]['created_by'])->toBe($creator)
        ->and($read())->toBe($before);
});
