<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RecordClockEvent;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Organization\TerminalAuthority;
use Flexipos\Hr\Attendance\Days\DayContext;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\ClockEventInput;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\SequenceDecision;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Attendance\Support\TimeSource;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Record one clock event (T-041 plan step 14, Rulings 3, 4, 5, 7, 8; AC-27 to
 * AC-40, AC-44, AC-45).
 *
 * **The order of checks is the contract (AC-27, Ruling 7)**, and the first
 * failing one answers, with nothing written:
 *
 *   permission, shape, replay by id, employee, acting, branch and terminal,
 *   time; then inside the transaction a second replay check, the locked day,
 *   the punch limit, the sequence, the locked day of a stale session a clock-in
 *   would close, the unique key.
 *
 * Permission is the first statement and reads no HR table: `clock` for oneself,
 * `clock_others` for another, asked at the branch the request names (the
 * terminal's own for a till). The clock is read **once**, right after it. A
 * replay is answered before any state rule, so it still succeeds after a lock, a
 * void, a status change or later punches, and it never resurrects a voided
 * punch because nothing is written.
 *
 * **The transaction opens by locking the employee set exclusively, in ascending
 * id order**: the subject and the actor. That row exists whatever the punch
 * history is, which an empty range lock would not give (FP-468, Ruling 4). The
 * rest reads under shared locks from then on; the day row is `FOR UPDATE`.
 * Nothing here relies on a gap lock.
 *
 * A clock-in over a stale open session first has the system close that session
 * (a `clock_out`, source `system`, at the session's own clock-in instant, or the
 * first free millisecond after it when a voided row holds that key, so no pay
 * is invented, AC-36, {@see self::closeInstant()}); the close is exempt from the
 * punch limit (Q-14). The
 * candidate is inserted before the close so that a unique-key violation on the
 * caller's own id (the second send of one event, racing the first) leaves
 * nothing behind. Then every affected day and its overtime record are
 * recomputed in the same transaction (AC-40). **The punch writes no audit row**
 * (D-14); an overtime reaction it triggers does.
 */
final class RecordClockEventHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_CLOCK;

    public const PERMISSION_OTHERS = AttendancePermissions::ATTENDANCE_CLOCK_OTHERS;

    /** The note the system writes on the close it appends to a stale session (AC-36). */
    private const SYSTEM_NOTE = 'missed_clock_out';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EventLocation $location,
        private readonly EmployeeStandings $employees,
        private readonly TerminalAuthority $terminals,
        private readonly BranchReferences $branches,
        private readonly AttendancePolicyReader $policies,
        private readonly PunchRows $punches,
        private readonly DayRows $days,
        private readonly DayRecalculator $recalculator,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(RecordClockEvent $command): RecordClockEventResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $terminalId = $command->terminalId === null ? null : strtoupper($command->terminalId);

        $this->authorize->requireAt(
            $actorId,
            $this->isSelf($command->fields, $actorId) ? self::PERMISSION : self::PERMISSION_OTHERS,
            $this->location->branchOf($command->fields['source'] ?? null, $terminalId, $command->fields['branch_id'] ?? null),
        );

        $nowMs = AttendanceClock::millis($this->clock);
        $input = ClockEventInput::parse($command->fields, $terminalId);

        if ($input->id !== null && ($stored = $this->punches->byIdUnlocked($input->id)) !== null) {
            return $this->replayOf($stored, $input);
        }

        $this->assertEmployee($this->employees->standingOf($input->employeeId));

        $branchId = $this->branchOf($input);
        $policy = $this->policies->at($branchId, $input->terminalId);

        $punchedAt = $input->occurredAtMs ?? $nowMs;
        $this->assertTime($input, $policy, $nowMs);

        $context = $this->recalculator->context();
        $zone = $context->timezoneOf($branchId);
        $result = null;

        $this->tenant->get()->transaction(function () use ($input, $actorId, $branchId, $policy, $punchedAt, $nowMs, $context, $zone, &$result): void {
            $result = $this->write($input, $actorId, $branchId, $policy, $punchedAt, $nowMs, $context, $zone);
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        if (! $result instanceof RecordClockEventResult) {
            throw new LogicException('A clock event transaction finished without an answer.');
        }

        return $result;
    }

    /**
     * Is the event about the actor themselves? Decides which key is asked; a
     * malformed `employee_id` is not the actor's, and is refused as `validation`
     * only after the permission passes.
     *
     * @param  array<array-key, mixed>  $fields
     */
    private function isSelf(array $fields, ?string $actorId): bool
    {
        $employee = $fields['employee_id'] ?? null;

        return $actorId !== null && is_string($employee) && strtoupper($employee) === $actorId;
    }

    /**
     * @throws HrRefused not_found, employee_not_active
     */
    private function assertEmployee(EmployeeStanding $standing): void
    {
        if ($standing === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        if ($standing === EmployeeStanding::NotActing) {
            throw HrRefused::because(HrRefusal::EmployeeNotActive, 'The employee is not in a status that may clock.', 'employee_id');
        }
    }

    /**
     * The branch the punch is recorded at, after the terminal and the branch
     * are judged (AC-30): a till's own branch, never one it names; a web or
     * mobile event's stated one, which must exist and be active.
     *
     * @throws HrRefused terminal_not_active, branch_mismatch, reference_not_found, reference_inactive
     */
    private function branchOf(ClockEventInput $input): string
    {
        if ($input->source === PunchSource::PosTerminal) {
            $own = $input->terminalId === null ? null : $this->terminals->activeBranchOf($input->terminalId);

            if ($own === null) {
                throw HrRefused::because(HrRefusal::TerminalNotActive, 'The terminal is not active.', 'terminal_id');
            }

            if ($input->branchId !== null && $input->branchId !== $own) {
                throw HrRefused::because(HrRefusal::BranchMismatch, 'The branch_id is not the terminal\'s branch.', 'branch_id');
            }

            $this->branches->assertLive($own);

            return $own;
        }

        if ($input->branchId === null) {
            throw HrRefused::validation('branch_id', 'The branch_id is required for a web or mobile event.');
        }

        $this->branches->assertLive($input->branchId);

        return $input->branchId;
    }

    /**
     * A device time later than the clock plus the skew, or older than the clock
     * less the offline age, is refused; **exactly at either limit is accepted**
     * (AC-33).
     *
     * @throws HrRefused time_in_future, event_too_old
     */
    private function assertTime(ClockEventInput $input, AttendancePolicy $policy, int $nowMs): void
    {
        if ($input->occurredAtMs === null) {
            return;
        }

        if ($input->occurredAtMs > $nowMs + $policy->futureSkewSeconds * AttendanceLimits::MILLIS_PER_SECOND) {
            throw HrRefused::because(HrRefusal::TimeInFuture, 'The occurred_at is later than the server clock allows.', 'occurred_at');
        }

        if ($input->occurredAtMs < $nowMs - $policy->maxOfflineAgeHours * AttendanceLimits::MILLIS_PER_HOUR) {
            throw HrRefused::because(HrRefusal::EventTooOld, 'The occurred_at is older than a device event may be; request a correction.', 'occurred_at');
        }
    }

    /**
     * The transaction body: lock, replay again, read the neighbours, then judge
     * and write (steps 7.1 to 7.9 of Ruling 7).
     *
     * @throws HrRefused
     */
    private function write(ClockEventInput $input, ?string $actorId, string $branchId, AttendancePolicy $policy, int $punchedAt, int $nowMs, DayContext $context, string $zone): RecordClockEventResult
    {
        $this->lockEmployees($input->employeeId, $actorId);

        if ($input->id !== null && ($stored = $this->punches->byIdShared($input->id)) !== null) {
            return $this->replayOf($stored, $input);
        }

        $candidate = new Punch($input->type, $punchedAt, $branchId, $input->source);
        $neighbours = $this->neighbours($input->employeeId, $punchedAt);

        $known = $neighbours['punches'];
        $open = PunchSequence::openSessionOf(array_values(array_filter($known, static fn (Punch $punch): bool => Punch::compare($punch, $candidate) <= 0)));

        $date = match (true) {
            $input->type === PunchType::ClockIn => WallClock::businessDate($punchedAt, $zone),
            $open === null => null,
            default => $this->punches->dateOf($neighbours['rows'][(string) $open->id]),
        };

        if ($date !== null) {
            $this->assertDayOpen($input->employeeId, $date);

            if ($this->punches->countForDateShared($input->employeeId, $date) >= AttendanceLimits::PUNCHES_PER_DAY_MAX) {
                throw HrRefused::because(HrRefusal::PunchLimit, 'The employee already holds the most punches one business date may carry.', null);
            }
        }

        $decision = PunchSequence::judge($known, $candidate, $policy->maxSessionHours);

        if (! $decision->accepted) {
            throw $this->sequenceRefusal($decision);
        }

        if ($date === null) {
            throw new LogicException('An accepted punch has no business date.');
        }

        $stale = $decision->staleSessionToClose;

        // The stale session's own date is checked with the candidate's, before the unique key: a request that fails both is day_locked (AC-27).
        if ($stale !== null) {
            $this->assertDayOpen($input->employeeId, $this->punches->dateOf($neighbours['rows'][(string) $stale->id]));
        }

        if ($this->punches->byKeyShared($input->employeeId, $input->type, $punchedAt) !== null) {
            throw $this->duplicate();
        }

        $id = $input->id ?? strtoupper((string) Str::ulid());

        try {
            $this->punches->insert($this->row($id, $input, $branchId, $punchedAt, $date, $actorId, $nowMs));
        } catch (UniqueConstraintViolationException) {
            // The same id raced in from another request and won: answer as its replay, or refuse a different payload.
            $winner = $input->id === null ? null : $this->punches->byIdShared($input->id);

            if ($winner !== null) {
                return $this->replayOf($winner, $input);
            }

            throw $this->duplicate();
        }

        $dates = [$date];

        if ($stale !== null) {
            $dates[] = $this->closeStale($input->employeeId, $stale, $neighbours['rows'][(string) $stale->id], $nowMs);
        }

        sort($dates, SORT_STRING);

        foreach (array_values(array_unique($dates)) as $affected) {
            $this->recalculator->recalculate($context, $input->employeeId, $affected, $nowMs, $actorId);
        }

        return new RecordClockEventResult(
            $id,
            $input->type->value,
            $input->type->stateAfter()->value,
            $date,
            WallClock::formatIso($punchedAt),
            ($input->occurredAtMs === null ? TimeSource::Server : TimeSource::Device)->value,
            false,
        );
    }

    /**
     * Lock the subject's row and the actor's, exclusively, in ascending id order
     * (Ruling 4), and judge the subject from the locked answer.
     *
     * @throws HrRefused not_found, employee_not_active
     */
    private function lockEmployees(string $employeeId, ?string $actorId): void
    {
        $ids = array_values(array_unique(array_filter([$employeeId, $actorId], static fn (?string $id): bool => $id !== null)));
        sort($ids, SORT_STRING);

        foreach ($ids as $id) {
            $standing = $this->employees->lockStandingOf($id);

            if ($id === $employeeId) {
                $this->assertEmployee($standing);
            }
        }
    }

    /**
     * What the candidate is judged against: the latest effective clock-in at or
     * before it, and the effective punches on either side, as pure punches, and
     * the rows they came from by id.
     *
     * @return array{punches: list<Punch>, rows: array<string, object>}
     */
    private function neighbours(string $employeeId, int $punchedAt): array
    {
        $rows = [];

        $session = $this->punches->latestEffectiveClockInAtOrBeforeShared($employeeId, $punchedAt);

        foreach ([...($session === null ? [] : [$session]), ...$this->punches->effectiveAtOrBeforeShared($employeeId, $punchedAt), ...$this->punches->effectiveAtOrAfterShared($employeeId, $punchedAt)] as $row) {
            $rows[(string) $row->id] = $row;
        }

        return [
            'punches' => array_values(array_map($this->punches->punchOf(...), $rows)),
            'rows' => $rows,
        ];
    }

    /**
     * @throws HrRefused day_locked
     */
    private function assertDayOpen(string $employeeId, string $businessDate): void
    {
        $day = $this->days->forUpdate($employeeId, $businessDate);

        if ($day !== null && (bool) $day->is_locked) {
            throw HrRefused::because(HrRefusal::DayLocked, 'The business date is locked.', null);
        }
    }

    /**
     * The row a candidate is stored as (AC-28): the actor is who entered it,
     * the receipt time is the server's, and a till's own terminal is recorded.
     *
     * @return array<string, mixed>
     */
    private function row(string $id, ClockEventInput $input, string $branchId, int $punchedAt, string $date, ?string $actorId, int $nowMs): array
    {
        return [
            'id' => $id,
            'employee_id' => $input->employeeId,
            'branch_id' => $branchId,
            'type' => $input->type->value,
            'punched_at' => WallClock::formatStorage($punchedAt),
            'business_date' => $date,
            'source' => $input->source->value,
            'terminal_id' => $input->terminalId,
            'time_source' => ($input->occurredAtMs === null ? TimeSource::Server : TimeSource::Device)->value,
            'is_manual' => false,
            'entered_by' => $actorId,
            'note' => null,
            'created_at' => WallClock::formatStorage($nowMs),
        ];
    }

    /**
     * Close a stale open session by the system: a clock-out at the session's
     * own clock-in instant, so it adds no worked minutes (AC-36). Returns the
     * business date of the session, whose day must be recomputed too.
     *
     * **The close's instant is {@see self::closeInstant()}**: the session's
     * clock-in instant, or the first whole millisecond after it that no
     * `clock_out` of the employee holds, voided rows included (AC-38). A
     * correction can void a system close and add nothing; the session is then
     * open and stale again and the voided row still holds the unique key
     * (employee, clock_out, instant), so the next close takes the next free
     * millisecond instead of refusing the employee a clock-in they are owed.
     *
     * @throws HrRefused duplicate_punch
     */
    private function closeStale(string $employeeId, Punch $session, object $sessionRow, int $nowMs): string
    {
        $at = $this->closeInstant($employeeId, $session);

        $date = $this->punches->dateOf($sessionRow);

        try {
            $this->punches->insert([
                'id' => strtoupper((string) Str::ulid()),
                'employee_id' => $employeeId,
                'branch_id' => $session->branchId,
                'type' => PunchType::ClockOut->value,
                'punched_at' => WallClock::formatStorage($at),
                'business_date' => $date,
                'source' => PunchSource::System->value,
                'terminal_id' => null,
                'time_source' => TimeSource::Server->value,
                'is_manual' => false,
                'entered_by' => null,
                'note' => self::SYSTEM_NOTE,
                'created_at' => WallClock::formatStorage($nowMs),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate();
        }

        return $date;
    }

    /**
     * Where the system close of a stale session is keyed (BUG-1, AC-36, AC-38,
     * D-13).
     *
     * **The rule**: scan the instants `S`, `S + 1 ms`, `S + 2 ms` ... from the
     * session's clock-in instant `S` and take the first at which the employee
     * holds no `clock_out` row, a voided row counting as held (the unique key
     * is (employee, type, instant), AC-38). With no voided close in the way
     * that is `S` itself, exactly as before.
     *
     * The answer is a pure function of what is stored: the same rows give the
     * same instant, nothing random and no clock is read, so a retry that finds
     * the same rows writes the same close and a clock-in replayed by its id
     * never gets here (it is answered from its own row, Ruling 7). The scan is
     * under the employee's exclusive row lock like every write, so no
     * concurrent write of that employee can take the instant between the read
     * and the insert; the unique key remains the backstop.
     *
     * **It invents no time (D-13)**: the offset is under one second, and worked
     * time is counted in whole seconds then whole minutes, so the session still
     * adds zero worked minutes, and the day is still flagged for review because
     * the close is a system one. It cannot move the close past the new
     * clock-in either: the session is stale only past `max_session_hours`, many
     * hours later than any offset the scan may reach. A session that would need
     * a thousand voided closes before it is closed again is refused as
     * `duplicate_punch`, as it was before this rule existed.
     *
     * @throws HrRefused duplicate_punch
     */
    private function closeInstant(string $employeeId, Punch $session): int
    {
        for ($offset = 0; $offset < AttendanceLimits::MILLIS_PER_SECOND; $offset++) {
            $at = $session->at + $offset;

            if ($this->punches->byKeyShared($employeeId, PunchType::ClockOut, $at) === null) {
                return $at;
            }
        }

        throw $this->duplicate();
    }

    /**
     * The answer to an id already stored: its original result when the payload is
     * identical, `replay_conflict` when it is not (AC-37, AC-38, D-39). The answer
     * is rebuilt from the stored row alone.
     *
     * @throws HrRefused replay_conflict
     */
    private function replayOf(object $stored, ClockEventInput $input): RecordClockEventResult
    {
        if (! $this->samePayload($stored, $input)) {
            throw HrRefused::because(HrRefusal::ReplayConflict, 'That id was already used for a different event.', 'id');
        }

        return new RecordClockEventResult(
            (string) $stored->id,
            (string) $stored->type,
            PunchType::from((string) $stored->type)->stateAfter()->value,
            $this->punches->dateOf($stored),
            WallClock::formatIso($this->punches->instantOf($stored)),
            (string) $stored->time_source,
            true,
        );
    }

    /**
     * Is a stored punch what this request describes? The employee, type and
     * source; the terminal (none for web and mobile); a supplied branch; a device
     * time supplied exactly when the stored time came from the device, and equal
     * to the millisecond. The actor and the server's time are not part of it. A
     * stored `manual` or `system` punch never matches: its source is not a caller's.
     */
    private function samePayload(object $stored, ClockEventInput $input): bool
    {
        if ((string) $stored->employee_id !== $input->employeeId
            || (string) $stored->type !== $input->type->value
            || (string) $stored->source !== $input->source->value
            || ($stored->terminal_id === null ? null : (string) $stored->terminal_id) !== $input->terminalId) {
            return false;
        }

        if ($input->branchId !== null && (string) $stored->branch_id !== $input->branchId) {
            return false;
        }

        if (($input->occurredAtMs !== null) !== ((string) $stored->time_source === TimeSource::Device->value)) {
            return false;
        }

        return $input->occurredAtMs === null || $input->occurredAtMs === $this->punches->instantOf($stored);
    }

    private function sequenceRefusal(SequenceDecision $decision): HrRefused
    {
        $reason = $decision->refusal ?? throw new LogicException('A refused decision names a reason.');

        $context = $decision->openSince === null ? [] : ['open_since' => WallClock::formatIso($decision->openSince)];

        $message = match ($reason) {
            HrRefusal::AlreadyClockedIn => 'The employee is already clocked in.',
            HrRefusal::NotClockedIn => 'The employee is not clocked in.',
            HrRefusal::AlreadyOnBreak => 'The employee is already on a break.',
            HrRefusal::NotOnBreak => 'The employee is not on a break.',
            HrRefusal::SessionStale => 'The open session is too old to continue; a correction is needed.',
            HrRefusal::BranchMismatch => 'The open session is at another branch.',
            default => 'The event does not fit the employee\'s punches at that time.',
        };

        return HrRefused::because($reason, $message, null, $context);
    }

    private function duplicate(): HrRefused
    {
        return HrRefused::because(HrRefusal::DuplicatePunch, 'The employee already has a punch of that type at that instant.', null);
    }
}
