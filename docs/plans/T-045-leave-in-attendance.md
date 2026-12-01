# Plan: T-045 Leave shown in attendance days (the on-leave status, the link from a day to its request, paid and unpaid quantities)

Spec: `docs/specs/T-045-leave-in-attendance.md` revision 1 (AC-1 to AC-54, the register of revised T-041 and T-044 criteria, the kinds K1 to K5 of AC-8). Decisions: `docs/decisions/T-045-leave-in-attendance.md` (D-1 to D-23, O-1). Models: `docs/plans/T-041-hr-attendance.md` (Ruling 4), `docs/plans/T-044-hr-leave.md` (Rulings 2, 4, 10, "Built as"), both reviews and QA reports, `docs/patterns.md`, `docs/database.md` §6.12. Backlog FP-508 (note FP-544). Branch `ai/T-045-leave-in-attendance`, worktree `.claude/worktrees/leave-attendance`. Gate directory `modules/host`.

Everything about shipped code below was read in this worktree at `c7f82d1` (the T-044 tip `502b0d2` plus the spec commits). Every engine-dependent claim is **NOT VERIFIED** (ENGINE_HOLD: nothing connects to MySQL or MariaDB; tests run on the SQLite stand-in; engine cases are written and held).

Shorthand: run from `modules/host`; `PHP` is `/e/xampp/php/php.exe`; `PEST` is `PHP vendor/bin/pest`; `COMPOSER` is `PHP /c/ProgramData/ComposerSetup/bin/composer.phar`. **New worktree: `modules/host/vendor` is missing until `COMPOSER install` runs (step 0).**

---

## 0. Findings and rulings

### 0.1 What the base contains (read, not yet executed)

| Claim | Evidence |
|---|---|
| Catalogue top 93 = `2026_11_30_004405_create_leave_balances_table`; `.env.example` `APP_REQUIRED_SCHEMA_VERSION=93` | `database/migrations-tenant/`, `.env.example:73` |
| A foreign key added to an **existing** table is refused unless the file declares `@phase contract` (T-008 AC-34); a column default is not refused; adding a column is not destructive | `packages/kernel/src/Schema/Support/SourceRules.php` `foreignKeysOnlyInContract`, `expandOnlyAdds`, `isDestructive` |
| House pattern for "new column plus key onto an existing table": an expand file adds the nullable column (and its index), a separate contract file adds the key after a data-clean count, retry-safe, no `down()` | `2026_11_10_003009_add_sale_id_to_loyalty_transactions_table.php` + `…003010_add_loyalty_sale_foreign_key.php`; `…002906` + `…002912` |
| `DayRecalculator::recalculate` reads the day `forUpdate`, punches `forDateShared`, resolves the shift, computes `DaySummary`, upserts, then `OvertimeReactor::react` (`forDayForUpdate`); it returns `Absent` when no punch row and no day row and no `forceRow` | `packages/hr/src/Attendance/Days/DayRecalculator.php:80-131` |
| Callers of `recalculate`: `DayRebuilder::rebuild` (with `forceRow` = owed absent), `RecordClockEventHandler:305`, `ApproveCorrectionHandler:203`; every collaborator is resolved by the container (no `new` anywhere in tests) | grep |
| Owed absent dates: `DayRebuilder::rosteredDates(employee, from, to, nowMs)` (assignment spans, cutoff UTC date minus `DayFinality::SETTLE_DAYS`) | `DayRebuilder.php:114` |
| `DaySummary` status: absent, half_day, late, present; `needs_review` = system close or stale open session, reason `missed_clock_out` | `Attendance/Rules/DaySummary.php` |
| Read flags: `DayReadSession::present` returns the stored columns, `needs_review` = stored or stale-now, `review_reason` **stored** | `Attendance/Days/DayReadSession.php:61` |
| Contract `AttendanceDay` 16 parameters, `STATUSES` four; `AttendanceTotals` requires exactly the `STATUSES` keys; `NoPayrollAttendance` | `packages/contracts/src/Hr/` |
| Leave decisions: lock {employee, actor} ↑ → type `anyByIdShared` → request `byIdForUpdate` → ledger kinds `Shared` → (approve) other requests plain → `AttendanceForLeave::lockedDates` (`Shared`) → ledger post → request update → audit | `Leave/Features/{ApproveLeave,CancelLeave,RevokeLeave}/*Handler.php` |
| `RequestDayRows::ofRequestUnlocked`, `approvedOfEmployeeInRangeUnlocked` exist; the index (`employee_id`, `leave_date`) serves an employee's dates; `leave_requests` has (`status`, `from_date`) | `Leave/Rows/RequestDayRows.php`, T-044 migrations |
| Leave source rules (`QaHrLeaveSourceRulesTest`): I1 lets leave import `Attendance\Days\AttendanceForLeave` and seven helpers; T1 bans attendance table names in leave; L1 requires the employee lock before any data call (`*Rows`, `LeaveLedger`, `AttendanceForLeave`) with helpers expanded | `modules/host/tests/Feature/QaHrLeaveSourceRulesTest.php:79-155` |
| Attendance source rules (`QaHrAttendanceSourceRulesTest`) have **no** rule about leave in either direction; deptrac has no layer inside HR | file header; `deptrac.yaml:205` |
| `OvertimeRows::forDayUnlocked`, `DayRows::forDateUnlocked` exist; `PunchRows` has no plain per-date read | `Attendance/Rows/*.php` |
| Retired vocabulary: the rename sweep reads every file; this plan names none of it | `QaVocabularyRenameSweepTest.php` |

### 0.2 Spec against code (flagged)

1. **AC-3 / D-15 say one expand file that also adds the foreign key.** The source rule refuses a key onto an existing table outside a contract file. Built: one expand file (version 94: the three columns and an index) and one contract file (version 95: the key). Q-1, blocks step 1.
2. **AC-37's read set** omits `leave_requests.half_day_period` (D-4 needs the side of a half day) and the existing overtime reaction's read and write of `overtime_records`. Q-5.
3. **AC-19** needs `missed_clock_out` for "a stale open session"; the stored reason is fixed at the last recalculation and the read shows the stored reason. A session that goes stale after that shows `needs_review` true with `worked_on_leave`. Q-6.
4. **AC-16 row "Q 0.5 with 480 and 12 late minutes is `late`"** holds for an afternoon half only: a morning half excuses lateness (D-4, AC-15) and gives `present`. Q-7.
5. **Spec Assumption "a soft-deleted employee's decisions are refused before the refresh"** holds for approval only. Cancellation and revocation read no standing (T-044 Ruling 7), so they refresh a soft-deleted employee's days. That is built, and tested (lesson 4). Q-10.
6. **AC-8's closed list** does not name three files that must change: the T-041 banned-column list (`leave_request_id` leaves it), the day list's pinned item, and the held engine cases. Q-2, Q-3, Q-4.

### 0.3 Rulings

**Ruling 1: the two doors.**
- **The refresh door (leave into attendance):** one new method on the existing door class, `Flexipos\Hr\Attendance\Days\AttendanceForLeave::refreshDays(string $employeeId, list<string> $dates, int $nowMs, string $actorId): LeaveDayRefresh`. Leave already imports this class (I1 unchanged), so `QaHrLeaveSourceRulesTest` needs no edit.
- **The leave read (attendance into leave):** one new leave-owned class, `Flexipos\Hr\Leave\Days\LeaveForAttendance`, with its value `Flexipos\Hr\Leave\Days\LeaveDayFact`. Its methods:
  - `factsOf(employeeId, from, to): array<date, list<LeaveDayFact>>`. This is a plain read through the new `RequestDayRows::approvedFactsOfEmployeeInRangeUnlocked`.
  - `employeesWithLeave(from, to): list<string>`. This is a plain read through the new `RequestRows::employeesWithApprovedInRangeUnlocked`.
- `LeaveDayFact` is a readonly value: `requestId`, `date`, `halves` (int, from `LeaveDays::fromStored()->halves`), `quantity` (four-decimal string), `isPaid`, `halfDayPeriod` (`morning`, `afternoon` or null).
- Attendance may import exactly these two leave classes, and only in three files: `Attendance/Days/DayRecalculator.php`, `Attendance/Days/DayRebuilder.php` and `Attendance/Payroll/DatabasePayrollAttendance.php`.
- Leave keeps calling attendance only through `AttendanceForLeave`.
- Both doors are pinned by the new source-rule file of step 12.
- No operation, route, contract file, permission, audit action, refusal or setting is added (AC-6, AC-7).

**Ruling 2: schema (Q-1).**

| Version | File | Phase | Content |
|---|---|---|---|
| 94 | `modules/host/database/migrations-tenant/2026_11_30_004501_add_leave_columns_to_attendance_days_table.php` | expand | `Schema::table('attendance_days')`: `IdentifierColumn::nullable($table, 'leave_request_id')`; `$table->decimal('leave_paid_quantity', 18, 4)->default(0)`; `$table->decimal('leave_unpaid_quantity', 18, 4)->default(0)`; `$table->index('leave_request_id')` |
| 95 | `…/2026_11_30_004502_add_attendance_day_leave_request_foreign_key.php` | contract | the `add_loyalty_sale_foreign_key` shape: count non-null `leave_request_id` values naming no `leave_requests.id`. If any exist, refuse with the table, the column and the number only, changing nothing. Skip if a key on exactly that column exists. `$blueprint->foreign('leave_request_id')->references('id')->on('leave_requests')` (RESTRICT, no action). No `down()` |

- **Defaults (D-15).** The source rules accept `->default(0)` on an added column; the precedent is `leave_types.annual_entitlement`. Existing rows therefore read `0` in both quantities and a null link with no data migration (AC-4). No "nullable read as zero" stand-in is needed.
- **The index** on `leave_request_id` is declared in the expand file. The contract key then uses it, so both engines list the same index (NOT VERIFIED on an engine). No query in this plan filters `attendance_days` by the link; the index exists for the key's RESTRICT check.
- **Quantities are (18,4)**, which `TenantDecimalPrecisionTest` already allows (that test is not edited).
- Committed migrations are never edited.
- The catalogue is republished **only** with `PHP artisan schema:publish --write-fixture`.
- `.env.example` `APP_REQUIRED_SCHEMA_VERSION` 93 → 95.
- Versions are this branch's. A branch that merges second regenerates them with the command.
- **Planner note:** applying contract step 95 needs every non-provisioning tenant at 93 or above (one behind 94). No tenant runs T-044 yet.

**Ruling 3: the day as a pure function (D-3, D-4, D-5, D-8, D-11).** New pure classes in `packages/hr/src/Attendance/Rules/`:

**`LeaveShare`** is a readonly value: `requestId`, `halves`, `isPaid`, `period` (`'morning'`, `'afternoon'` or null).

**`DayLeave`** is built by `DayLeave::of(list<LeaveShare>)`. `DayLeave::none()` is the same as `of([])`.
- `paidHalves` and `unpaidHalves` are integer sums.
- `totalHalves()` is their sum.
- `hasLeave()` is `totalHalves() > 0`.
- `isWholeDay()` is `totalHalves() >= 2`.
- `linkRequestId()` is the share with the most halves, the lowest `requestId` (`strcmp`) on a tie, and null without leave.
- `excusesLate()` is whole day, or any morning share.
- `excusesEarly()` is whole day, or any afternoon share.
- A share of one half with no period is a `LogicException` (fail closed; the product cannot store it).

**`LeaveQuantity`** works in exact integers and never uses floats:
- `ofHalves(int): string` gives `"1.5000"`.
- `unitsOf(mixed $stored): int` gives ten-thousandths. It accepts the engine's string, and the stand-in's int or float, which are exact for multiples of 0.0001 up to the scale. Anything else is a `LogicException`.
- `ofUnits(int): string`.

