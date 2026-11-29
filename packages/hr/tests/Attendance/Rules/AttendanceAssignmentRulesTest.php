<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Rules\AssignmentSpan;
use Flexipos\Hr\Exceptions\HrRefused;

/*
|--------------------------------------------------------------------------
| AssignmentRules: the shape, the overlap and the resolution of a roster entry
| (T-041 plan step 9; AC-21 to AC-24, AC-26; D-25)
|--------------------------------------------------------------------------
|
| Pure. Two assignments of one employee overlap when their date ranges
| intersect **and** their weekday sets share a weekday; an open end extends
| without limit. Every refusal is paired with the change that removes the
| cause.
*/

const ATT_AR_EMPLOYEE = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const ATT_AR_SHIFT = '01BX5ZZKBKACTAV9WEVGEMMVRY';
const ATT_AR_BRANCH = '01JABCDEFGHJKMNPQRSTVWXYZ0';
const ATT_AR_OTHER_BRANCH = '01JABCDEFGHJKMNPQRSTVWXYZ1';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function attArBody(array $overrides = []): array
{
    return array_merge(['employee_id' => ATT_AR_EMPLOYEE, 'shift_id' => ATT_AR_SHIFT, 'effective_from' => '2026-03-02'], $overrides);
}

/**
 * The result of parsing a body, as `ok` or `reason:field`.
 *
 * @param  array<string, mixed>  $body
 */
