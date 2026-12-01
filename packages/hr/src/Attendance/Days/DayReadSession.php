<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;

/**
 * One read's flags for stored days: `needs_review` and `final` as the clock
 * stands (T-041 plan Ruling 9, AC-60, AC-66, AC-68, D-52).
 *
 * Built by {@see DayReads::session()} for one instant. An employee's open
 * session is found once and a branch's session limit read once, however many
 * of that employee's days are presented. The rules themselves are
 * {@see DayFinality}'s; this class only remembers what it asked.
 */
final class DayReadSession
{
    /** @var array<string, OpenSession|null> by employee id */
    private array $sessions = [];

    /** @var array<string, int> by branch id */
    private array $hours = [];

    public function __construct(
        private readonly DayFinality $finality,
        private readonly AttendancePolicyReader $policies,
        private readonly int $nowMs,
    ) {}

    /**
     * Does a stored day need review now: the stored flag, or a live open
     * session on that date that is stale at the clock.
     */
    public function needsReview(object $day): bool
    {
        $open = $this->openSessionOf((string) $day->employee_id);

        return DayFinality::needsReview((bool) $day->needs_review, $this->dateOf($day), $open, $this->nowMs, $this->limitOf($open));
    }

    /**
     * Is a stored day final now: no live open session that is not stale, and
     * a date that is over in every timezone.
     */
    public function isFinal(object $day): bool
    {
        $open = $this->openSessionOf((string) $day->employee_id);

        return DayFinality::isFinal($this->dateOf($day), $open, $this->nowMs, $this->limitOf($open));
    }

    /**
     * A stored day as a read presents it: the stored columns, with the two flags
     * as the clock stands (`needs_review`, `final`) and the instants as ISO 8601.
     *
     * @return array<string, mixed>
     */
    public function present(object $day): array
    {
        return [
            'id' => (string) $day->id,
            'employee_id' => (string) $day->employee_id,
            'business_date' => $this->dateOf($day),
            'shift_id' => $day->shift_id === null ? null : (string) $day->shift_id,
            'first_in' => $this->instant($day->first_in),
            'last_out' => $this->instant($day->last_out),
            'worked_minutes' => (int) $day->worked_minutes,
            'break_minutes' => (int) $day->break_minutes,
            'late_minutes' => (int) $day->late_minutes,
            'early_leave_minutes' => (int) $day->early_leave_minutes,
            'overtime_minutes' => (int) $day->overtime_minutes,
            'status' => (string) $day->status,
            'needs_review' => $this->needsReview($day),
            'review_reason' => $day->review_reason === null ? null : (string) $day->review_reason,
            'is_locked' => (bool) $day->is_locked,
            'locked_at' => $day->locked_at === null ? null : (string) $day->locked_at,
            'locked_ref' => $day->locked_ref === null ? null : (string) $day->locked_ref,
            'recalculated_at' => (string) $day->recalculated_at,
            'final' => $this->isFinal($day),
            'leave_request_id' => $day->leave_request_id === null ? null : (string) $day->leave_request_id,
            'leave_paid_quantity' => LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($day->leave_paid_quantity)),
            'leave_unpaid_quantity' => LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($day->leave_unpaid_quantity)),
        ];
    }

    public function openSessionOf(string $employeeId): ?OpenSession
    {
        if (! array_key_exists($employeeId, $this->sessions)) {
            $this->sessions[$employeeId] = $this->finality->openSessionOf($employeeId);
        }

        return $this->sessions[$employeeId];
    }

    /**
     * A stored instant (`Y-m-d H:i:s.v`) as ISO 8601 UTC, or null for none.
     */
    public function instant(mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }

        $ms = WallClock::parseStorage((string) $stored);

        return $ms === null ? null : WallClock::formatIso($ms);
    }

    private function dateOf(object $day): string
    {
        return substr((string) $day->business_date, 0, 10);
    }

    /**
     * The staleness limit at the open session's own branch; unused (zero) when there is no open session.
     */
    private function limitOf(?OpenSession $open): int
    {
        if ($open === null) {
            return 0;
        }

        return $this->hours[$open->branchId] ??= $this->policies->at($open->branchId)->maxSessionHours;
    }
}