**`LeaveDayRules`** holds the two pure functions the task asks for:
- `status(DayStatus $fromPunches, DayLeave $leave, bool $hasEffectiveClockIn): DayStatus`. It returns `OnLeave` when `isWholeDay()`, `OnLeave` when `hasLeave()` and there is no effective clock-in, and otherwise `$fromPunches`.
- `reviewReason(bool $missedClockOut, DayLeave $leave, bool $hasEffectiveClockIn): ?ReviewReason`. It returns `MissedClockOut` when the T-041 condition holds, `WorkedOnLeave` when `isWholeDay()` and there is an effective clock-in, and otherwise null. `needs_review` is `reviewReason !== null`.

**`DayInput`** gains `public DayLeave $leave = new DayLeave([])` as its last parameter. Existing positional constructions in `AttendanceDaySummaryTest` stay valid.

`DaySummary::compute` changes in three places:
- It computes the late and early minutes as before, then sets late to 0 when `excusesLate()` and early to 0 when `excusesEarly()`.
- It takes the T-041 status from worked minutes and the **excused** late minutes, then `LeaveDayRules::status`.
- It takes the review reason from `LeaveDayRules::reviewReason`.
- Worked, break and overtime minutes and every threshold are untouched (D-6). `hasEffectiveClockIn` means any input punch of type clock-in (the input is the effective punches).

"Its own side" means morning ↔ the shift start (late) and afternoon ↔ the shift end (early), including on a shift that crosses midnight. **Leave is keyed by the day's business date** (the date its shift starts and its punches carry), never by the calendar date a punch falls on (lesson 1):
- Tuesday leave never excuses, flags or refreshes Monday's night session that ends on Tuesday.
- Monday leave does flag that session.

**Ruling 4: which rows exist, and the one deletion (D-7, D-10, D-19).** The basis of a date is:
- a punch row (voided ones included),
- `DayLeave::hasLeave()`, or
- an owed absent date.

The recalculation writes a row when it has a basis or when one already exists, so T-041's keeping of rows is unchanged (O-1). The owed-absent cutoff applies to absent rows only: a leave date gets a row whatever its date.

**The one deletion** happens only in `DayRecalculator::refreshForLeave` (below), and only when all of these hold:
1. A row exists and is unlocked (`is_locked` false).
2. The date has **no punch row**, voided ones included.
3. There is no approved leave (`! hasLeave()`).
4. The date is not owed absent (`DayRebuilder::rosteredDates` for that date at `nowMs`).
5. There is **no overtime record** for the employee and date (`OvertimeRows::forDayUnlocked`; the foreign key is the backstop).

When they hold it calls `DayRows::removeIfUnlocked($id)`: `delete … where id = ? and is_locked = false`, with a `LogicException` when no row was deleted. It returns `DayOutcome::Removed` (a new case). The clock event, the automatic close, the correction and the rebuild call `recalculate`, which never deletes. Nothing deletes a punch, void, correction, overtime or leave row.

**Ruling 5: reading leave inside attendance writes (D-11, D-17, AC-48).** Every read of leave inside attendance is `LeaveForAttendance::factsOf`, a plain read, taken after the employee lock, because every caller holds it:
- the clock event, the correction and the rebuild by T-041 Ruling 4;
- the decision by T-044 Ruling 4;
- the payroll lock's second phase after `lockEach`;
- the contract's read-only questions, which take no lock at all.

`DayRecalculator` has two public entries and one private writer:
- **`recalculate(...)`** keeps its signature and T-041's reads: the day `forUpdate`, punches `forDateShared`, and the reactor `forDayForUpdate`. It adds the leave read and passes `DayLeave` to `writeDay`.
- **`refreshForLeave(DayContext $context, string $employeeId, string $date, int $nowMs, ?string $actorId, bool $owedAbsent): DayOutcome`** is used only by the refresh door. It reads plainly, after the lock:
  - `DayRows::lockStateOfDateUnlocked(employee, date)`, which selects **only** `id` and `is_locked`;
  - `PunchRows::forDateUnlocked(employee, date)` (new; the same statement as `forDateShared` without the lock);
  - `factsOf(employee, date, date)`;
  - `OvertimeRows::forDayUnlocked` for condition 5.

  A locked row returns `Locked` before anything else is read. Otherwise it removes the row (Ruling 4) or calls `writeDay`.
- **`writeDay(...)`** (private) resolves the shift (plain, as T-041), works out the branch, the settings and the zone, computes `DaySummary`, and inserts the row or updates it by id. It writes the three leave columns from `DayLeave`:
  - `leave_request_id` = `linkRequestId()`;
  - the quantities = `LeaveQuantity::ofHalves(paidHalves)` and `LeaveQuantity::ofHalves(unpaidHalves)`.

  It then calls `OvertimeReactor::react(..., bool $plainRead)`. The new last parameter defaults to `false` (T-041 behaviour). When `true` it reads `forDayUnlocked` instead of `forDayForUpdate`, and `refreshForLeave` passes `true`.

Why plain reads in the refresh path when T-041 Ruling 4 said "locking reads inside a write transaction":
- Every writer of the employee's days, punches and overtime holds the employee row first, so a locking read adds no guard.
- A locking read of a key that may be absent takes a gap lock on InnoDB. The refresh can create up to 366 rows, mostly on dates beyond the employee's last row, which is the T-044 W-1 deadlock shape (lesson 2, T-044 D-57).

The T-041 paths keep their locking reads: changing them would edit T-041 lock-probe tests. Follow-up for `lead` to make them plain too.

**The branch of a day with no punch** is the T-041 rule with **no caller fallback** in either path (the assignment's branch, else the shift's), so a refresh equals a rebuild (AC-36). The request's branch is never used (Q-11).

**Ruling 6: the refresh door (D-9, D-20, AC-25 to AC-30, AC-53).**

`AttendanceForLeave::refreshDays($employeeId, $dates, $nowMs, $actorId)`:
1. It raises a `LogicException` when no transaction is open (`TenantConnection->get()->transactionLevel() === 0`), when `$dates` is empty, or when there are more than `AttendanceLimits::RANGE_DAYS_MAX` (366) dates.
2. It sorts the distinct dates ascending and works out `owed = DayRebuilder::rosteredDates($employeeId, first, last, $nowMs)`, a plain read of the assignments.
3. It opens `context = DayRecalculator::context()`.
4. For each date it calls `refreshForLeave(context, employee, date, nowMs, actor, in_array(date, owed))`.
5. It returns `LeaveDayRefresh(written, removed, untouched, lockedDates)`, a new readonly value in `Attendance/Days`.

It has no permission check of its own (AC-49). A locked date is skipped and reported, never written (AC-29). Any exception, such as an unreadable branch zone or a forced failure, propagates and the caller's transaction rolls back (fail closed, no fallback zone). `LogicException` is not a concurrency error, so the one retry does not fire.

