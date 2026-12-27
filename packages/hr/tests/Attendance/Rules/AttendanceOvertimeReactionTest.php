<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\OvertimeReaction;
use Flexipos\Hr\Attendance\Rules\OvertimeState;
use Flexipos\Hr\Attendance\Rules\Reaction;
use Flexipos\Hr\Attendance\Rules\ReactionAudit;
use Flexipos\Hr\Attendance\Rules\ReactionKind;
use Flexipos\Hr\Attendance\Support\OvertimeStatus;

/*
|--------------------------------------------------------------------------
| OvertimeReaction: what a recalculation does to an overtime record (T-041
| plan step 8, section 4; AC-63, AC-65, D-21)
|--------------------------------------------------------------------------
|
| Pure. One row per case of the plan's table, each asserting the whole result:
| the kind of change, the new status and minutes, whether the multiplier is
| fresh or kept, whether the decision columns are cleared, and which audit
| action fires. The multiplier is stored as the setting formatted to four
| decimals, so the "fresh" value is the string handed in.
*/

function attReact(?string $status, ?int $minutes, int $new, bool $locked = false): Reaction
{
    $existing = $status === null ? null : new OvertimeState(OvertimeStatus::from($status), (int) $minutes);

    return OvertimeReaction::decide($existing, $new, '1.5000', $locked);
}

/**
 * @return array<string, mixed>
 */
function attReactionShape(Reaction $reaction): array
{
    return [
        'kind' => $reaction->kind->value,
        'status' => $reaction->status?->value,
        'minutes' => $reaction->minutes,
        'multiplier' => $reaction->multiplier,
        'clear' => $reaction->clearDecision,
        'audit' => $reaction->audit->value,
    ];
}

it('creates a pending record, with the multiplier now, when there was none and there is overtime', function () {
    expect(attReactionShape(attReact(null, null, 45)))->toBe([
        'kind' => 'create', 'status' => 'pending', 'minutes' => 45, 'multiplier' => '1.5000', 'clear' => false, 'audit' => 'none',
    ]);
});

it('does nothing when there was none and there is none', function () {
    expect(attReactionShape(attReact(null, null, 0)))->toBe([
        'kind' => 'nothing', 'status' => null, 'minutes' => null, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
    ]);
});

it('keeps a pending record at its minutes, takes new minutes with the multiplier kept, or cancels it at zero, silently', function () {
    expect(attReactionShape(attReact('pending', 30, 30))['kind'])->toBe('nothing')
        ->and(attReactionShape(attReact('pending', 30, 20)))->toBe([
            'kind' => 'update', 'status' => 'pending', 'minutes' => 20, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
        ])
        ->and(attReactionShape(attReact('pending', 30, 50)))->toBe([
            'kind' => 'update', 'status' => 'pending', 'minutes' => 50, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
        ])
        ->and(attReactionShape(attReact('pending', 30, 0)))->toBe([
            'kind' => 'cancel', 'status' => 'cancelled', 'minutes' => 0, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
        ]);
});

it('leaves an approved record untouched at the same minutes, reopens it on a change and cancels it at zero, each with its audit row', function () {
    expect(attReactionShape(attReact('approved', 60, 60)))->toBe([
        'kind' => 'nothing', 'status' => null, 'minutes' => null, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
    ])
        // AC-65: a correction that removes 30 of 60 minutes reopens the approval at 30, with a fresh multiplier.
        ->and(attReactionShape(attReact('approved', 60, 30)))->toBe([
            'kind' => 'reopen', 'status' => 'pending', 'minutes' => 30, 'multiplier' => '1.5000', 'clear' => true, 'audit' => 'reopened',
        ])
        ->and(attReactionShape(attReact('approved', 60, 90))['kind'])->toBe('reopen')
        ->and(attReactionShape(attReact('approved', 60, 0)))->toBe([
            'kind' => 'cancel', 'status' => 'cancelled', 'minutes' => 0, 'multiplier' => null, 'clear' => true, 'audit' => 'cancelled',
        ]);
});

it('leaves a rejected record untouched at the same minutes, reopens it on a change with an audit row, and cancels it at zero without one', function () {
    expect(attReactionShape(attReact('rejected', 60, 60))['kind'])->toBe('nothing')
        ->and(attReactionShape(attReact('rejected', 60, 40)))->toBe([
            'kind' => 'reopen', 'status' => 'pending', 'minutes' => 40, 'multiplier' => '1.5000', 'clear' => true, 'audit' => 'reopened',
        ])
        ->and(attReactionShape(attReact('rejected', 60, 0)))->toBe([
            'kind' => 'cancel', 'status' => 'cancelled', 'minutes' => 0, 'multiplier' => null, 'clear' => false, 'audit' => 'none',
        ]);
});

it('leaves a cancelled record alone at zero, and revives it as pending when overtime returns', function () {
    expect(attReactionShape(attReact('cancelled', 0, 0))['kind'])->toBe('nothing')
        ->and(attReactionShape(attReact('cancelled', 0, 25)))->toBe([
            'kind' => 'revive', 'status' => 'pending', 'minutes' => 25, 'multiplier' => '1.5000', 'clear' => true, 'audit' => 'none',
        ]);
});

it('never touches a record on a locked day, whatever the minutes (AC-65)', function () {
    foreach ([null, 'pending', 'approved', 'rejected', 'cancelled'] as $status) {
        foreach ([0, 30, 90] as $new) {
            expect([$status => attReactionShape(attReact($status, $status === null ? null : 60, $new, true))['kind']])->toBe([$status => 'nothing']);
        }
    }
});

it('names every kind and audit once, closed in both directions', function () {
    expect(array_map(static fn (ReactionKind $kind): string => $kind->value, ReactionKind::cases()))
        ->toBe(['nothing', 'create', 'update', 'cancel', 'reopen', 'revive'])
        ->and(array_map(static fn (ReactionAudit $audit): string => $audit->value, ReactionAudit::cases()))
        ->toBe(['none', 'reopened', 'cancelled']);
});

it('carries the multiplier only where the plan says it is fresh', function () {
    $fresh = [];

    foreach ([['pending', 30, 20], ['pending', 30, 0], ['approved', 60, 30], ['approved', 60, 0], ['rejected', 60, 40], ['rejected', 60, 0], ['cancelled', 0, 25]] as [$status, $minutes, $new]) {
        $fresh[$status.' '.$minutes.' -> '.$new] = attReact($status, $minutes, $new)->multiplier;
    }

    expect($fresh)->toBe([
        'pending 30 -> 20' => null, 'pending 30 -> 0' => null, 'approved 60 -> 30' => '1.5000', 'approved 60 -> 0' => null,
        'rejected 60 -> 40' => '1.5000', 'rejected 60 -> 0' => null, 'cancelled 0 -> 25' => '1.5000',
    ]);
});

it('refuses a negative minute count', function () {
    expect(fn () => attReact('pending', 30, -1))->toThrow(\InvalidArgumentException::class);
});
