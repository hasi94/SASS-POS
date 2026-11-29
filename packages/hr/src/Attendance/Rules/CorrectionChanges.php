<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Illuminate\Support\Str;

/**
 * Parsing a correction's items and checking the sequence they leave, pure
 * (T-041 AC-47, AC-48, AC-52; D-11, D-50; Q-10).
 *
 * **Parsing.** `changes` is a list of one to ten items, each exactly
 * `{"op":"add","type":<punch type>,"at":<ISO 8601 UTC instant>}` or
 * `{"op":"void","record_id":<id>}`, with no other key. A malformed list is
 * `validation` naming `changes`; a malformed item names `changes[i]`, never its
 * contents.
 *
 * **Applying.** The voids are applied first, then the adds, to the employee's
 * effective punches of the business date, and the result must hold:
 *
 * 1. every void names an effective punch of this date at the correction's
 *    branch, and only once (otherwise `validation` naming the item: a
 *    requester cannot probe another employee's records);
 * 2. a clock-in add falls on the correction's business date in the branch
 *    zone (Q-10); a later punch of a night session may cross midnight;
 * 3. no add repeats a stored row (a voided one included, since the unique key
 *    spans it) or another add: `duplicate_punch`;
 * 4. the date holds at most fifty rows once the adds are in: `punch_limit`;
 * 5. the alternation holds over the whole result, each session at one branch:
 *    `sequence_invalid`. The last session may be open.
 *
 * The same check runs at request time and again at approval (AC-48).
 */
final class CorrectionChanges
{
    /**
     * @return list<CorrectionChange>
     *
     * @throws HrRefused validation
     */
    public static function parse(mixed $changes): array
    {
        if (! is_array($changes) || ! array_is_list($changes) || $changes === [] || count($changes) > AttendanceLimits::CHANGES_MAX) {
            throw HrRefused::validation('changes', 'The changes must be a list of 1 to '.AttendanceLimits::CHANGES_MAX.' items.');
        }

        $parsed = [];

        foreach ($changes as $position => $item) {
            $parsed[] = self::item($item, $position);
        }

        return $parsed;
    }

    /**
     * The items as the `changes` column stores them: the canonical spelling of
     * what {@see self::parse()} accepts, so a stored correction parses again to
     * the same items.
     *
     * @param  list<CorrectionChange>  $changes
     * @return list<array<string, string>>
     */
    public static function toStored(array $changes): array
    {
        $stored = [];

        foreach ($changes as $change) {
            $stored[] = $change->type === null
                ? ['op' => 'void', 'record_id' => (string) $change->recordId]
                : ['op' => 'add', 'type' => $change->type->value, 'at' => WallClock::formatIso((int) $change->at)];
        }

        return $stored;
    }

    /**
     * The employee's effective punches for the date after the correction.
     *
     * @param  list<CorrectionChange>  $changes
     * @return list<Punch> in sort order; adds carry no id and the correction's branch
     *
     * @throws HrRefused validation, duplicate_punch, punch_limit, sequence_invalid
     */
    public static function apply(array $changes, CorrectionDay $day): array
    {
        $effectiveById = [];

        foreach ($day->effective as $punch) {
            if ($punch->id !== null) {
                $effectiveById[$punch->id] = $punch;
            }
        }

        $voided = [];
        $adds = [];

        foreach ($changes as $position => $change) {
            $type = $change->type;

            if ($type === null) {
                $id = (string) $change->recordId;
                $stored = $effectiveById[$id] ?? null;

                if ($stored === null || $stored->branchId !== $day->branchId || isset($voided[$id])) {
                    throw self::invalidItem($position, 'The item names a punch that cannot be voided here.');
                }

                $voided[$id] = true;

                continue;
            }

            $at = (int) $change->at;

            if ($type === PunchType::ClockIn && WallClock::businessDate($at, $day->timezone) !== $day->businessDate) {
                throw self::invalidItem($position, 'A clock-in must fall on the correction\'s business date.');
            }

            $adds[] = new Punch($type, $at, $day->branchId, PunchSource::Manual);
        }

        self::assertNoDuplicate($adds, $day);

        if (count($day->rows) + count($adds) > AttendanceLimits::PUNCHES_PER_DAY_MAX) {
            throw HrRefused::because(HrRefusal::PunchLimit, 'The date would hold more than '.AttendanceLimits::PUNCHES_PER_DAY_MAX.' punches.');
        }

        $result = Punch::sorted([
            ...array_values(array_filter($day->effective, static fn (Punch $punch): bool => $punch->id === null || ! isset($voided[$punch->id]))),
            ...$adds,
        ]);

        if (! PunchSequence::isValid($result) || ! self::sessionsHoldOneBranch($result)) {
            throw HrRefused::because(HrRefusal::SequenceInvalid, 'The punches that would remain are not a valid sequence.');
        }

        return $result;
    }

    /**
     * @throws HrRefused validation naming `changes[$position]`
     */
    private static function item(mixed $item, int $position): CorrectionChange
    {
        if (! is_array($item)) {
            throw self::invalidItem($position, 'The item must be an object.');
        }

        $keys = array_map('strval', array_keys($item));
        sort($keys);

        if (($item['op'] ?? null) === 'add' && $keys === ['at', 'op', 'type']) {
            $type = is_string($item['type']) ? PunchType::tryFrom($item['type']) : null;
            $at = is_string($item['at']) ? WallClock::parseUtc($item['at']) : null;

            if ($type === null || $at === null) {
                throw self::invalidItem($position, 'An add needs a punch type and an ISO 8601 UTC instant ending in Z.');
            }

            return CorrectionChange::add($type, $at);
        }

        if (($item['op'] ?? null) === 'void' && $keys === ['op', 'record_id']) {
            $id = $item['record_id'];

            if (! is_string($id) || strlen($id) !== 26 || ! Str::isUlid($id)) {
                throw self::invalidItem($position, 'A void needs the id of a punch.');
            }

            return CorrectionChange::void(strtoupper($id));
        }

        throw self::invalidItem($position, 'The item must be an add or a void with exactly its own keys.');
    }

    /**
     * No add may repeat a stored row or another add (type and instant).
     *
     * @param  list<Punch>  $adds
     *
     * @throws HrRefused duplicate_punch
     */
    private static function assertNoDuplicate(array $adds, CorrectionDay $day): void
    {
        $seen = [];

        foreach ($day->rows as $row) {
            $seen[$row->type->value.'|'.$row->at] = true;
        }

        foreach ($adds as $add) {
            $key = $add->type->value.'|'.$add->at;

            if (isset($seen[$key])) {
                throw HrRefused::because(HrRefusal::DuplicatePunch, 'The correction adds a punch that already exists.');
            }

            $seen[$key] = true;
        }
    }

    /**
     * Does every session keep to the branch it started at? (D-10)
     *
     * @param  list<Punch>  $sorted
     */
    private static function sessionsHoldOneBranch(array $sorted): bool
    {
        $state = ClockState::Out;
        $branch = null;

        foreach ($sorted as $punch) {
            if ($punch->type === PunchType::ClockIn) {
                $branch = $punch->branchId;
            } elseif ($branch !== $punch->branchId) {
                return false;
            }

            $state = $punch->type->stateAfter();

            if ($state === ClockState::Out) {
                $branch = null;
            }
        }

        return true;
    }

    private static function invalidItem(int $position, string $message): HrRefused
    {
        return HrRefused::validation("changes[{$position}]", $message);
    }
}
