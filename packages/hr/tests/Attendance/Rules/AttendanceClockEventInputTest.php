<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\ClockEventInput;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Illuminate\Support\Str;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - the strict parse of a clock event (Ruling 7 step 2,
| AC-28, AC-30, AC-33, AC-37, D-9, D-56)
|--------------------------------------------------------------------------
|
| Pure: no statement runs, so every rule is a dataset. The parse names the
| failing field and never a value.
*/

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function attClockBody(array $overrides = []): array
{
    return array_merge([
        'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZE',
        'type' => 'clock_in',
        'source' => 'web',
        'branch_id' => '01HZZZZZZZZZZZZZZZZZZZZZZB',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $body
 */
function attClockRefusal(array $body, ?string $terminal = null): HrRefused
{
    try {
        ClockEventInput::parse($body, $terminal);
    } catch (HrRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The parse was expected to refuse and did not.');
}

it('parses a web event: the ids upper-cased, the type and source as enums, no device time (AC-28)', function () {
    $input = ClockEventInput::parse(attClockBody(['employee_id' => '01hzzzzzzzzzzzzzzzzzzzzzze', 'branch_id' => '01hzzzzzzzzzzzzzzzzzzzzzzb']), null);

    expect($input->employeeId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZE')
        ->and($input->branchId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZB')
        ->and($input->type)->toBe(PunchType::ClockIn)
        ->and($input->source)->toBe(PunchSource::Web)
        ->and($input->id)->toBeNull()
        ->and($input->occurredAtMs)->toBeNull()
        ->and($input->terminalId)->toBeNull();
});

it('parses a pos_terminal event with the terminal argument, a device time and no branch (AC-30, AC-33)', function () {
    $terminal = strtolower((string) Str::ulid());

    $input = ClockEventInput::parse(
        ['employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZE', 'type' => 'break_start', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T05:30:00.125Z', 'id' => '01hzzzzzzzzzzzzzzzzzzzzzz1'],
        $terminal,
    );

    expect($input->terminalId)->toBe(strtoupper($terminal))
        ->and($input->branchId)->toBeNull()
        ->and($input->id)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ1')
        ->and($input->occurredAtMs)->toBe(1772429400125);
});

it('accepts a supplied branch for a pos_terminal event, for the handler to compare with the terminal\'s (AC-30)', function () {
    $input = ClockEventInput::parse(attClockBody(['source' => 'pos_terminal']), (string) Str::ulid());

    expect($input->branchId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZB');
});

it('refuses a missing required field, naming it (AC-28)', function (string $field) {
    $body = attClockBody();
    unset($body[$field]);

    expect(attClockRefusal($body)->field)->toBe($field);
})->with(['employee_id', 'type', 'source', 'branch_id']);

it('refuses what AC-28, AC-30, AC-33 and AC-37 refuse, as validation naming the field and never a value', function (array $override, ?string $terminal, string $field) {
    $refused = attClockRefusal(attClockBody($override), $terminal);

    expect($refused->reason)->toBe(HrRefusal::Validation)
        ->and($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue("named [{$refused->field}]")
        ->and($refused->getMessage())->not->toContain('SECRET');
})->with([
    'a note' => [['note' => 'SECRET'], null, 'note'],
    'a terminal id in the body' => [['source' => 'pos_terminal', 'terminal_id' => '01HZZZZZZZZZZZZZZZZZZZZZZT'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'terminal_id'],
    'an unknown field' => [['colour' => 'SECRET'], null, 'colour'],
    'a malformed employee' => [['employee_id' => 'nope'], null, 'employee_id'],
    'an employee that is not a string' => [['employee_id' => 7], null, 'employee_id'],
    'an unknown type' => [['type' => 'lunch'], null, 'type'],
    'a type in the wrong case' => [['type' => 'CLOCK_IN'], null, 'type'],
    'source manual' => [['source' => 'manual'], null, 'source'],
    'source system' => [['source' => 'system'], null, 'source'],
    'source biometric' => [['source' => 'biometric'], null, 'source'],
    'source import' => [['source' => 'import'], null, 'source'],
    'an unknown source' => [['source' => 'carrier-pigeon'], null, 'source'],
    'a malformed id' => [['id' => 'nope'], null, 'id'],
    'an id that is not a string' => [['id' => 12], null, 'id'],
    'a malformed branch' => [['branch_id' => 'nope'], null, 'branch_id'],
    'a null branch on web' => [['branch_id' => null], null, 'branch_id'],
    'a web event naming a terminal' => [[], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'terminal_id'],
    'a mobile event naming a terminal' => [['source' => 'mobile'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'terminal_id'],
    'a pos_terminal event with no terminal' => [['source' => 'pos_terminal'], null, 'terminal_id'],
    'a pos_terminal event with a malformed terminal' => [['source' => 'pos_terminal'], 'nope', 'terminal_id'],
    'a device time on web' => [['occurred_at' => '2026-03-02T05:30:00Z'], null, 'occurred_at'],
    'a device time on mobile' => [['source' => 'mobile', 'occurred_at' => '2026-03-02T05:30:00Z'], null, 'occurred_at'],
    'a null device time on web' => [['occurred_at' => null], null, 'occurred_at'],
    'a device time with an offset' => [['source' => 'pos_terminal', 'occurred_at' => '2026-03-02T05:30:00+00:00'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
    'a device time in lower case' => [['source' => 'pos_terminal', 'occurred_at' => '2026-03-02t05:30:00z'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
    'a device time with four decimals' => [['source' => 'pos_terminal', 'occurred_at' => '2026-03-02T05:30:00.1234Z'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
    'a device time that is not a date' => [['source' => 'pos_terminal', 'occurred_at' => '2026-02-30T05:30:00Z'], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
    'a device time that is a number' => [['source' => 'pos_terminal', 'occurred_at' => 1772429400], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
    'a null device time on a till' => [['source' => 'pos_terminal', 'occurred_at' => null], '01HZZZZZZZZZZZZZZZZZZZZZZT', 'occurred_at'],
]);

it('accepts a device time to the second, to the millisecond, and no more (AC-33)', function (string $iso, bool $ok) {
    $body = attClockBody(['source' => 'pos_terminal', 'occurred_at' => $iso]);

    if ($ok) {
        expect(ClockEventInput::parse($body, '01HZZZZZZZZZZZZZZZZZZZZZZT')->occurredAtMs)->not->toBeNull();

        return;
    }

    expect(attClockRefusal($body, '01HZZZZZZZZZZZZZZZZZZZZZZT')->field)->toBe('occurred_at');
})->with([
    'whole seconds' => ['2026-03-02T05:30:00Z', true],
    'one decimal' => ['2026-03-02T05:30:00.5Z', true],
    'three decimals' => ['2026-03-02T05:30:00.999Z', true],
    'four decimals' => ['2026-03-02T05:30:00.9999Z', false],
    'a space for the T' => ['2026-03-02 05:30:00Z', false],
    'a missing Z' => ['2026-03-02T05:30:00', false],
    'trailing text' => ['2026-03-02T05:30:00Z ', false],
]);