function attArParse(array $body): string
{
    try {
        AssignmentRules::forCreate($body);

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

/** @param  list<int>  $weekdays */
function attArSpan(string $from, ?string $to, array $weekdays = [1, 2, 3, 4, 5, 6, 7]): AssignmentSpan
{
    return new AssignmentSpan($from, $to, $weekdays);
}

function attArOverlap(AssignmentSpan $candidate, AssignmentSpan ...$existing): string
{
    try {
        AssignmentRules::assertNoOverlap($candidate, array_values($existing));

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value;
    }
}

it('AC-21: accepts a minimal body with every weekday and no end', function () {
    $input = AssignmentRules::forCreate(attArBody());

    expect($input->employeeId)->toBe(ATT_AR_EMPLOYEE)
        ->and($input->shiftId)->toBe(ATT_AR_SHIFT)
        ->and($input->effectiveFrom)->toBe('2026-03-02')
        ->and($input->effectiveTo)->toBeNull()
        ->and($input->weekdays)->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($input->branchId)->toBeNull();

    $full = AssignmentRules::forCreate(attArBody([
        'employee_id' => strtolower(ATT_AR_EMPLOYEE), 'effective_to' => '2026-03-31', 'weekdays' => [5, 1, 3], 'branch_id' => strtolower(ATT_AR_BRANCH),
    ]));

    // Ids are upper-cased; the weekdays are kept as supplied.
    expect($full->employeeId)->toBe(ATT_AR_EMPLOYEE)
        ->and($full->effectiveTo)->toBe('2026-03-31')
        ->and($full->weekdays)->toBe([5, 1, 3])
        ->and($full->branchId)->toBe(ATT_AR_BRANCH);
});

it('AC-21: takes real calendar dates only, and an end equal to the start', function () {
    expect(attArParse(attArBody(['effective_from' => '2024-02-29'])))->toBe('ok')
        ->and(attArParse(attArBody(['effective_from' => '2025-02-30'])))->toBe('validation:effective_from')
        ->and(attArParse(attArBody(['effective_to' => '2026-02-30'])))->toBe('validation:effective_to')
        ->and(attArParse(attArBody(['effective_to' => '2026-03-02'])))->toBe('ok');

    foreach (['2026-3-2', '02-03-2026', '2026-03-02T00:00:00Z', '2026-13-01', '', null, 20260302, ['2026-03-02'], ' 2026-03-02'] as $bad) {
        expect(attArParse(attArBody(['effective_from' => $bad])))->toBe('validation:effective_from');
    }

    expect(attArParse(attArBody(['effective_to' => 20260310])))->toBe('validation:effective_to');
});

it('AC-21: refuses an end before the start as date_order, and accepts the day after as the control', function () {
    expect(attArParse(attArBody(['effective_to' => '2026-03-01'])))->toBe('date_order:effective_to')
        ->and(attArParse(attArBody(['effective_to' => '2026-03-02'])))->toBe('ok')
        ->and(attArParse(attArBody(['effective_to' => '2026-03-03'])))->toBe('ok');
});

it('AC-21: refuses weekdays that are empty, duplicated, out of 1 to 7 or not integers', function () {
    foreach ([[], [1, 1], [0], [8], [1, 8], ['1'], [1.0], [true], [null], [[1]], ['mon'], [-1], 'all', 5, ['a' => 1], [1 => 1]] as $bad) {
        expect([json_encode($bad) => attArParse(attArBody(['weekdays' => $bad]))])->toBe([json_encode($bad) => 'validation:weekdays']);
    }

    foreach ([[1], [7], [1, 7], [1, 2, 3, 4, 5, 6, 7], [7, 6, 5]] as $good) {
        expect([json_encode($good) => attArParse(attArBody(['weekdays' => $good]))])->toBe([json_encode($good) => 'ok']);
    }
});

it('AC-21: refuses a malformed employee, shift or branch id, an unknown field, and a missing required one', function () {
    foreach (['employee_id', 'shift_id', 'branch_id'] as $field) {
        foreach (['', 'not-an-id', substr(ATT_AR_EMPLOYEE, 1), 7, ['x']] as $bad) {
            expect([$field => attArParse(attArBody([$field => $bad]))])->toBe([$field => 'validation:'.$field]);
        }
    }

    expect(attArParse(attArBody(['branch_id' => null])))->toBe('ok');

    foreach (['id', 'created_at', 'colour', 'crosses_midnight'] as $field) {
        expect([$field => attArParse(attArBody([$field => 'x']))])->toBe([$field => 'validation:']);
    }

    foreach (['employee_id', 'shift_id', 'effective_from'] as $required) {
        $body = attArBody();
        unset($body[$required]);

        expect([$required => attArParse($body)])->toBe([$required => 'validation:'.$required]);
    }
});

it('AC-22: overlaps only when the dates intersect and a weekday is shared', function () {
    $monToFri = attArSpan('2026-03-02', '2026-03-31', [1, 2, 3, 4, 5]);

    // Same dates, shared weekdays: overlap. Same dates, disjoint weekdays: the control.
    expect(attArOverlap(attArSpan('2026-03-02', '2026-03-31', [5, 6]), $monToFri))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-03-02', '2026-03-31', [6, 7]), $monToFri))->toBe('ok');

    // Adjacent dates: one ends the day before the other starts.
    expect(attArOverlap(attArSpan('2026-04-01', '2026-04-30', [1, 2, 3, 4, 5]), $monToFri))->toBe('ok')
        ->and(attArOverlap(attArSpan('2026-02-01', '2026-03-01', [1, 2, 3, 4, 5]), $monToFri))->toBe('ok')
        // Touching on one day is an intersection (the ranges are inclusive).
        ->and(attArOverlap(attArSpan('2026-03-31', '2026-04-30', [2]), $monToFri))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-02-01', '2026-03-02', [1]), $monToFri))->toBe('overlap')
        // Nested and enclosing ranges.
        ->and(attArOverlap(attArSpan('2026-03-10', '2026-03-12', [3]), $monToFri))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-01-01', '2026-12-31', [3]), $monToFri))->toBe('overlap');
});

it('AC-22: an open end extends without limit, and ending the existing one first lets the refused one in', function () {
    $open = attArSpan('2026-03-02', null, [1, 2, 3]);

    expect(attArOverlap(attArSpan('2030-01-01', null, [3]), $open))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2030-01-01', '2030-01-31', [3]), $open))->toBe('overlap')
        // Before the open one starts, and ending before it: no intersection.
        ->and(attArOverlap(attArSpan('2026-01-01', '2026-03-01', [3]), $open))->toBe('ok')
        // An open candidate starting before the existing start reaches it.
        ->and(attArOverlap(attArSpan('2026-01-01', null, [3]), attArSpan('2026-03-02', '2026-03-10', [3])))->toBe('overlap')
        // Disjoint weekdays never overlap, however open.
        ->and(attArOverlap(attArSpan('2026-01-01', null, [4, 5]), $open))->toBe('ok');

    // Control: end the existing one on 2026-03-31, and a start on 2026-04-01 is no longer refused.
    $ended = attArSpan('2026-03-02', '2026-03-31', [1, 2, 3]);

    expect(attArOverlap(attArSpan('2026-04-01', null, [3]), $open))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-04-01', null, [3]), $ended))->toBe('ok');
});

it('AC-22: judges against every existing assignment, and none means no overlap', function () {
    $a = attArSpan('2026-03-02', '2026-03-10', [1]);
    $b = attArSpan('2026-03-20', '2026-03-31', [1]);

    expect(attArOverlap(attArSpan('2026-03-11', '2026-03-19', [1]), $a, $b))->toBe('ok')
        ->and(attArOverlap(attArSpan('2026-03-11', '2026-03-20', [1]), $a, $b))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-03-01', '2026-03-30', [1]), $a, $b))->toBe('overlap')
        ->and(attArOverlap(attArSpan('2026-03-01', '2026-03-30', [1])))->toBe('ok');
});

it('AC-26: an assignment applies on a date in its range whose ISO weekday it names', function () {
    $monToFri = attArSpan('2026-03-02', '2026-03-31', [1, 2, 3, 4, 5]);

    expect(AssignmentRules::appliesOn($monToFri, '2026-03-02'))->toBeTrue()
        ->and(AssignmentRules::appliesOn($monToFri, '2026-03-06'))->toBeTrue()
        // 2026-03-07 is a Saturday and 2026-03-08 a Sunday.
        ->and(AssignmentRules::appliesOn($monToFri, '2026-03-07'))->toBeFalse()
        ->and(AssignmentRules::appliesOn($monToFri, '2026-03-08'))->toBeFalse()
        // The day before it starts and the day after it ends (a Monday and a Wednesday).
        ->and(AssignmentRules::appliesOn($monToFri, '2026-03-01'))->toBeFalse()
        ->and(AssignmentRules::appliesOn($monToFri, '2026-03-31'))->toBeTrue()
        ->and(AssignmentRules::appliesOn($monToFri, '2026-04-01'))->toBeFalse()
        // Open-ended: every later weekday it names.
        ->and(AssignmentRules::appliesOn(attArSpan('2026-03-02', null, [1]), '2031-03-03'))->toBeTrue()
        ->and(AssignmentRules::appliesOn(attArSpan('2026-03-02', null, [1]), '2031-03-04'))->toBeFalse();
});

it('AC-23: a shift at one branch refuses an assignment naming another, and any branch fits a shift with none', function () {
    $outcome = static function (?string $shiftBranch, ?string $assignmentBranch): string {
        try {
            AssignmentRules::assertBranchConsistent($shiftBranch, $assignmentBranch);

            return 'ok';
        } catch (HrRefused $refused) {
            return $refused->reason->value.':'.$refused->field;
        }
    };

    expect($outcome(ATT_AR_BRANCH, ATT_AR_OTHER_BRANCH))->toBe('validation:branch_id')
        ->and($outcome(ATT_AR_BRANCH, ATT_AR_BRANCH))->toBe('ok')
        ->and($outcome(ATT_AR_BRANCH, null))->toBe('ok')
        ->and($outcome(null, ATT_AR_OTHER_BRANCH))->toBe('ok')
        ->and($outcome(null, null))->toBe('ok');
});

it('AC-24: an end is on or after the start and strictly earlier than the current end, or any when open', function () {
    $outcome = static function (string $from, ?string $currentTo, string $newTo): string {
        try {
            return AssignmentRules::assertEnd($from, $currentTo, $newTo) ? 'changes' : 'no-op';
        } catch (HrRefused $refused) {
            return $refused->reason->value.':'.$refused->field;
        }
    };

    expect($outcome('2026-03-02', null, '2026-03-10'))->toBe('changes')
        ->and($outcome('2026-03-02', null, '2026-03-02'))->toBe('changes')
        ->and($outcome('2026-03-02', null, '2026-03-01'))->toBe('date_order:effective_to')
        ->and($outcome('2026-03-02', '2026-03-20', '2026-03-15'))->toBe('changes')
        // Ending to the current value changes nothing; later than it is refused.
        ->and($outcome('2026-03-02', '2026-03-20', '2026-03-20'))->toBe('no-op')
        ->and($outcome('2026-03-02', '2026-03-20', '2026-03-25'))->toBe('validation:effective_to')
        ->and($outcome('2026-03-02', '2026-03-20', '2026-03-01'))->toBe('date_order:effective_to')
        ->and($outcome('2026-03-02', null, '2026-03-32'))->toBe('validation:effective_to')
        ->and($outcome('2026-03-02', null, 'soon'))->toBe('validation:effective_to');
});

it('keeps the span of an input as the rules judge it', function () {
    $input = AssignmentRules::forCreate(attArBody(['effective_to' => '2026-03-31', 'weekdays' => [1, 2]]));
    $span = $input->span();

    expect([$span->from, $span->to, $span->weekdays])->toBe(['2026-03-02', '2026-03-31', [1, 2]])
        ->and(fn () => new AssignmentSpan('2026-03-02', null, []))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new AssignmentSpan('2026-03-02', null, [0]))->toThrow(\InvalidArgumentException::class);
});
