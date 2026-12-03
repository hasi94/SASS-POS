<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use LogicException;
use stdClass;

/*
|--------------------------------------------------------------------------
| QA T-048 - the refusal context fence at its edges (AC-68, AC-70, AC-29
| context shape, plan Ruling 3).
|--------------------------------------------------------------------------
|
| A context may carry counts, flags, 26-character upper-case ids and strict
| dates under a closed set of keys, and nothing else. Found by mutation: the
| anchor of the id pattern could be loosened to accept an id followed by a
| newline, and no test noticed. The fence is the last defence against a figure
| or a free text reaching a caller inside a refusal, so each way round it is
| tried here, with the nearest acceptable value as the control.
*/

it('accepts only counts, flags, exact ids and strict dates under the closed key set, and refuses each nearest-miss value (AC-68, Ruling 3)', function () {
    $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    foreach ([
        'a count' => ['lines' => 3],
        'zero' => ['overrides' => 0],
        'a flag' => ['in_use' => true],
        'an id' => ['holder_id' => $id],
        'a date' => ['latest_effective_from' => '2026-07-01'],
        'a leap day' => ['latest_effective_from' => '2028-02-29'],
        'nested counts' => ['in_use' => ['lines' => 1, 'overrides' => 2]],
        'a list of ids' => ['assignments' => [$id, $id]],
        'no context' => [],
    ] as $label => $context) {
        expect(PayrollRefused::because(PayrollRefusal::InUse, 'Fixed text.', 'field', $context)->context)->toBe($context, $label);
    }

    $unsafe = [
        'an id and a newline' => ['holder_id' => $id."\n"],
        'an id and a space' => ['holder_id' => $id.' '],
        'a lower-case id' => ['holder_id' => strtolower($id)],
        'a 25-character id' => ['holder_id' => substr($id, 0, 25)],
        'a 27-character id' => ['holder_id' => $id.'0'],
        'a date and a newline' => ['latest_effective_from' => "2026-07-01\n"],
        'an impossible date' => ['latest_effective_from' => '2026-02-30'],
        'a loose date' => ['latest_effective_from' => '2026-7-1'],
        'a date-time' => ['latest_effective_from' => '2026-07-01 00:00:00'],
        'a money string' => ['holder_id' => '987654.3210'],
        'a percent string' => ['holder_id' => '77.7777'],
        'free text' => ['holder_id' => 'sentinel-salary-reason'],
        'an empty string' => ['holder_id' => ''],
        'a float' => ['lines' => 1.5],
        'null' => ['lines' => null],
        'an object' => ['lines' => new stdClass],
        'a figure inside a nested list' => ['in_use' => ['lines' => '55555.5555']],
        'a key outside the set' => ['basic_salary' => 1],
        'a number key outside the set' => [0 => 1],
    ];

    $passed = [];

    foreach ($unsafe as $label => $context) {
        try {
            PayrollRefused::because(PayrollRefusal::InUse, 'Fixed text.', 'field', $context);
            $passed[] = $label;
        } catch (LogicException) {
            // The fence held.
        }
    }

    expect($passed)->toBe([])
        ->and(count($unsafe))->toBe(19);
});
