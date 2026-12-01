<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use InvalidArgumentException;

/**
 * What a recalculation does to a day's overtime record, pure (T-041 plan
 * section 4; AC-63, AC-65; D-21, D-48).
 *
 * An approval is a decision about a specific amount, so when the amount
 * changes the decision no longer applies; silently keeping an approved record
 * at the old figure would pay for hours the corrected punches deny. The unique
 * key (employee, date, type) forces reuse of the one row, hence `cancelled`.
 *
 * | existing | new minutes | result |
 * |---|---|---|
 * | none | 0 | nothing |
 * | none | above 0 | create pending, multiplier now |
 * | pending m | m | nothing |
 * | pending m | n above 0, n not m | pending at n, multiplier kept |
 * | pending | 0 | cancelled at 0 |
 * | approved or rejected m | m | nothing |
 * | approved or rejected m | n above 0, n not m | reopen: pending at n, fresh multiplier, decision cleared, audit "reopened" |
 * | approved | 0 | cancelled at 0, decision cleared, audit "cancelled" |
 * | rejected | 0 | cancelled at 0, no audit |
 * | cancelled | 0 | nothing |
 * | cancelled | above 0 | revive: pending at n, fresh multiplier, decision cleared |
 * | any, day locked | any | nothing |
 *
 * A pending record that is cancelled and a rejected one that is cancelled
 * write no audit row; an approved one does, because a decided record changing
 * silently would leave no trail.
 */
final class OvertimeReaction
{
    /**
     * @param  string  $multiplierNow  the setting as effective now, as the four-decimal string stored on a record
     *
     * @throws InvalidArgumentException `$newMinutes` is negative
     */
    public static function decide(?OvertimeState $existing, int $newMinutes, string $multiplierNow, bool $dayLocked): Reaction
    {
        if ($newMinutes < 0) {
            throw new InvalidArgumentException('Overtime minutes must not be negative.');
        }

        if ($dayLocked) {
            return Reaction::nothing();
        }

        if ($existing === null) {
            return $newMinutes === 0
                ? Reaction::nothing()
                : new Reaction(ReactionKind::Create, OvertimeStatus::Pending, $newMinutes, $multiplierNow, false, ReactionAudit::None);
        }

        return match ($existing->status) {
            OvertimeStatus::Pending => self::pending($existing, $newMinutes),
            OvertimeStatus::Approved => self::decided($existing, $newMinutes, $multiplierNow, ReactionAudit::Cancelled, true),
            OvertimeStatus::Rejected => self::decided($existing, $newMinutes, $multiplierNow, ReactionAudit::None, false),
            OvertimeStatus::Cancelled => $newMinutes === 0
                ? Reaction::nothing()
                : new Reaction(ReactionKind::Revive, OvertimeStatus::Pending, $newMinutes, $multiplierNow, true, ReactionAudit::None),
        };
    }

    private static function pending(OvertimeState $existing, int $newMinutes): Reaction
    {
        if ($newMinutes === $existing->minutes) {
            return Reaction::nothing();
        }

        return $newMinutes === 0
            ? new Reaction(ReactionKind::Cancel, OvertimeStatus::Cancelled, 0, null, false, ReactionAudit::None)
            : new Reaction(ReactionKind::Update, OvertimeStatus::Pending, $newMinutes, null, false, ReactionAudit::None);
    }

    /**
     * An approved or rejected record: untouched at the same minutes, reopened
     * at new minutes, cancelled at none.
     *
     * @param  ReactionAudit  $cancelAudit  the audit a cancellation of this status fires
     * @param  bool  $cancelClears  whether cancelling empties the decision columns
     */
    private static function decided(OvertimeState $existing, int $newMinutes, string $multiplierNow, ReactionAudit $cancelAudit, bool $cancelClears): Reaction
    {
        if ($newMinutes === $existing->minutes) {
            return Reaction::nothing();
        }

        return $newMinutes === 0
            ? new Reaction(ReactionKind::Cancel, OvertimeStatus::Cancelled, 0, null, $cancelClears, $cancelAudit)
            : new Reaction(ReactionKind::Reopen, OvertimeStatus::Pending, $newMinutes, $multiplierNow, true, ReactionAudit::Reopened);
    }
}
