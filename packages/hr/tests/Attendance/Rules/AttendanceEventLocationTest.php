<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use ArrayObject;
use Flexipos\Contracts\Organization\TerminalAuthority;
use Flexipos\Hr\Attendance\Support\EventLocation;

/*
|--------------------------------------------------------------------------
| EventLocation: the branch a clock event's permission is asked at (T-041
| plan step 6, Ruling 3, D-44; AC-11 location half, AC-30)
|--------------------------------------------------------------------------
|
| The branch is taken from the command **without reading any HR table**:
| `web` and `mobile` name it in `branch_id` (when well-formed), and
| `pos_terminal` takes the terminal's own active branch from the published
| authority, falling back to a well-formed `branch_id`. Anything else is asked
| at no branch, which the resolver refuses, so a malformed request is
| `not_permitted` and not `validation`.
|
| Pure but for the one injected read, so the authority is a recording fake.
*/

const ATT_LOC_X = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const ATT_LOC_Y = '01BX5ZZKBKACTAV9WEVGEMMVRY';
const ATT_LOC_T = '01JABCDEFGHJKMNPQRSTVWXYZ0';

/**
 * @param  array<string, string>  $active  terminal id => branch id of an active terminal
 * @param  ArrayObject<int, string>  $asked  receives every terminal id the authority is asked about
 */
function attLocation(array $active, ArrayObject $asked): EventLocation
{
    return new EventLocation(new class($active, $asked) implements TerminalAuthority
    {
        /**
         * @param  array<string, string>  $active
         * @param  ArrayObject<int, string>  $asked
         */
        public function __construct(private readonly array $active, private readonly ArrayObject $asked) {}

        public function activeBranchOf(string $terminalId): ?string
        {
            $this->asked->append($terminalId);

            return $this->active[$terminalId] ?? null;
        }

        public function isPaused(string $terminalId): bool
        {
            return false;
        }

        public function recordSeen(string $terminalId): void {}
    });
}

it('asks a web or mobile event at its well-formed branch_id, upper-cased', function () {
    $location = attLocation([], new ArrayObject);

    foreach (['web', 'mobile'] as $source) {
        expect($location->branchOf($source, null, ATT_LOC_X))->toBe(ATT_LOC_X)
            ->and($location->branchOf($source, null, strtolower(ATT_LOC_X)))->toBe(ATT_LOC_X)
            ->and($location->branchOf($source, null, ATT_LOC_Y))->toBe(ATT_LOC_Y);
    }
});

it('asks a web or mobile event at no branch when branch_id is missing or malformed', function () {
    $location = attLocation([], new ArrayObject);

    foreach (['web', 'mobile'] as $source) {
        foreach ([null, '', 'not-a-ulid', substr(ATT_LOC_X, 1), ATT_LOC_X.'0', 'ILOU'.substr(ATT_LOC_X, 4), 12345, true, [ATT_LOC_X], ATT_LOC_X."\n", ' '.ATT_LOC_X] as $bad) {
            expect([$source => $location->branchOf($source, null, $bad)])->toBe([$source => null]);
        }
    }
});

it('never asks the terminal authority for a web or mobile event, even when a terminal id is present', function () {
    $location = attLocation([ATT_LOC_T => ATT_LOC_Y], $asked = new ArrayObject);

    expect($location->branchOf('web', ATT_LOC_T, ATT_LOC_X))->toBe(ATT_LOC_X)
        ->and($location->branchOf('mobile', ATT_LOC_T, null))->toBeNull()
        ->and($asked->getArrayCopy())->toBe([]);
});

it('asks a pos_terminal event at its terminal\'s active branch, whatever branch_id says', function () {
    $location = attLocation([ATT_LOC_T => ATT_LOC_Y], $asked = new ArrayObject);

    expect($location->branchOf('pos_terminal', ATT_LOC_T, null))->toBe(ATT_LOC_Y)
        ->and($location->branchOf('pos_terminal', ATT_LOC_T, ATT_LOC_X))->toBe(ATT_LOC_Y)
        ->and($location->branchOf('pos_terminal', ATT_LOC_T, 'garbage'))->toBe(ATT_LOC_Y)
        ->and($asked->getArrayCopy())->toBe([ATT_LOC_T, ATT_LOC_T, ATT_LOC_T]);
});

it('falls back to a well-formed branch_id when the terminal is not active or absent, and to none otherwise', function () {
    $location = attLocation([], $asked = new ArrayObject);

    // An inactive (paused, revoked or unknown) terminal: the authority answers null.
    expect($location->branchOf('pos_terminal', ATT_LOC_T, ATT_LOC_X))->toBe(ATT_LOC_X)
        ->and($location->branchOf('pos_terminal', ATT_LOC_T, strtolower(ATT_LOC_X)))->toBe(ATT_LOC_X)
        ->and($location->branchOf('pos_terminal', ATT_LOC_T, null))->toBeNull()
        ->and($location->branchOf('pos_terminal', ATT_LOC_T, 'garbage'))->toBeNull()
        // No terminal id at all: nothing to ask, and the field decides.
        ->and($location->branchOf('pos_terminal', null, ATT_LOC_X))->toBe(ATT_LOC_X)
        ->and($location->branchOf('pos_terminal', null, null))->toBeNull()
        // The authority was asked for the first four and not for the last two.
        ->and($asked->getArrayCopy())->toBe([ATT_LOC_T, ATT_LOC_T, ATT_LOC_T, ATT_LOC_T]);
});

it('treats a source it does not know as a request that names its branch in branch_id', function () {
    $location = attLocation([ATT_LOC_T => ATT_LOC_Y], $asked = new ArrayObject);

    // `manual`, `system`, a reserved value and a non-string reach the shape check later and are refused `validation`
    // there; here they must not be asked at the terminal's branch.
    foreach (['manual', 'system', 'biometric', 'import', 'bogus', '', null, 7, ['web']] as $source) {
        expect($location->branchOf($source, ATT_LOC_T, ATT_LOC_X))->toBe(ATT_LOC_X)
            ->and($location->branchOf($source, ATT_LOC_T, null))->toBeNull();
    }

    expect($asked->getArrayCopy())->toBe([]);
});
