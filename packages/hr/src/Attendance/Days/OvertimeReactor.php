<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Rules\OvertimeReaction;
use Flexipos\Hr\Attendance\Rules\OvertimeState;
use Flexipos\Hr\Attendance\Rules\Reaction;
use Flexipos\Hr\Attendance\Rules\ReactionAudit;
use Flexipos\Hr\Attendance\Rules\ReactionKind;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use Flexipos\Hr\Attendance\Support\OvertimeType;
use Illuminate\Support\Str;
use LogicException;

/**
 * Applies {@see OvertimeReaction}'s answer to a day's overtime record (T-041
 * plan Ruling 4 and 10, AC-63, AC-65, D-21).
 *
 * A recalculation that changes a day's overtime minutes calls this inside its
 * own transaction, under the day row's lock, after the day figures were
 * written. The record is read `FOR UPDATE`; the pure rules decide what to do;
 * this class does it and writes the audit row when the rules say one is due.
 *
 * **The two automatic actions** (`overtime_reopened`, `overtime_cancelled`) are
 * written **whenever the reaction fires**, including when a clock event, a
 * correction approval or a rebuild triggers it, with that operation's actor
 * (Q-8): "no audit row" for a clock event means the punch itself. Their rows
 * carry ids, dates, statuses and counts only, never a note or a decision text
 * (AC-73).
 *
 * The day is never locked here: the recalculation returns before this point for
 * a locked day, so a locked day's record is never changed (AC-65).
 */
final class OvertimeReactor
{
    public const ACTION_REOPENED = 'overtime_reopened';

    public const ACTION_CANCELLED = 'overtime_cancelled';

    public function __construct(
        private readonly OvertimeRows $rows,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @param  string  $multiplierNow  the setting as effective now, the four-decimal string a record stores
     * @param  string|null  $branchId  the branch of the day's first punch: a new record carries it
     * @param  bool  $plainRead  read the record with no lock instead of `FOR UPDATE`: the refresh of a leave decision (T-045 plan Ruling 5), which reads every date plainly after the employee's lock and writes only a record that exists or is created
     *
     * @throws LogicException a record is to be created and the day has no branch
     */
    public function react(string $employeeId, string $businessDate, string $dayId, int $overtimeMinutes, string $multiplierNow, ?string $branchId, ?string $actorId, int $nowMs, bool $plainRead = false): Reaction
    {
        $row = $plainRead
            ? $this->rows->forDayUnlocked($employeeId, $businessDate)
            : $this->rows->forDayForUpdate($employeeId, $businessDate);

        $reaction = OvertimeReaction::decide(
            $row === null ? null : new OvertimeState(OvertimeStatus::from((string) $row->status), (int) $row->minutes),
            $overtimeMinutes,
            $multiplierNow,
            false,
        );

        if ($reaction->kind === ReactionKind::Nothing) {
            return $reaction;
        }

        $now = WallClock::formatStorage($nowMs);

        if ($reaction->kind === ReactionKind::Create) {
            if ($branchId === null) {
                throw new LogicException('An overtime record needs the branch of the day\'s first punch.');
            }

            $this->rows->insert([
                'id' => strtoupper((string) Str::ulid()),
                'employee_id' => $employeeId,
                'business_date' => $businessDate,
                'attendance_day_id' => $dayId,
                'branch_id' => $branchId,
                'minutes' => $reaction->minutes,
                'rate_multiplier' => $reaction->multiplier,
                'type' => OvertimeType::Normal->value,
                'status' => OvertimeStatus::Pending->value,
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => null,
                'rejected_at' => null,
                'decision_note' => null,
                'note' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $reaction;
        }

        if ($row === null) {
            throw new LogicException('An overtime reaction other than a create needs an existing record.');
        }

        $changes = ['updated_at' => $now];

        if ($reaction->status !== null) {
            $changes['status'] = $reaction->status->value;
        }

        if ($reaction->minutes !== null) {
            $changes['minutes'] = $reaction->minutes;
        }

        if ($reaction->multiplier !== null) {
            $changes['rate_multiplier'] = $reaction->multiplier;
        }

        // A record that starts over (reopened, or revived from cancelled) belongs to the branch the day is at now.
        if (($reaction->kind === ReactionKind::Reopen || $reaction->kind === ReactionKind::Revive) && $branchId !== null) {
            $changes['branch_id'] = $branchId;
        }

        if ($reaction->clearDecision) {
            $changes += ['approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null];
        }

        $this->rows->update((string) $row->id, $changes);

        if ($reaction->audit !== ReactionAudit::None) {
            $after = $this->rows->byIdForUpdate((string) $row->id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                $reaction->audit === ReactionAudit::Reopened ? self::ACTION_REOPENED : self::ACTION_CANCELLED,
                AttendanceAuditActions::SUBJECT_OVERTIME,
                (string) $row->id,
                $this->auditShape($row),
                $after === null ? null : $this->auditShape($after),
            );
        }

        return $reaction;
    }

    /**
     * What an audit row carries for an overtime record: ids, a date, a status and counts.
     *
     * @return array<string, mixed>
     */
    private function auditShape(object $row): array
    {
        return [
            'employee_id' => (string) $row->employee_id,
            'business_date' => substr((string) $row->business_date, 0, 10),
            'status' => (string) $row->status,
            'minutes' => (int) $row->minutes,
            'rate_multiplier' => number_format((float) $row->rate_multiplier, 4, '.', ''),
        ];
    }
}