**In the three decisions** (`ApproveLeaveHandler`, `CancelLeaveHandler` when the stored status was approved, `RevokeLeaveHandler`), a private helper `refreshDays(object $row, string $actorId, int $nowMs)` is called **after `RequestRows::update` (the status change) and before `AuditTrail::record`**. It works in two steps:
1. `$dates = array_column(RequestDayRows::ofRequestUnlocked($id), 'date')` (the request's counted dates, a plain read after the lock).
2. `$refresh = AttendanceForLeave::refreshDays($employee, $dates, $nowMs, $actorId)`. A non-empty `$refresh->locked` is a `LogicException`: it cannot happen, because `day_locked` was judged over the whole range under the same employee lock.

The leave read sees the new request status because the update comes first. A forced audit failure (`HrFailingAudit`) is "a failure after the day rows were written" (AC-30). The decision's audit row is unchanged (AC-50). Rejection, pending cancellation and submission never call the door (AC-28). The check order and the place of `day_locked` are unchanged (AC-49).

**Ruling 7: the lock order of a decision, and why no cycle (lesson 3, D-17, AC-47, AC-48).** All of this is NOT VERIFIED on an engine.

| Writer | Sequence (new steps in bold) |
|---|---|
| Approve | discovery read (plain) → `employees` {E, A} ↑ X → leave type S → request X → its ledger kinds S → other active requests (plain) → `attendance_days` in range S (locked check) → balance X, ledger inserts, balance rewrite → request update → **counted dates (plain) → per date ascending: day id and lock flag (plain), punches (plain), leave facts (plain), assignments and shift (plain), settings and zone (plain, contracts) → day insert / update / delete (record X) → overtime (plain read) → overtime insert / update (record X), reaction audit** → decision audit insert |
| Cancel approved, revoke | the same, with `restore` in place of take and release |
| Reject, cancel pending | unchanged; no refresh |
| Clock event, correction approval, rebuild, payroll lock | unchanged (T-041 Ruling 4); each adds **one plain leave read per recalculated date, after its employee lock** |

1. **One employee.** Every writer of E's leave rows and every writer of E's attendance rows holds E's `employees` row exclusively first. A decision and a clock event, correction or rebuild for E are therefore serialised at that row: the second waits before it holds anything of E's. The refresh takes day, punch and overtime record locks only after E (AC-48).
2. **Employee rows among themselves.** Decisions take {E, A}, corrections {subject, requester, approver}, the payroll lock its whole set; all go through `EmployeeLocks` in ascending id order, so there is no cycle on `employees`. Suppose an approval and a payroll lock over the same dates. Whichever commits first wins: either the approval then sees `day_locked`, or the lock's own rebuild then sees the approved leave.
3. **Leave type.** A decision reads the type S before the request (T-044 D-58). Type writers lock the type and then count requests and never take an employee or an attendance row. The refresh touches no leave type lock (it reads `is_paid` in a plain join). So there is no cycle.
4. **Shift and assignment writers.** The refresh reads them plainly and never waits on them. Assignment writers hold E first.
5. **Residual: gap locks across neighbouring employees.** This is the T-041 W-4 and FP-527 class. A decision's existing `lockedDatesInRangeShared` takes shared next-key locks over E's range, and T-041 paths take `forUpdate` on absent day keys. Two transactions for employees adjacent in id order can each hold a gap the other inserts into, and InnoDB then rolls one back; leave and attendance retry once (`TRANSACTION_ATTEMPTS` 2). The refresh adds no gap lock of its own (plain reads), only inserts. A held engine case races two approvals for adjacent employees.

**Ruling 8: rebuild, readiness, lock (D-13, D-14, AC-34, AC-35, AC-45, AC-46).**
- **The rebuild.** `DayRebuilder::employeesIn` adds `LeaveForAttendance::employeesWithLeave(from, to)`: employees with an approved request overlapping the range. This is a superset that is harmless (Q-12). `rebuild` adds `array_keys(factsOf(employee, from, to))` to its dates, as a plain read after the employee lock.
- `forceRow` stays the owed set, because leave makes its own basis inside the recalculation. Locked rows are skipped and counted as before.
- Rows written before this task are corrected by the rebuild alone (no data migration). A locked row stays as it was until unlock, rebuild and lock.
- **Readiness.**
  - The review count already reads the stored flag, so `worked_on_leave` days block readiness.
  - The missing count becomes `count(array_diff(union(rosteredDates, keys(factsOf(id, from, to))), existing dates))`.
  - Pending leave is not read.
- **Lock.** `markLocked` already stamps every row in range, `on_leave` rows and rows with no shift included. Nothing changes.

**Ruling 9: the contract (D-12, AC-38 to AC-43).**
- **`AttendanceDay`.**
  - `STATUSES` becomes `['present', 'late', 'half_day', 'absent', 'on_leave']`, the same order as `DayStatus`.
  - After `final` it gains `public ?string $leaveRequestId = null`, `public string $leavePaidQuantity = '0.0000'` and `public string $leaveUnpaidQuantity = '0.0000'`. Defaults keep a consumer's positional construction compiling (Q-8).
  - The constructor refuses:
    - a quantity not matching `/\A(?:0|[1-9]\d*)\.\d{4}\z/`;
    - an empty link;
    - a link with both quantities `"0.0000"`;
    - leave without a link;
    - `on_leave` without a link.
- **`AttendanceTotals`.** It needs exactly the five keys. After `unsettledDays` it gains `public string $leavePaidQuantity = '0.0000'` and `public string $leaveUnpaidQuantity = '0.0000'`, under the same regex. `none()` gives five zero keys and both `"0.0000"`.
- **`NoPayrollAttendance`** is unchanged in code: it answers through `none()` and `[]`.
- **`DatabasePayrollAttendance`.**
  - `days()` passes `$row->leave_request_id` and `LeaveQuantity::ofUnits(LeaveQuantity::unitsOf(...))` of both columns.
  - `totals()` sums the units over the days and formats them.
  - Readiness follows Ruling 8.
- **`PayrollLeave` and its files are untouched** (AC-42).

**Ruling 10: the reads (AC-44).** `DayReadSession::present` appends `leave_request_id`, `leave_paid_quantity` and `leave_unpaid_quantity` (four-decimal strings through `LeaveQuantity`) after `final`. The status filter already validates through `DayStatus`, and the `needs_review` filter already reads the effective flag.

---

## Approach summary

1. One expand migration adds the link and two `DECIMAL(18,4)` quantities, default 0, to `attendance_days`. One contract migration adds the key onto `leave_requests`. The catalogue goes to 95, published by the command.
2. Pure rules (`DayLeave`, `LeaveDayRules`, `LeaveQuantity`) turn a date's approved leave shares into its status, its excused side, its review reason, its link and its paid and unpaid quantities. Punches, thresholds and overtime are untouched.
3. Attendance reads approved leave through one leave-owned plain read, `LeaveForAttendance`, inside every recalculation, after the employee lock. So a day is a pure function of its punches, shift, settings and approved leave days.
4. Leave refreshes days through one new method on its existing door, `AttendanceForLeave::refreshDays`. It is called by approval, approved cancellation and revocation, inside their transaction, after the status change and before the audit row. It reads plainly, writes only unlocked rows, deletes a row only under the five conditions of D-10, and fails the decision closed.
5. The rebuild walks leave employees and leave dates. Readiness counts leave dates without a row as missing, and `worked_on_leave` blocks it through the stored flag.
6. The payroll attendance contract widens additively from 16 to 19 fields, five statuses and two totals. The leave contract is untouched, and a sweep proves the two agree date by date.
7. One new host source-rule file pins both doors. The predicted-red table names every existing test file to edit, by kind.

## Alternatives rejected

- **The key in the expand file:** refused by the T-008 source rule; the T-029 and T-030 precedent is a separate contract file.
- **No database key (link checked by the application):** AC-2 asks for a foreign-key refusal.
- **Nullable quantity columns read as zero:** the source rules accept a default, and a default keeps `AttendanceSeed::day` and every existing fixture valid unedited.
- **A link table for two half-day requests:** D-8. The quantities are the facts and the link is a pointer.
- **Attendance reading `leave_request_days` through its own gateway:** this would be a second owner of a leave table and breaks T-044 P1/T1. The leave-owned read keeps each table in its own gateway.
- **A new door class for the refresh:** leave would import a second attendance class and `QaHrLeaveSourceRulesTest` I1 would need an edit outside the AC-8 kinds.
- **Recomputing the day in the decision handler:** this would be a second implementation of the day.
- **Making every T-041 recalculation use plain reads now:** this would edit T-041 lock-probe tests. Follow-up instead.
- **A status per paid flag:** D-2.
- **A data migration for existing rows:** D-14. The rebuild is the single implementation.
- **Passing the request's branch as the fallback for a no-punch day:** the rebuild would compute a different branch, and AC-36 would fail.

## Files to change / create

`dev` writes every file except the `docs/` files (`architect`, step 14). `Qa*` files are `qa`-accountable.

### `packages/contracts/src/Hr/` (edit, additive)
`AttendanceDay.php`, `AttendanceTotals.php`. `NoPayrollAttendance.php` changes its docblock only (five keys).

### `packages/hr/src`
| Path | Change |
|---|---|
| `Attendance/Support/DayStatus.php` | `case OnLeave = 'on_leave'` (last) |
| `Attendance/Support/ReviewReason.php` | `case WorkedOnLeave = 'worked_on_leave'` |
| `Attendance/Rules/{LeaveShare,DayLeave,LeaveQuantity,LeaveDayRules}.php` | new, pure (Ruling 3) |
| `Attendance/Rules/DayInput.php`, `DaySummary.php` | `leave` input; excusing, status and review (Ruling 3) |
| `Attendance/Days/DayOutcome.php` | `case Removed = 'removed'` |
| `Attendance/Days/DayRecalculator.php` | leave read; `refreshForLeave`; private `writeDay`; three columns (Rulings 4, 5) |
| `Attendance/Days/OvertimeReactor.php` | `react(..., bool $plainRead = false)` |
| `Attendance/Days/DayRebuilder.php` | leave employees and dates (Ruling 8) |
| `Attendance/Days/AttendanceForLeave.php` | `+ refreshDays`; docblock (Ruling 6) |
| `Attendance/Days/LeaveDayRefresh.php` | new readonly result |
| `Attendance/Days/DayReadSession.php` | three fields (Ruling 10) |
| `Attendance/Rows/DayRows.php` | `+ lockStateOfDateUnlocked`, `+ removeIfUnlocked` |
| `Attendance/Rows/PunchRows.php` | `+ forDateUnlocked` |
| `Attendance/Payroll/DatabasePayrollAttendance.php` | fields, totals, readiness (Rulings 8, 9) |
| `Leave/Days/{LeaveForAttendance,LeaveDayFact}.php` | new (Ruling 1) |
| `Leave/Rows/RequestDayRows.php` | `+ approvedFactsOfEmployeeInRangeUnlocked` |
| `Leave/Rows/RequestRows.php` | `+ employeesWithApprovedInRangeUnlocked` |
| `Leave/Features/{ApproveLeave,CancelLeave,RevokeLeave}/*Handler.php` | `RequestDayRows` collaborator; `refreshDays` helper (Ruling 6) |

### `modules/host`
| Path | Change |
|---|---|
| `database/migrations-tenant/2026_11_30_004501_…`, `2026_11_30_004502_…` | Ruling 2 |
| `database/catalogue/tenant_schema_versions.json` | republished by `PHP artisan schema:publish --write-fixture` only |
| `.env.example` | `APP_REQUIRED_SCHEMA_VERSION` 93 → 95 |
| `tests/Feature/QaHrLeaveAttendanceDoorsTest.php` | new (step 12) |
| `tests/Engine/HrLeaveEngineTest.php` | held cases appended (step 13, Q-4) |
| the predicted-red files | section "Predicted red" |

No change to `composer.json`, `composer.lock`, `deptrac.yaml`, `phpstan.neon.dist`, `bootstrap/providers.php`, `config/hr.php` or any provider binding (every new class is concrete and autowired). No package other than `hr` and `contracts` changes (AC-6).

## Data / API changes

- **Schema:** Ruling 2 (versions 94 expand, 95 contract). The tenant gets no new table, so `tenantTreeTables()` stays at 85. The foreign-key inventory gains one: `attendance_days.leave_request_id -> leave_requests.id`. No master change.
- **Value sets:** `DayStatus` five, `ReviewReason` two, `AttendanceDay::STATUSES` five. No permission, audit action, refusal or setting is added (counts stay 26, 48, 51, 9).
- **Contract:** Ruling 9.
- **No route, command, job, event, cache or config.** No new dependency.

## The worked examples (pure; turn every row into a dataset)

**Setup.**
- Shift S1: 09:00 to 17:00 Asia/Colombo, grace 10, half 240, full 480, overtime after 480, no break.
- N1 is a night shift: 22:00 to 06:00, grace 5, crosses midnight.
- "M" is a morning half (0.5), "A" an afternoon half, "W" a whole day (1.0).
- R1 sorts below R2. Times are local.

**Columns.** Worked / late / early / OT are minutes. Link / paid / unpaid are the three new columns. "T-041" means the unchanged figure.

**Where each row is tested.**
- `AttendanceLeaveStatusTableTest` runs the rows through `DaySummary::compute`.
- `AttendanceLeaveRecalculatorTest` runs rows 1 to 5, 9, 13, 15, 17, 20 and 24 end to end, stored.

| # | Leave of the date | Punches | Worked | Late | Early | Status | Review (reason) | Link | Paid / unpaid | OT | Proves |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | W paid R1 | none | 0 | 0 | 0 | on_leave | no | R1 | 1.0000 / 0.0000 | 0 | AC-11 |
| 2 | W unpaid R1 | none | 0 | 0 | 0 | on_leave | no | R1 | 0.0000 / 1.0000 | 0 | AC-12 |
| 3 | W paid R1 | 09:00–17:00 | 480 | 0 | 0 | on_leave | yes (worked_on_leave) | R1 | 1.0000 / 0.0000 | 0 | AC-17 |
| 4 | W paid R1 | 09:00–17:00, both voided | 0 | 0 | 0 | on_leave | no | R1 | 1.0000 / 0.0000 | 0 | AC-17, AC-18 |
| 5 | M paid R1 | none | 0 | 0 | 0 | on_leave | no | R1 | 0.5000 / 0.0000 | 0 | AC-13 |
| 6 | M paid R1 | 13:00–17:00 | 240 | 0 (240 without leave) | 0 | half_day | no | R1 | 0.5000 / 0.0000 | 0 | AC-14, AC-15 |
| 7 | M paid R1 | 13:00–16:30 | 210 | 0 | 30 | absent | no | R1 | 0.5000 / 0.0000 | 0 | AC-15, AC-16 |
| 8 | A paid R1 | 09:00–13:00 | 240 | 0 | 0 (240 without leave) | half_day | no | R1 | 0.5000 / 0.0000 | 0 | AC-15 |
| 9 | A paid R1 | 09:30–13:00 | 210 | 30 | 0 | absent | no | R1 | 0.5000 / 0.0000 | 0 | AC-15 |
| 10 | A paid R1 | 09:00–10:40 | 100 | 0 | 0 | absent | no | R1 | 0.5000 / 0.0000 | 0 | AC-16 |
| 11 | A paid R1 | 09:00–17:00 | 480 | 0 | 0 | present | no | R1 | 0.5000 / 0.0000 | 0 | AC-16 |
| 12 | A paid R1 | 09:12–17:12 | 480 | 12 | 0 | late | no | R1 | 0.5000 / 0.0000 | 0 | AC-16 (Q-7) |
| 13 | M paid R1 | 09:12–17:12 | 480 | 0 | 0 | present | no | R1 | 0.5000 / 0.0000 | 0 | AC-15 (Q-7) |
| 14 | M paid R1 + A unpaid R2 | none | 0 | 0 | 0 | on_leave | no | R1 (tie, lower id) | 0.5000 / 0.5000 | 0 | AC-12, AC-22 |
| 15 | M paid R2 + A unpaid R1 | none | 0 | 0 | 0 | on_leave | no | R1 (tie, lower id, not period or creation order) | 0.5000 / 0.5000 | 0 | AC-22 |
| 16 | M paid R1 + A paid R2 | 09:00–17:00 | 480 | 0 | 0 | on_leave | yes (worked_on_leave): two halves are a whole day | R1 | 1.0000 / 0.0000 | 0 | AC-16 Terms |
| 17 | W calendar-day type, unrostered Saturday 2026-12-12 | none | 0 | 0 | 0 | on_leave, `shift_id` null | no | R1 | 1.0000 / 0.0000 | 0 | AC-21 |
| 18 | W calendar-day type, unrostered Saturday | 10:00–15:00 | 300 | 0 | 0 | on_leave | yes (worked_on_leave) | R1 | 1.0000 / 0.0000 | T-041 default threshold | AC-17, AC-21 |
| 19 | fixture W R2 (1.0) + M R1 (0.5) on one date | none | 0 | 0 | 0 | on_leave | no | R2 (larger quantity beats lower id) | 1.5000 / 0.0000 (sum, no cap) | 0 | AC-22, Assumption |
| 20 | Monday W (N1 worker); Monday 22:00 to Tuesday 06:00 carries Monday | Monday's session | 480 − 30 break = T-041 | 0 | 0 | Monday on_leave, flagged | yes (worked_on_leave) | R1 | 1.0000 / 0.0000 | T-041 | lesson 1 |
| 21 | Tuesday W only (N1 worker), Monday's session as row 20 | Monday's session (Tuesday has none) | Monday: T-041 figures, no leave; Tuesday: 0 | | | Monday T-041; Tuesday on_leave | Monday no; Tuesday no | Monday null; Tuesday R1 | Monday 0 / 0; Tuesday 1.0000 / 0.0000 | T-041 | lesson 1, AC-27 |
| 22 | W R1 | clock-in 09:00, no clock-out, recalculated at in + 16 h + 1 min (stale) | 0 (an open session counts nothing) | 0 | 0 | on_leave | yes (missed_clock_out) | R1 | 1.0000 / 0.0000 | 0 | AC-19 |
| 23 | W R1 | clock-in 09:00, open, not stale at recalculation | 0 | 0 | 0 | on_leave | yes (worked_on_leave) | R1 | 1.0000 / 0.0000 | 0 | AC-17, Q-6 |
| 24 | W R1 | 09:00 in, system clock-out at 09:00 (unvoided) → then correction voids it and adds 17:00 | 0 → 480 | 0 | 0 | on_leave | missed_clock_out → worked_on_leave | R1 | 1.0000 / 0.0000 | 0 | AC-19 |
| 25 | W R1 | 09:00–19:00 | 600 | 0 | 0 | on_leave | yes (worked_on_leave) | R1 | 1.0000 / 0.0000 | 120 | AC-20 |
| 26 | A R1 | 09:00–19:00 | 600 | 0 | 0 | present | no | R1 | 0.5000 / 0.0000 | 120 | AC-20 |
| 27 | none | 09:00–19:00 | 600 | 0 | 0 | present | no | null | 0.0000 / 0.0000 | 120 | AC-20, AC-23 |
| 28 | A R1 | 09:00–14:00 | 300 | 0 | 0 | half_day | no | R1 | 0.5000 / 0.0000 | 0 | AC-20 |
| 29 | none (pending, rejected or cancelled request over the date) | each T-041 case | T-041 | T-041 | T-041 | T-041 | T-041 | null | 0.0000 / 0.0000 | T-041 | AC-10, AC-23 |

Pure unit rows for `LeaveDayRules` cover every branch:
- status: whole, half with and without clock-in, none;
- review: missed alone, missed with whole, whole with clock-in, whole without clock-in, half with clock-in;
- `DayLeave`: the link tie and the larger-quantity case, and the excused sides;
- the `LogicException` for a half with no period;
- `LeaveQuantity`: `ofHalves(0)`, `(1)`, `(3)`; `unitsOf("1.0000")`, `(1)`, `(0.5)`, `("0.5")`; refuses `"abc"`, `"1e1"`, `true`, `-0.5`.

## Implementation steps

Rules carried from T-041 and T-044, which apply to every step:
- Red first by fixture or omission, or by a recorded mutation (red-then-green counts in `dev`'s hand-back).
- Unique test basenames: every new one is prefixed `AttendanceLeave`, `LeaveForAttendance`, `LeaveDay`, `LeaveAttendance` or `QaHrLeaveAttendance`, and none exists today (checked).
- **No test spawns a child process.** If one ever must, register it in `toolchainGroupFiles()` in `modules/host/tests/Helpers.php` in the same commit.
- No negated multi-needle `toContain` / `toHaveKey` / `toHaveProperty` / `toThrow`: one needle per negated assertion (`QaAssertionShapeGuardTest`).
- No source file under `packages/hr/src` may contain the word that B5 of `QaHrSourceRulesTest` bans, or a start-anchored regex not ending `\z` (B6).
- Within a chunk `dev` runs the targeted Pest files plus `COMPOSER lint`, `COMPOSER stan` and `COMPOSER deptrac`. `lead` schedules `COMPOSER check` at the end of chunks C and F at least. `composer test:fast` is never the gate.
- After any step that edits a predicted-red file, compare the red list with "Predicted red" and **stop and report to `architect` on anything else**.

### Chunk A: schema, value sets, contract (steps 0 to 2)

- [x] **Step 0: verify the base. STOP on any difference.**
  - Run `COMPOSER install` in `modules/host`.
  - Measure: the tree top 93 (`004405`); `.env.example` 93; `tenantTreeTables()` 85; `HrRefusal` 51; HR permissions 26; audit actions 48; settings 9.
  - Check the literal of every predicted-red row at the line named.
  - Check that no other branch has landed tenant migrations on this base.
  - Record the baseline of the targeted lists below (pass counts, seconds).
  - Get `ba`'s rulings on **Q-1 and Q-2 before step 1**, and on Q-3 to Q-12 before the step each names. *(No AC.)*
- [x] **Step 1: the two migrations, republish, schema listings.**
  - Write the two files of Ruling 2. Run `PHP artisan schema:publish --write-fixture`. Change `.env.example` 93 → 95.
  - New `packages/hr/tests/Attendance/Schema/AttendanceLeaveColumnsSchemaTest.php`:
    - AC-1: exact sorted column and nullable lists of `attendance_days`. Every other existing table named in AC-1 has its pre-task columns. Control: a scratch schema with one extra and one missing column fails the listing.
    - AC-2: with foreign keys on, an unknown `leave_request_id` is refused and a real one accepted; deleting a request a day names is refused; `pragma table_info` gives decimal (18,4) for both quantities; the link is built by `IdentifierColumn` (source).
    - AC-4: the prior tree (every file but `0045*`) in a scratch directory. Seed employees, a shift, an assignment, punches, three day rows (one `absent` over a fixture approved request, one locked, one with an overtime record), requests and ledger entries. Row counts and a SHA-256 of every pre-existing column of every table are equal before and after the full tree. Every old day row reads a null link and `0` quantities. A second run applies nothing.
    - AC-5 schema half: no `tenant_id`, `holiday_id`, `leave_type_id`, `leave_type_code`, reason or note column, and no such token in the two files' code.
  - New `packages/hr/tests/Attendance/Schema/AttendanceLeaveMigrationCatalogueTest.php` (AC-3):
    - rows 94 `expand` and 95 `contract`, neither destructive nor offline;
    - `SourceRules::inspect()` reports nothing for either file, with no exemption;
    - the fixture equals the tree;
    - every earlier checksum is unchanged;
    - `APP_REQUIRED_SCHEMA_VERSION` equals 95.
  - Widen predicted-red rows 2 to 7 and 13. In row 15, edit only the columns assertion of the third case (finished in step 2).
  - **Stand-in risk (measure first):** adding the key rebuilds `attendance_days` on SQLite while `overtime_records` references it. If the AC-4 case with an overtime row fails on the stand-in, **stop and report** (do not edit a committed file, do not drop the key).
  - Test: `PEST ../../packages/hr/tests/Attendance/Schema ../../packages/hr/tests/Leave/Schema ../../packages/hr/tests/Schema tests/Feature/MigrationTreeDisciplineTest.php tests/Feature/IdempotencyKeysSchemaTest.php tests/Feature/TenantBaselineBuildsTest.php tests/Feature/QaAccessCloseOutSweepsTest.php tests/Feature/QaAccessSchemaShapeTest.php tests/Feature/SchemaCataloguePublishTest.php tests/Feature/TenantDecimalPrecisionTest.php tests/Feature/MigrationSourceRulesTest.php tests/Feature/QaSchemaSignatureInstrumentTest.php`
  - *(AC-1 stand-in, AC-2, AC-3, AC-4, AC-5 schema half.)*
- [x] **Step 2: value sets and the contract** (Ruling 9; `DayStatus`, `ReviewReason`, `AttendanceDay`, `AttendanceTotals`, `NoPayrollAttendance` docblock).
  - `DatabasePayrollAttendance` compiles unchanged: defaults, and `array_fill_keys(STATUSES)` gives five keys.
  - New `packages/hr/tests/Contracts/AttendanceLeaveContractTest.php`:
    - AC-38: the 19 names in order, by reflection and by source text, with mutations: a scratch twentieth field reported, a scratch removed field reported, and a field named `leaveTypeCode` / `leaveReason` refused by name.
    - AC-39: `"1"`, `"1.5"`, `"1.50000"`, `"-0.5000"`, `"01.0000"` refused; a link with zeros refused; leave with no link refused; `on_leave` with no link refused; a sixth status refused.
    - AC-40 value half: totals with five keys and the two strings, a missing `on_leave` key refused.
    - AC-43: `NoPayrollAttendance` answers `[]`, five zero keys, `"0.0000"` twice, ready, no-op lock and unlock.
  - Widen predicted-red rows 1 and 9 to 12. Finish row 15's third case.
  - Test: `PEST ../../packages/hr/tests/Contracts ../../packages/hr/tests/Attendance/Payroll ../../packages/hr/tests/Attendance/Support/AttendanceValueSetsTest.php ../../packages/hr/tests/Leave/Features/LeaveAttendanceInteractionTest.php ../../packages/hr/tests/Leave/Payroll tests/Feature/QaHrAttendanceSourceRulesTest.php`
  - *(AC-38, AC-39 constructor half, AC-40 value half, AC-42, AC-43.)* **End of chunk A: lint, stan, deptrac and the step 1 and 2 targets green.**

### Chunk B: the pure core (steps 3, 4)

- [x] **Step 3: `LeaveShare`, `DayLeave`, `LeaveQuantity`, `LeaveDayRules`.**
  - New `packages/hr/tests/Attendance/Rules/AttendanceDayLeaveTest.php`: the pure unit rows above.
  - **Mutation M1:** the tie broken by the higher id (rows 14 and 15 go red).
  - Test: `PEST ../../packages/hr/tests/Attendance/Rules`
  - *(AC-12, AC-16 logic, AC-17 logic, AC-22 logic, D-8.)*
- [x] **Step 4: `DayInput`, `DaySummary`.**
  - New `packages/hr/tests/Attendance/Rules/AttendanceLeaveStatusTableTest.php`: rows 1 to 29 as a dataset through `DaySummary::compute`. Each row also runs with **no leave** and asserts the T-041 figures (the "without leave" numbers in the table). Worked, break and overtime are asserted equal with and without leave.
  - **Mutation M2:** excuse lateness on an afternoon half (row 12 goes red).
  - **Mutation M3:** subtract the leave halves times 240 from the overtime threshold (rows 25 and 26 go red).
  - `AttendanceDaySummaryTest` must stay green unedited (AC-23).
  - Test: `PEST ../../packages/hr/tests/Attendance/Rules`
  - *(AC-13 to AC-17, AC-19 logic, AC-20 logic, AC-23 logic.)* **End of chunk B: lint, stan, deptrac, `packages/hr/tests/Attendance` green.**

### Chunk C: reading leave, the recalculator, the rebuild (steps 5 to 7)

- [x] **Step 5: the leave read** (`LeaveDayFact`, `LeaveForAttendance`, `RequestDayRows::approvedFactsOfEmployeeInRangeUnlocked`, `RequestRows::employeesWithApprovedInRangeUnlocked`).
  - New `packages/hr/tests/Leave/Days/LeaveForAttendanceTest.php`:
    - only approved requests count; pending, rejected and cancelled give nothing, one at a time;
    - halves from `"0.5000"`, `"1.0000"` and the stand-in's numbers;
    - the period and paid flag carried;
    - date then request-id order;
    - the request of a **deactivated type** and of a **soft-deleted employee** still read (lesson 4);
    - `employeesWithLeave` returns an employee whose approved request overlaps the range and not one whose request is pending.
  - Lock probe (`AttendanceLockProbe`): every statement unmarked (no `for update`, no `lock in share mode`).
  - Tenants A and B with the same ids answer their own (AC-5).
  - Test: `PEST ../../packages/hr/tests/Leave/Days ../../packages/hr/tests/Leave/Rows tests/Feature/QaHrLeaveSourceRulesTest.php tests/Feature/QaHrSourceRulesTest.php`
  - *(AC-10 read half, AC-37 read half, AC-5 read half.)*
- [x] **Step 6: the recalculator** (`DayRecalculator` both entries and `writeDay`, `DayOutcome::Removed`, `OvertimeReactor` plain mode, `DayRows::lockStateOfDateUnlocked`, `DayRows::removeIfUnlocked`, `PunchRows::forDateUnlocked`).
  - New `packages/hr/tests/Attendance/Days/AttendanceLeaveRecalculatorTest.php`:
    - fixture leave (`LeaveSeed::type`, `request` with status approved, `requestDay`) under S1 and the Colombo branch;
    - stored rows 1 to 5, 9, 13, 15, 17, 20 and 24 of the table through `recalculate` (forced row) and through `refreshForLeave`, asserted equal column by column;
    - AC-24: an `on_leave` row on a future date exists, and moving the clock one day across the boundary flips `final` only;
    - AC-29 door half: a locked row is untouched by `refreshForLeave` (snapshot equal), the outcome is `Locked`, and the overtime count is unchanged;
    - the refresh reads are unmarked; the T-041 path keeps its marks (lock probe);
    - the refresh's day statement selects `id` and `is_locked` only (AC-37 column half).
  - New `packages/hr/tests/Attendance/Days/AttendanceLeaveRemovalTest.php` (AC-33):
    - each of the five conditions broken alone keeps the row: a locked row, a voided punch, remaining leave, a rostered date on or before the cutoff, a fixture overtime record;
    - all five holding removes it (`Removed`);
    - `recalculate` over the same basis-less row never removes it (O-1 unchanged).
  - `AttendanceDayRecalculatorTest`, `AttendanceOvertimeReactorTest`, the clock-event, correction and rebuild suites must stay green unedited (AC-23).
  - Test: `PEST ../../packages/hr/tests/Attendance/Days ../../packages/hr/tests/Attendance/Features/RecordClockEvent ../../packages/hr/tests/Attendance/Features/ApproveCorrection ../../packages/hr/tests/Attendance/Features/RebuildAttendanceDays tests/Feature/QaHrAttendanceSourceRulesTest.php tests/Feature/QaHrSourceRulesTest.php`
  - *(AC-10 to AC-24 stored, AC-29 door, AC-33.)*
- [x] **Step 7: the rebuild, and the T-044 interaction test inverted (K4).**
  - New `packages/hr/tests/Attendance/Days/AttendanceLeaveRebuildTest.php`:
    - AC-34: a future Tuesday with leave gets an `on_leave` row and no absent row is owed; a rebuild with no employee named walks a leave-only employee; a second run changes only `recalculated_at` and writes no overtime change; locked rows are skipped and counted.
    - AC-35: `absent` rows seeded as the T-041 rebuild wrote them over fixture approved leave become the AC-11 rows; a punched row gains the facts; a missing date gets a row; a locked row stays and is counted; unlock, rebuild and lock corrects it; the result equals approving the same leave on clean data (step 8 adds the handler half).
  - Rewrite predicted-red row 15's first two cases (K4):
    - AC-57: the clock events are accepted; the day differs from the colleague's only in status `on_leave`, the flag and reason `worked_on_leave`, and the three leave columns; worked 450 on both; the request and ledger are unchanged.
    - AC-58: the rebuild before approval gives four `absent` rows; after approval and a rebuild, 12-08 and 12-09 are `on_leave` with the link and `1.0000`, and 12-07 and 12-10 are unchanged.
  - Test: `PEST ../../packages/hr/tests/Attendance/Days ../../packages/hr/tests/Attendance/Features/RebuildAttendanceDays ../../packages/hr/tests/Leave/Features/LeaveAttendanceInteractionTest.php ../../packages/hr/tests/Attendance/Payroll`
  - *(AC-34, AC-35, K4.)* **End of chunk C: lint, stan, deptrac, `packages/hr/tests/Attendance` and `packages/hr/tests/Leave` green; `lead` schedules `COMPOSER check`.**

### Chunk D: the refresh door and the decisions (steps 8, 9)

- [x] **Step 8: `AttendanceForLeave::refreshDays`, `LeaveDayRefresh`, the three handlers.**
  - New `packages/hr/tests/Leave/Features/LeaveDayRefreshTest.php`:
    - AC-25: approval turns `absent` into `on_leave`, attaches facts to a punched row (with the flag for whole-day leave with a clock-in) and creates rows for dates with none, including future dates. Each stored day equals delete-and-rebuild.
    - AC-26: cancellation and revocation restore each case:
      - a Saturday and a future Wednesday are removed;
      - a past rostered unpunched Tuesday is `absent`;
      - a voided-punch date keeps a zero row;
      - a date still covered by another approved request keeps `on_leave` with the remaining quantity and the link moved (AC-22 controls).
    - AC-27: a working-day Friday to Monday refreshes Friday and Monday only. A hash of Saturday, Sunday, the employee's dates outside the request and another employee's rows is equal before and after. A Monday night session next to a Tuesday leave is unchanged.
    - AC-29: approval, approved cancellation and revocation over a locked row are `day_locked` with no attendance statement written (`LeaveQueryLog`); after unlock they succeed.
    - AC-30: `HrFailingAudit` after the day rows leaves no status change, ledger entry, audit row or day change. A decorated `DayRows` throwing inside the refresh, and a punch at a branch whose zone fixture is emptied, each fail the decision with an exception (not an `HrRefused`), and nothing persists. The control persists all.
    - AC-32: approval then clock-in equals clock-in then approval in every column but `id` and `recalculated_at`, both `on_leave` and flagged; another employee is unchanged.
    - AC-49: a holder of only `hr.leave.approve` with no attendance key completes approval and revocation and the days refresh. A holder of every attendance key and not the leave key gets `not_permitted` with no leave or attendance write.
    - AC-52: clock events on leave are accepted, and no punch, void, correction or `employees` column is changed by any decision.
    - Lesson 4: revoking a **soft-deleted** employee's approved leave refreshes the days (Q-10).
  - Lock probe, both id orders, for approve, cancel and revoke. The refresh's first statement comes after the request update, every refresh statement is unmarked, and the audit insert is last.
  - **Mutation M4:** the refresh placed before `RequestRows::update` (AC-25 goes red: the read still sees pending).
  - **Mutation M5:** `CancelLeave` refreshing a pending cancellation (the AC-28 case goes red in step 9).
  - Test: `PEST ../../packages/hr/tests/Leave/Features/LeaveDayRefreshTest.php ../../packages/hr/tests/Leave/Features/ApproveLeave ../../packages/hr/tests/Leave/Features/CancelLeave ../../packages/hr/tests/Leave/Features/RevokeLeave ../../packages/hr/tests/Leave/Features/RejectLeave ../../packages/hr/tests/Qa tests/Feature/QaHrLeaveSourceRulesTest.php`
  - *(AC-25 to AC-30, AC-32, AC-49, AC-52.)*
- [x] **Step 9: the query-log rules (K3), the AC-28 and AC-51 scenario.**
  - New instrument `packages/hr/tests/Leave/Support/LeaveDoorLog.php`. Like `LeaveQueryLog`, it also records for each statement whether the backtrace holds `Flexipos\Hr\Attendance\Days\AttendanceForLeave::refreshDays`, and whether it holds `Flexipos\Hr\Attendance\Days\OvertimeReactor::react`. `LeaveQueryLog` itself is not edited.
  - Rewrite predicted-red row 14 (K3):
    - AC-56 case: every write against `attendance_days` or `overtime_records` in the leave scenario carries the door frame; no other attendance table is written; liveness: at least one `attendance_days` write.
    - The attendance direction is unchanged.
    - AC-65 case: `attendance_days` and `overtime_records` leave the untouched hash and the one-needle "not written" list; the other tables stay.
    - Mutations kept: a direct leave-side write of `attendance_days` outside the door is reported; one of `attendance_records` is reported.
  - New `packages/hr/tests/Leave/Features/LeaveAttendanceWritesTest.php`:
    - AC-28: submission, rejection and pending cancellation write no `attendance_days` statement; approval of the same request does; deactivating the type changes no day.
    - AC-51: the leave and attendance scenarios under `LeaveDoorLog`, statements printed and non-empty; a leave operation writes `attendance_days` only through the door and `overtime_records` only through the reaction frame; an attendance operation writes no `leave_*` table. Three planted mutations are reported.
    - AC-50: the decisions' audit rows are equal field by field to those before this task (same action, subject and `after` keys). No audit row for a day. A reaction caused by a refresh audits with the decision's actor, and none when overtime is unchanged.
  - Test: `PEST ../../packages/hr/tests/Leave/Features ../../packages/hr/tests/Attendance/Features/AttendanceQueryLogTest.php ../../packages/hr/tests/Attendance/Features/AttendanceScenarioTest.php`
  - *(AC-28, AC-50, AC-51, K3.)* **End of chunk D: lint, stan, deptrac, `packages/hr/tests/Leave` and `packages/hr/tests/Attendance` green.**

### Chunk E: the contract, reads, readiness, sweeps (steps 10, 11)

- [x] **Step 10: `DatabasePayrollAttendance` and `DayReadSession`.**
  - New `packages/hr/tests/Attendance/Payroll/AttendanceLeavePayrollTest.php`:
    - AC-39 read half: every stored column returned exactly.
    - AC-40: two paid whole days, one unpaid half day and one `absent` day give `on_leave` 3, paid `"2.0000"`, unpaid `"0.5000"`; a `worked_on_leave` day is unsettled.
    - AC-45: one `worked_on_leave` day makes readiness `not_ready` and the lock `not_ready` with nothing locked; after revocation, or a correction voiding the punches, the same lock succeeds; a pending request leaves readiness untouched while `PayrollLeave::readiness` reports it; a fixture that deletes a leave row is counted as missing.
    - AC-46: the lock stamps `on_leave` rows and rows with no shift; decisions over a locked `on_leave` row are `day_locked`; unlock lets them through.
  - New `packages/hr/tests/Attendance/Features/AttendanceLeaveReadsTest.php` (AC-44):
    - the list and detail return the three fields;
    - `status = on_leave` filters, and `holiday` is `validation`;
    - `needs_review = true` returns a stored `worked_on_leave` day and `false` excludes it;
    - `final` as AC-24.
  - Widen predicted-red row 8 (Q-3).
  - Test: `PEST ../../packages/hr/tests/Attendance/Payroll ../../packages/hr/tests/Attendance/Features/ListAttendanceDays ../../packages/hr/tests/Attendance/Features/GetAttendanceDay ../../packages/hr/tests/Attendance/Features/AttendanceLeaveReadsTest.php ../../packages/hr/tests/Contracts ../../packages/hr/tests/Qa`
  - *(AC-39 to AC-41 read halves, AC-44 to AC-46.)*
- [x] **Step 11: the sweeps and K5.**
  - New instrument `packages/hr/tests/Attendance/Support/AttendanceLeaveWorld.php`. It provides:
    - S1, N1, the Colombo branch and Monday-to-Friday assignments;
    - approved leave through the handlers and by fixture;
    - `reproduce(employee, date)`: copy the row, delete its overtime records and the row, rebuild that employee and date, and return the column differences.
  - New `packages/hr/tests/Attendance/Features/AttendanceLeaveMonthTest.php`, built on the scripted month of AC-36. It contains:
    - a whole-day paid leave;
    - a half day with punches;
    - a morning and an afternoon of different types;
    - an unrostered calendar-day leave;
    - a whole-day leave with punches;
    - one leave cancelled and one revoked;
    - a night shift, a split day, a missed clock-out and a correction.

    Its cases:
    - AC-36: every day is reproduced, days printed and non-empty; rows removed by AC-26 are absent and the rebuild produces none. Mutations: a `DayRows` whose update drops the three leave columns is reported; a `LeaveForAttendance` that counts pending and cancelled requests is reported.
    - AC-41: for every employee and date, the attendance quantities equal the `PayrollLeave::days` sums split by `is_paid`; every date the leave contract returns has a day row; no day carries leave on a date the leave contract does not return; employee-dates printed and non-empty. Mutation: one day's paid quantity moved by one half is reported.
    - AC-44 control: the `on_leave` filter over the month equals the AC-16 expectation.
  - New `packages/hr/tests/Attendance/Features/AttendanceLeaveReadSetTest.php` (AC-37, Q-5):
    - the month's recalculations under the query log; the tables read are exactly the ruled list, printed and non-empty; no `leave_ledger_entries`, `leave_balances` or `audit_logs` read by a recalculation frame;
    - an independent query of the test's own (its own SQL over `leave_request_days` joined to approved requests and the types' `is_paid`, its own half-day arithmetic) recomputes every day's three columns, with no mismatch;
    - mutations: a recalculation that also reads `leave_ledger_entries` is reported; a scratch update of a quantity with no leave fact behind it is reported.
  - New `packages/hr/tests/Attendance/Features/AttendanceLeaveTriggersTest.php` (AC-31, AC-18, AC-19):
    - each trigger (clock event, automatic close, approved correction, rebuild, approval, cancellation, revocation) gives the stored row equal to `reproduce()`;
    - AC-18's two resolutions and the unrelated clock event;
    - AC-19's two reasons in sequence;
    - mutation: `RecordClockEventHandler`'s path with the leave read replaced by none is reported.
  - Edit predicted-red row 16 (K5):
    - the scripted month gains a whole-day paid leave for the night worker on 2026-03-05 and an afternoon unpaid half for the day worker on 2026-03-02 (fixtures);
    - the variety assertion gains `on_leave`;
    - the junk update also sets `leave_request_id` null and both quantities to 7;
    - the mutation control is unchanged.
  - Test: `PEST ../../packages/hr/tests/Attendance/Features ../../packages/hr/tests/Leave/Payroll`
  - *(AC-18, AC-19, AC-31, AC-36, AC-37, AC-41, K5.)* **End of chunk E: lint, stan, deptrac, `packages/hr/tests` green.**

### Chunk F: source rules, engine, documents (steps 12 to 15)

- [x] **Step 12: `modules/host/tests/Feature/QaHrLeaveAttendanceDoorsTest.php`.**
  - Helpers are prefixed `qaHrDoor`, copied from the leave rule file's token-stream logic, with private helpers expanded and exemptions keyed by collaborator type and method.
  - A scope proof prints the files each rule reads and pins: the three handlers that refresh, the three attendance files that import the leave read, and the one deletion call site.

  | Rule | What it checks |
  |---|---|
  | D1 | the only `Flexipos\Hr\Leave\` imports under `packages/hr/src/Attendance` are `Leave\Days\LeaveForAttendance` and `Leave\Days\LeaveDayFact`, in exactly `Days/DayRecalculator.php`, `Days/DayRebuilder.php`, `Payroll/DatabasePayrollAttendance.php`; calls on a `LeaveForAttendance` property are only `factsOf` and `employeesWithLeave` |
  | D2 | `Leave/Days/LeaveForAttendance.php` calls only `RequestDayRows::approvedFactsOfEmployeeInRangeUnlocked` and `RequestRows::employeesWithApprovedInRangeUnlocked`, and those two method bodies hold no `lockForUpdate(`, `sharedLock(` or `lock(` (the leave read is plain) |
  | D3 | no leave table name in `packages/hr/src/Attendance` (token stream) |
  | D4 | under `packages/hr/src/Leave`, calls on an `AttendanceForLeave` property are only `rosteredDates`, `lockedDates`, `refreshDays`. `refreshDays` is called only from `ApproveLeaveHandler`, `CancelLeaveHandler`, `RevokeLeaveHandler`, once each, inside the transaction closure (helpers expanded), after the `EmployeeLocks` lock call and the `RequestRows::update` call, and before `record(` on the audit property |
  | D5 | `AttendanceForLeave::refreshDays` reaches day rows only through `DayRecalculator::refreshForLeave`. `DayRows::removeIfUnlocked` is called only from `DayRecalculator`, and only from code reachable from `refreshForLeave` (the only `->delete(` on `attendance_days` in `packages/hr/src`) |
  | D6 | in `refreshForLeave` (helpers expanded, `writeDay` excluded and judged by D6b), every call on a `*Rows` or `LeaveForAttendance` collaborator ends `Unlocked`, or is a pure mapper listed by type. D6b: `writeDay` reads only through `ShiftResolver::forDate` and passes the reactor's plain flag from its caller |
  | D7 | `Attendance/Rules/Thresholds.php`, `Attendance/Rules/OvertimeReaction.php` and `Attendance/Days/OvertimeReactor.php` name no identifier matching `/leave/i` other than the early-leave field names (AC-20) |

  - Each rule is red-first on a planted file in a fresh temporary directory:
    - a scratch attendance class naming `leave_request_days`, and a scratch leave class naming `attendance_days` (AC-6);
    - a scratch locking read in the leave read (AC-48);
    - a scratch handler calling `refreshDays` before the lock (AC-48), and one in `RejectLeaveHandler`;
    - a scratch `DayRebuilder` calling `removeIfUnlocked` (AC-33);
    - a scratch threshold subtracting leave quantity (AC-20);
    - a call of the right method name on the wrong type.
  - No child process.
  - Test: `PEST tests/Feature/QaHrLeaveAttendanceDoorsTest.php tests/Feature/QaHrLeaveSourceRulesTest.php tests/Feature/QaHrAttendanceSourceRulesTest.php tests/Feature/QaHrSourceRulesTest.php tests/Feature/QaAssertionShapeGuardTest.php tests/Feature/QaVocabularyRenameSweepTest.php` and `COMPOSER deptrac`
  - *(AC-6, AC-20 scan, AC-33 source half, AC-48 construction.)*
- [x] **Step 13: held engine cases appended to `modules/host/tests/Engine/HrLeaveEngineTest.php`** (Q-4; database `flexipos_t8test_t044_tenant`, created and dropped by exact name through `EngineDatabase`, never a `LIKE` sweep). The cases are written in the existing two-session shape:
  - AC-1 live listing of the three columns;
  - AC-2 and AC-3 `information_schema`: `char(26)` `ascii_bin` link, `decimal(18,4)` quantities, the key RESTRICT on both engines, the index;
  - AC-4 two-engine comparison of `attendance_days`;
  - AC-47: an approval racing a clock-in of the same employee and date gives one final day equal to AC-32; a revocation racing a correction approval; two approvals of one request; an approval racing a payroll lock of the same dates;
  - two approvals for employees adjacent in id order, each creating future rows: both succeed after at most one retry, and the day columns agree with the leave facts at commit;
  - the docblock states that no guard relies on a gap lock.

  Under the hold only the existing "refuses to reach the engine" case runs. *(Every [ENGINE] clause; NOT VERIFIED.)*
- [x] **Step 14 (`architect`): documents.**
  - Insert the "As built (T-045)" text below into `docs/database.md` §6.12, after the "As built (T-044)" paragraph, corrected against the code as built.
  - Add a "Built as" section to this plan, with deviations and conformance (lock order, the doors, the deletion conditions).
  - Describe, never quote, retired vocabulary. *(D-1 follow-up.)*
- [ ] **Step 15: final.** `lead` runs `COMPOSER check` from `modules/host`, with counts and `test` seconds compared with step 0. *(AC-9.)*

## `docs/database.md` §6.12 as-built text (applied at step 14, corrected against the code then)

> #### As built (T-045)
>
> Approved leave is shown on attendance days. Two tenant migrations change `attendance_days` and nothing else: an expand step (tenant catalogue version 94) adds `leave_request_id` (CHAR(26), nullable, indexed) and `leave_paid_quantity` and `leave_unpaid_quantity` (DECIMAL(18,4), default 0), and a contract step (version 95) adds the foreign key from `leave_request_id` onto `leave_requests`, RESTRICT. Day rows written earlier keep every value and show no leave until the rebuild recomputes them; no data migration runs. The day statuses built are present, late, half_day, absent and on_leave, and `review_reason` adds worked_on_leave; the holiday, weekend and no-pay statuses and the holiday reference are still not built. The leave of a date is the sum of the quantities in `leave_request_days` for that employee and date whose request is approved, split by the leave type's paid flag into the two quantity columns; `leave_request_id` names the request with the larger quantity on the date, the lower id on a tie, and is null exactly when both quantities are zero; the leave type, the half-day period and the request detail stay in the leave tables. A day is on_leave when its leave is a whole day or more, or when it has leave and no effective clock-in; otherwise its status comes from its punches as before. Leave excuses its own side of the day: a morning half day sets the late minutes to zero, an afternoon half day the early-leave minutes, a whole day both; worked, break and overtime minutes and every threshold are not changed by leave. A day with whole-day leave and an effective clock-in keeps both facts and needs review with the reason worked_on_leave, which blocks payroll readiness and the lock until the leave is revoked or the punches are corrected; a missed clock-out is the reason shown while it applies. Every counted date of an approved request has a day row, rostered or not, past or future; the cutoff of two days behind the current UTC date applies to absent rows only, and a day on a later date is not final. Approval, cancellation of approved leave and revocation refresh exactly the request's counted dates in the same transaction as the decision, through one attendance entry, after the employee's row is locked and after the request's status changes; a day that cannot be computed fails the decision, and a locked day is never written. A day row is deleted in one case only: when a cancellation or revocation leaves an unlocked date with no punch row (voided ones included), no approved leave, no absent row owed and no overtime record. Punches, voids, corrections, overtime records and leave rows are never deleted. Clock events, the automatic close, approved corrections and the rebuild read approved leave too, so a day is reproducible from its punches, the shift in force, the settings and the approved leave days alone; the rebuild also walks the employees and dates that have approved leave. Attendance reads leave through one leave-owned read with plain reads taken after the employee lock, and writes no leave table; leave operations write `attendance_days`, and through the existing overtime reaction `overtime_records`, and no other attendance table. The published contract `Flexipos\Contracts\Hr\PayrollAttendance` returns each day with the request id and the paid and unpaid quantities as four-decimal strings (nineteen fields), counts on_leave days and sums both quantities in its totals, and counts a leave date without a row as missing in its readiness; it never returns the leave type, a reason or a note, and `Flexipos\Contracts\Hr\PayrollLeave` is unchanged. Pending leave does not affect attendance readiness, and approving, cancelling or revoking leave over a range that holds no locked day is still not refused; the employee status is never changed by leave.

## Test strategy

- **Unit (pure, datasets):** `AttendanceDayLeaveTest`, `AttendanceLeaveStatusTableTest` (the worked examples), `AttendanceLeaveContractTest`.
- **Integration (SQLite stand-in, `AccessTenantFixture`, tenants A and B):**
  - schema: `AttendanceLeaveColumnsSchemaTest`, `AttendanceLeaveMigrationCatalogueTest`;
  - the leave read and the day: `LeaveForAttendanceTest`, `AttendanceLeaveRecalculatorTest`, `AttendanceLeaveRemovalTest`, `AttendanceLeaveRebuildTest`;
  - the door and the decisions: `LeaveDayRefreshTest`, `LeaveAttendanceWritesTest`;
  - the contract and reads: `AttendanceLeavePayrollTest`, `AttendanceLeaveReadsTest`;
  - sweeps: `AttendanceLeaveMonthTest`, `AttendanceLeaveReadSetTest`, `AttendanceLeaveTriggersTest`.
- **Static:** `QaHrLeaveAttendanceDoorsTest`; deptrac (no new layer or exemption).
- **Engine:** cases appended to `HrLeaveEngineTest` (held).
- **Mutations:** M1 to M5 plus the planted controls of steps 1, 2, 9, 11 and 12. Each is run once and reverted, with its counts recorded.
- **Instruments reused:** `AttendanceSeed`, `AttendanceDayWorld`, `AttendanceClockWorld`, `AttendanceCorrectionWorld`, `AttendanceLockProbe`, `LockMarkingGrammar`, `AttendanceScenario`, `LeaveSeed`, `LeaveDecisionWorld`, `LeaveRequestWorld`, `LeaveScenario`, `LeaveQueryLog`, `HrFailingAudit`, `HrRefusals`.
- **New instruments:** `LeaveDoorLog`, `AttendanceLeaveWorld`.

| ACs | Proved by (step) |
|---|---|
| 1 to 5 | 1 (engine halves 13); AC-5 read half 5 and 8 |
| 6 | 12, deptrac at every chunk end, 9 |
| 7 | the existing pins unedited (`HrRefusalTest`, `HrRegistrySyncTest`, `AttendanceRegistrySyncTest`, `AttendancePolicyReaderTest`, the operations sweeps) in every chunk's run |
| 8, 54 | the predicted-red table below; `qa` by diff |
| 9 | 15 |
| 10 to 24 | 3, 4, 5, 6 |
| 25 to 30, 32, 49, 52 | 8 |
| 31, 18, 19 | 11 |
| 33 | 6, 9, 12 |
| 34, 35 | 7 (handler half 8) |
| 36, 37, 41 | 11 |
| 38 to 40, 42, 43 | 2, 10, 11 |
| 44 to 46 | 10 |
| 47, 48 | 13 (held); 12; lock probes 6 and 8 |
| 50, 51 | 9 |
| 53 | the clock moved by one second at the cutoff (6), the `final` boundary (6), the cancellation start (8); bounds 366 in 8 |

### Lessons, and where each is built in

| # | Lesson | Built in |
|---|---|---|
| 1 | judge the time line across neighbouring dates | Ruling 3 (leave keyed by business date); worked examples 20 and 21; AC-27 neighbour hash in step 8; the owed cutoff is the UTC date minus two |
| 2 | lock the employee first; no guard on an empty-range locking read; plain reads before inserts | Ruling 5 (refresh reads plain, the leave read plain); Ruling 6 (transaction required); D2, D4 and D6 in step 12; lock probes in steps 5, 6 and 8 |
| 3 | lock order agrees across writers | Ruling 7 table and cycle argument; held races in step 13 |
| 4 | soft-deleted or inactive parents keep history readable | step 5 (deactivated type, soft-deleted employee); step 8 (revocation for a soft-deleted employee); soft-deleted branch zones answered (T-041) |
| 5 | source rules expand helpers, exemptions by type and method; the two new doors | step 12 rules D1 to D7 with planted controls |
| 6 | one needle per negated assertion; unique basenames; lists only gain rows except K2 to K5 | step rules; "Predicted red" by kind |
| 7 | questions ruled into spec and decisions | "Questions for `ba`" |

## Predicted red (exact files, by kind of AC-8)

| # | File (lines at `c7f82d1`) | Edit | Step | Kind |
|---|---|---|---|---|
| 1 | `packages/hr/tests/Attendance/Support/AttendanceValueSetsTest.php:40, :45` | + `on_leave`; + `worked_on_leave` | 2 | K1 value set |
| 2 | `packages/hr/tests/Attendance/Schema/AttendanceTenantSchemaTest.php:241-247` (columns + nullable), `:274-277` (deferred list loses `leave_request_id`, Q-2), `:319-356` (22 → 23 keys, + `attendance_days.leave_request_id -> leave_requests.id [NO ACTION]`), `:563-565` (+ `leave_request_id` index) | rows added (one stated removal) | 1 | K1 listing |
| 3 | `modules/host/tests/Feature/IdempotencyKeysSchemaTest.php:127-129` | 93 → 95, the contract file name, phase `contract`, a T-045 comment | 1 | K1 version |
| 4 | `modules/host/tests/Feature/TenantBaselineBuildsTest.php` key inventory (after `:345`) | + the one key, sorted, with a T-045 comment | 1 | K1 listing |
| 5 | `packages/hr/tests/Schema/HrMigrationCatalogueTest.php:71` | top literal → `2026_11_30_004502_…` | 1 | K1 version |
| 6 | `packages/hr/tests/Attendance/Schema/AttendanceMigrationCatalogueTest.php:86-87, :98, :115` | top literal; 93 → 95 three times | 1 | K1 version |
| 7 | `packages/hr/tests/Leave/Schema/LeaveMigrationCatalogueTest.php:81-82, :93, :110` | top literal; 93 → 95 three times (its own five rows unchanged) | 1 | K1 version |
| 8 | `packages/hr/tests/Attendance/Features/ListAttendanceDays/ListAttendanceDaysTest.php:74-80` | + the three fields after `final` | 10 | K1 day-read field list (Q-3) |
| 9 | `packages/hr/tests/Attendance/Payroll/AttendancePayrollShapeTest.php` (`:13-96`) | 16 → 19 in both directions; leave-type and reason names refused | 2 | K2 shape |
| 10 | `packages/hr/tests/Contracts/AttendanceContractValuesTest.php:60, :68-82` | five statuses; five keys in every totals case | 2 | K2 values |
| 11 | `packages/hr/tests/Contracts/NoPayrollAttendanceTest.php:36, :81` | five keys; five statuses; both leave sums `"0.0000"` | 2 | K2 default |
| 12 | `packages/hr/tests/Attendance/Payroll/AttendancePayrollTest.php:174, :181` | + `'on_leave' => 0` | 2 | K2 totals values (Q-2) |
| 13 | `packages/hr/tests/Leave/Schema/LeaveTenantSchemaTest.php:246-250, :273-276`, and the prior-tree case's `attendance_days` column comparison (`~:579-600`) | `attendance_days` gains its three columns; the link absence applies to the other six attendance tables only | 1 | K3 schema |
| 14 | `packages/hr/tests/Leave/Features/LeaveQueryLogTest.php:67-84, :248-306, :308-345` | rewritten as step 9 says | 9 | K3 query log |
| 15 | `packages/hr/tests/Leave/Features/LeaveAttendanceInteractionTest.php` (`:112-138`, `:140-166`, `:168-183`) | third case at steps 1 and 2, first two at step 7; the fourth unchanged | 1, 2, 7 | K4 |
| 16 | `packages/hr/tests/Attendance/Features/AttendanceDeterminismTest.php:56-114, :180, :193-196` | the month gains leave; junk covers the three columns; mutation kept | 11 | K5 |
| 17 | `modules/host/tests/Engine/HrLeaveEngineTest.php` | held cases appended, no existing case changed | 13 | sixth item (Q-4) |
| - | `database/catalogue/tenant_schema_versions.json`, `modules/host/.env.example` | by the command; 93 → 95 | 1 | n/a |

**Measured or argued, no edit expected (watch list; anything red outside the table: stop and report to `architect`):**
- `MigrationTreeDisciplineTest` (no table added; the file count is derived).
- `QaAccessCloseOutSweepsTest`, `QaAccessSchemaShapeTest` and `QaSchemaSignatureInstrumentTest` (table inventories; no new table).
- `TenantDecimalPrecisionTest` ((18,4) allowed).
- `AttendanceTenantSchemaTest:680-720` (globs its own eight files).
- `HrContractShapesTest` (no new contract file) and `AttendanceContractValuesTest`'s glob count.
- `AttendancePayrollTest:115` (the constructor defaults keep its 16-argument value equal).
- `AttendanceDaySummaryTest` (the `DayInput` default).
- `AttendanceDayRecalculatorTest`, `AttendanceOvertimeReactorTest`, `RebuildAttendanceDaysTest` and every T-041 feature suite (no leave in their fixtures).
- `AttendanceQueryLogTest` (HR reading HR).
- `ApproveLeaveTest`, `CancelLeaveTest`, `RevokeLeaveTest` lock-order cases (the first attendance statement is still at index 4 or later; the type is read once).
- `LeaveAuthorizationMatrixTest` (refused cells write nothing).
- `HrLeaveQaBalancesTest:259` (approval then revocation of future dates creates and removes the rows, so the hash is equal).
- `HrLeaveQaDecisionsTest` and `HrLeaveQaGapsTest` (after unlock, a fixture day row is recomputed to `on_leave`; they assert lock flags only).
- `DeleteLeaveTypeTest:94`, `UpdateLeaveTypeTest:130`, `HrLeaveQaBalancesTest:236` and `HrLeaveQaRequestsTest:226` (they delete fixture requests no day row names).
- `QaHrLeaveSourceRulesTest` (the door class is unchanged as an import; the three handlers call it after the lock), `QaHrAttendanceSourceRulesTest`, `QaHrSourceRulesTest` (new `*Unlocked` methods; no new `*Rows` file).
- `HrAttendanceEngineTest` (named columns only, not an exact list).
- `QaVocabularyRenameSweepTest`, `QaAssertionShapeGuardTest`, `ToolchainGroupCoverageTest`.

## Risks & rollback

1. **SQLite rebuild of `attendance_days` for the key** (step 1). It is referenced by `overtime_records`, and the stand-in alters by rebuilding the table. Measured first; stop and report on failure. NOT VERIFIED on an engine either: a key add on a populated table (instant or copy) and the index reuse.
2. **Gap-lock deadlocks between neighbouring employees** (Ruling 7.5). This is inherited from T-041 and T-044 and is now more likely because decisions insert rows. Mitigations: plain reads in the refresh, and one retry. Held engine case. Follow-up: plain reads in the T-041 recalculation paths, and FP-527.
3. **Decision transactions grow**: up to 366 dates, each with a handful of plain reads and one write. No figure was given and none is invented. `lead` measures in the engine run when the hold lifts.
4. **Contract defaults** could hide a forgotten field in an implementation. The AC-41 sweep and the AC-39 read case compare every stored column.
5. **Planner:** contract step 95 requires tenants at 93 or above; no tenant runs T-044 yet.
6. **Merge renumbering** with T-042: the second branch to merge regenerates by command; no committed file is edited.
7. **The read shows the stored review reason** (Q-6). A session that goes stale after the last recalculation shows `worked_on_leave` until the next recalculation.

**Rollback:** both migrations are additive and no tenant outside this branch has run them, so rollback is abandoning the branch. The code changes are inert without approved leave: AC-23 keeps every T-041 figure.

## Follow-ups for `lead`

- Plain reads after the employee lock in the T-041 recalculation paths (Ruling 5).
- FP-527 gains the leave-refresh case (risk 2).
- The decisions file's FP-xxx rows: the call-in acknowledgement, the post-deployment rebuild runbook, O-1.
- FP-538 stays as filed.
- Merge the `qaHrAtt*`, `qaHrLeave*` and `qaHrDoor*` helper copies (FP-470 family).
- Notes on FP-508 and FP-544.

## Questions for `ba` (route before coding; the plan builds each recommendation)

- **Q-1 (blocks step 1).** AC-3 and D-15 ask for one expand file that also adds the key; the T-008 source rule refuses a key onto an existing table outside a contract step. **Recommended:**
  - two files: 94 `expand` (three columns, defaults 0, index) and 95 `contract` (the key, the data-clean count, retry-safe), the T-029 and T-030 pattern;
  - catalogue top and `APP_REQUIRED_SCHEMA_VERSION` 95;
  - AC-1, AC-3 ("one expand file and one contract file, after 93; no new exemption") and D-15 updated;
  - the defaults are accepted, so no nullable stand-in is needed.
- **Q-2 (blocks step 1; confirmation).** The AC-8 files by kind are the "Predicted red" table. Two need classifying:
  - the T-041 deferred-column list in `AttendanceTenantSchemaTest.php:274-277` **loses** `leave_request_id`, which the register's T-041 AC-2 row already says. **Recommended:** K1 with this one stated removal.
  - `AttendancePayrollTest.php:174, 181` are totals values of HR's implementation. **Recommended:** K2.

  Record the file list in D-21.
- **Q-3 (blocks step 10).** `ListAttendanceDaysTest.php:74-80` pins the day list's item exactly, and AC-44 adds three fields. No kind names it. **Recommended:** K1 ("the day read's field list, rows only added"), recorded in AC-8 and D-21.
- **Q-4 (blocks step 13).** The held engine cases are appended to `HrLeaveEngineTest.php` (new cases only). AC-8 says no other pre-existing test is edited. **Recommended:** report them as a sixth item "engine, appended, held", as AC-8 already allows for a contract file.
- **Q-5 (blocks step 11).** AC-37's read set omits `leave_requests.half_day_period`, which D-4 needs, and `overtime_records`, which the existing reaction reads and writes after the figures. **Recommended:** AC-37 lists the figures' inputs as stated plus `half_day_period`, and states that `overtime_records` is read and written by the reaction and is not an input of the figures.
- **Q-6.** AC-19's "stale open session": the stored reason is set at the last recalculation and the read returns the stored reason (T-041). **Recommended:** keep the T-041 read unchanged, and word AC-19 as "stale at the day's last recalculation". The automatic close, and every recalculation after the session went stale, store `missed_clock_out`. Until then the read shows `needs_review` true with `worked_on_leave`.
- **Q-7.** AC-16's row "Q 0.5 with 480 and 12 late minutes is `late`" holds for an afternoon half. A morning half excuses lateness (D-4) and gives `present`. **Recommended:** AC-16 names the afternoon half for that row and adds the morning-half row (worked examples 12 and 13).
- **Q-8.** The three new `AttendanceDay` parameters and the two new `AttendanceTotals` parameters (`leavePaidQuantity`, `leaveUnpaidQuantity`) get defaults (`null`, `"0.0000"`, `"0.0000"`), so a consumer's positional construction still compiles. **Recommended:** record in AC-38 and AC-40. The pinned field list is unaffected, because a default is not a field.
- **Q-9.** The refresh sits after the request's status update and before the decision's audit row, so a forced audit failure is "a failure after the day rows were written". **Recommended:** record in AC-30.
- **Q-10.** Correct the spec Assumption. A soft-deleted employee's **approval** is refused before the refresh (T-044 AC-48), but cancellation and revocation read no standing and do refresh that employee's days. **Recommended:** allowed and tested (history stays readable).
- **Q-11.** A day with no punch takes its settings and zone from the assignment's branch, else the shift's, never from the request's branch, so a refresh equals a rebuild (AC-36). **Recommended:** record in the Assumptions.
- **Q-12.** The rebuild with no employee named walks the employees with an approved request **overlapping** the range, a superset of those with a counted date in it (served by the index on `status` and `from_date`). **Recommended:** accept and record in AC-34.
- **Names (the spec's open item):** the refresh door is `Attendance\Days\AttendanceForLeave::refreshDays`; the leave read is `Leave\Days\LeaveForAttendance` (`factsOf`, `employeesWithLeave`) with `LeaveDayFact`. **Recommended:** record in AC-6 and Terms.

## Questions for the human

None. The nine owner-visible items are in the decisions file, all defaulted.

## Built as (2026-12-01, `architect`, step 14)

Read at `669dc37` (steps 0 to 13) against this plan and spec revision 2 (D-24 to D-37, which accepted every recommendation of Q-1 to Q-12). Sources: the diff `5efe9a1..669dc37` and `dev`'s hand-over note. Step 15 (`COMPOSER check`) is still open; nothing below claims a gate result. Every engine clause stays NOT VERIFIED (ENGINE_HOLD).

### Built exactly as ruled (verified in the code)

- **Schema (Ruling 2).** `2026_11_30_004501_add_leave_columns_to_attendance_days_table.php` is `@phase expand`: `IdentifierColumn::nullable` link, two `decimal(18, 4)->default(0)` quantities, `index('leave_request_id')`. `2026_11_30_004502_add_attendance_day_leave_request_foreign_key.php` is `@phase contract`: the orphan count before any change (table, column and number only, nothing changed), the skip when a key covers exactly that column, `foreign(...)->references('id')->on('leave_requests')` with no action, no `down()`. `.env.example` reads 95. `docs/database.md` §6.12 "As built (T-045)" is written from these two files.
- **The two doors (Ruling 1).** Attendance imports leave only in `DayRecalculator` (`LeaveForAttendance`, `LeaveDayFact`), `DayRebuilder` and `DatabasePayrollAttendance` (`LeaveForAttendance`). `LeaveForAttendance` calls only `approvedFactsOfEmployeeInRangeUnlocked` and `employeesWithApprovedInRangeUnlocked`, both plain. Leave reaches attendance only through `AttendanceForLeave` (`rosteredDates`, `lockedDates`, `refreshDays`); `refreshDays` is called from the three decision handlers only. No attendance source names a leave table and no leave source names an attendance table outside the door. `QaHrLeaveAttendanceDoorsTest` holds D1 to D7, each with planted controls.
- **The refresh (Ruling 6).** In approve, revoke, and cancel when the stored status was approved, the private `refreshDays` runs after `RequestRows::update` and before `AuditTrail::record`, inside the transaction closure. It reads the counted dates through `RequestDayRows::ofRequestUnlocked`, and a non-empty `locked` is a `LogicException`. The door refuses with no open transaction, no dates or more than 366, sorts the distinct dates, reads the owed dates once over the range, and maps each `DayOutcome`.
- **A locked row is never written.** `refreshForLeave` returns `Locked` after the id-and-flag read and before any other read; `removeIfUnlocked` deletes `where id = ? and is_locked = false` and throws unless exactly one row went.
- **The five deletion conditions (Ruling 4)** are all present: an unlocked existing row, `forDateUnlocked` empty (that statement is the `withVoids` read, so voided punches count), `! hasLeave()`, `! $owedAbsent`, and `OvertimeRows::forDayUnlocked` null. A row that fails only condition 5 is recomputed to zero figures. `recalculate` never deletes.
- **Plain reads after the employee lock (Ruling 5).** In the refresh: `lockStateOfDateUnlocked` (selects `id` and `is_locked` only), `forDateUnlocked`, `factsOf`, `forDayUnlocked`, plain shift and assignment reads, and the reactor with `plainRead` true. The T-041 entry keeps `forUpdate`, `forDateShared` and `forDayForUpdate`.
- **The status rule and the worked examples (Ruling 3).** `DaySummary` excuses late and early before the status, takes the status from the excused minutes, then applies `LeaveDayRules::status`. `reviewReason` puts the missed clock-out first, then whole-day leave with a clock-in. `DayLeave` links the share with the most halves, the lower id on a tie (`strcmp`), and refuses a one-half share with no period. `AttendanceLeaveStatusTableTest` carries the table.
- **Rebuild, readiness, contract, reads (Rulings 8 to 10)** are as written. The `AttendanceDay` constructor refuses all five of Ruling 9's cases; readiness counts the union of owed dates and leave dates against existing rows.
- **The lock-order table (Ruling 7) holds, with two clarifications in the code's favour.** (1) The owed-absent read of the assignments is taken once for the whole range, before the per-date loop, not per date. (2) The overtime record is read plainly twice on a date with no basis: once for condition 5 and, if the row is kept, again in the reaction. Both reads are plain and come after the employee lock, so the cycle argument is unchanged. After the refresh, the handlers' existing re-read of the request (`byIdForUpdate`, a row they already hold) still precedes the audit insert.
- **Predicted red.** The existing files edited are exactly rows 1 to 17 of the table, plus the instrument `AttendanceSeed` (item (a) below). `HrLeaveEngineTest` is append-only (338 lines added, none removed).

### Deviations, and the ruling on each

| # | What `dev` built differently | Verified at | Ruling |
|---|---|---|---|
| 1 | A request with no counted dates skips the refresh in the handler (`if ($dates === []) return;`). The plan let the door's `LogicException` fire. | the three handlers' `refreshDays` | **Accept.** A request with no counted date cannot change a day, and refusing the decision for it would be a new refusal (AC-7). The door still refuses an empty list from any other caller. |
| (a) | `AttendanceSeed::day` updates the existing (employee, date) row with the overrides, and returns its id, instead of inserting. It inserts only when no row exists or an `id` is given. Approvals now write day rows, so four T-044 fixtures that lock "the day of an approved request" hit the unique key during setup. | `AttendanceSeed.php:439-458` | **Accept.** It is an instrument, not an assertion, so it is outside the AC-8 kinds and is reported as "instrument, widened". Before this task a second insert on one key always threw, so no test that passed could have depended on the old behaviour. A fixture that names a date the decision did not write still inserts with every default. `qa` should report it next to row 15. |
| (b) | `AttendanceTenantSchemaTest`'s prior-tree case (`:584-591`) also excludes `2026_11_30_0045*`. Without it, the scratch tree without T-041's files would run the T-045 alter of `attendance_days`, which does not exist there. | `AttendanceTenantSchemaTest.php:590` | **Accept, as K1 within predicted-red row 2.** The plan named the matching exclusion only for the leave schema test (row 13); this is the same edit in the attendance copy. The case still compares what it compared before. |
| (c) | `ListAttendanceDaysTest`'s refused status filter changed from on-leave to `holiday`, because on-leave is now a valid value. | `ListAttendanceDaysTest.php:182` | **Accept, as K1 within predicted-red row 8** (the status value set, one value moved to accepted). `holiday` is a status the schema documents and this task does not build, so the refusal stays live. AC-44's "`holiday` is `validation`" case covers the same ground. |
| (d) | The first case of `AttendanceContractValuesTest` (`:47`) still lists `['status' => 'on_leave']` among the malformed values. It passes now only because a day with no link is refused. | `AttendanceContractValuesTest.php:47` | **Must be rewritten: fix for `dev`.** The case still asserts T-041's meaning (on-leave is not a status), which is no longer true, and it passes for a different reason. Replace that entry with `['status' => 'holiday']`, which stays refused because it is not in `STATUSES`. The on-leave-without-link refusal is already proved by `AttendanceLeaveContractTest` (AC-39). The file is predicted-red row 10 (K2), so no new kind is needed. Then run `PEST ../../packages/hr/tests/Contracts`. |
| (e) | The refresh reads `overtime_records` for deletion condition 5 (D-10, AC-33). AC-37 and D-28 say that table is read and written only by the overtime reaction. `AttendanceLeaveReadSetTest` lists it apart from the figure inputs (`ALRS_REACTION`). | `DayRecalculator::refreshForLeave`; `AttendanceLeaveReadSetTest.php:54-57` | **Accept the code; the spec words are wrong (the plan's own Ruling 4 named this read).** Sentence for `ba`, to replace the AC-37 sentence about `overtime_records` and the matching clause of D-28 (a new decision row that revises D-28): "`overtime_records` is **not** an input of any day figure. It is written only by the existing overtime reaction after the figures are computed (AC-20, AC-50). It is read by that reaction and, in the refresh after a leave decision, by the check that keeps a day row an overtime record still names (the fifth condition of AC-33). The test lists both reads apart from the inputs of the figures." |
| 2 | `AttendanceLeaveReadSetTest` lists `settings_registry` among the inputs. | `AttendanceLeaveReadSetTest.php:54` | **Accept.** The settings are read through their registry. "The settings" in AC-37 covers both tables, and no spec change is needed. `ba` may add "(the settings and their registry)" when making the (e) edit. |

### Conformance findings (not deviations from the plan; the plan missed them)

1. **Future leave rows make the shift assignment and the shift "in use".** An approval now writes future rows that carry the rostered `shift_id`. `DeleteShiftAssignmentHandler` (`datesForShiftInRangeSharedLock`) and `DeleteShiftHandler` (`countForShiftSharedLock`) then refuse `in_use` until the leave is revoked or cancelled. Also, a future row keeps the `shift_id` in force when it was written until something touches that date again. No AC covers this. **Not a fix for this task.** It is for `lead` to file as a follow-up and for `ba` to rule on, with two options: either the delete counts only rows on or before the cutoff, or assignment writes refresh the affected leave days. §6.12 now states the staleness as built.
2. **`DayLeave` accepts a share of zero or fewer halves.** `LeaveDays::fromStored` returns 0 for `"0.0000"` and a negative number for a signed value. `DayLeave` would then set a link with zero quantities, and the contract would only fail later, when payroll reads the row. T-044 never stores such a row. **Optional hardening for `dev`:** throw a `LogicException` in `DayLeave::__construct` when `$share->halves < 1`, beside the no-period check, with one unit row in `AttendanceDayLeaveTest`. Close the write instead of the read.

### Fixes for `dev` before step 15

- **Required:** item (d).
- **Optional:** finding 2.
- **`ba`:** the item (e) sentence, and finding 1 as a question.
- **`lead`:** finding 1 as a follow-up row.
