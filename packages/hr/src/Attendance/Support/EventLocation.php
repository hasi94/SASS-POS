<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Contracts\Organization\TerminalAuthority;
use Illuminate\Support\Str;

/**
 * The branch a clock event's permission is asked at (T-041 plan Ruling 3,
 * D-44, AC-11, AC-30).
 *
 * **Taken from the command without reading any HR table**, so the permission
 * check stays the first statement of the handler and a caller without the key
 * learns nothing about what is stored:
 *
 * - `pos_terminal`: the terminal's own active branch, from the published
 *   {@see TerminalAuthority} (a read of `terminals`, not an HR table), falling
 *   back to a well-formed `branch_id` field when the terminal is not active or
 *   no terminal id was supplied;
 * - anything else (`web`, `mobile`, and a value the shape check will refuse
 *   later): a well-formed `branch_id` field.
 *
 * A missing or malformed branch is `null`, which the resolver refuses for a
 * branch-scoped key: the request is `not_permitted`, not `validation` and not
 * `terminal_not_active`. A source that is not a caller value is deliberately
 * asked at the field, so a permitted caller who sends one reaches the
 * `validation` refusal it deserves instead of an unrelated `not_permitted`.
 */
final class EventLocation
{
    public function __construct(private readonly TerminalAuthority $terminals) {}

    public function branchOf(mixed $source, ?string $terminalId, mixed $branchField): ?string
    {
        if ($source === PunchSource::PosTerminal->value && $terminalId !== null) {
            $own = $this->terminals->activeBranchOf($terminalId);

            if ($own !== null) {
                return $own;
            }
        }

        return self::wellFormed($branchField);
    }

    /**
     * The upper-cased id when the value is a 26-character ULID, else null. The
     * branch a decision names (a correction, an overtime record) is read the
     * same way: a missing or malformed one asks the permission at no branch.
     */
    public static function wellFormed(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) !== 26 || ! Str::isUlid($value)) {
            return null;
        }

        return strtoupper($value);
    }
}
