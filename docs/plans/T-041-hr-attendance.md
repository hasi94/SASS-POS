# Plan: T-041 HR attendance: shifts, clock in and out, breaks, corrections, overtime

Spec: `docs/specs/T-041-hr-attendance.md` revision 1 (AC-1 to AC-76). Decisions: `docs/decisions/T-041-hr-attendance.md` (D-1 to D-40). Model: `docs/plans/T-038-hr-employees.md` and the shipped `packages/hr`. Design authority: `docs/database.md` §3 (conventions), §6.12, §6.13; `docs/patterns.md` §3, §4. Backlog: FP-271. Branch `ai/T-041-hr-attendance`. Gate directory `modules/host`.

Everything about shipped code below was measured read-only in this worktree at `0db7cee` (the T-038 tip plus the spec commits). Every engine-dependent claim is marked **NOT VERIFIED** (ENGINE_HOLD: nothing connects to MySQL or MariaDB; tests run on the SQLite stand-in).

Shorthand used in the commands: run from `modules/host`; `PHP` is `/e/xampp/php/php.exe`; `PEST` is `PHP vendor/bin/pest`; `COMPOSER` is `PHP /c/ProgramData/ComposerSetup/bin/composer.phar`.

---

## 0. Verification, findings and rulings

### 0.1 What the branch contains (measured)

| Claim | Verdict | Evidence |
|---|---|---|
| Tenant tree top | 80 files, top **80** = `2026_11_16_003804_create_employee_documents_table`; `.env.example` `APP_REQUIRED_SCHEMA_VERSION=80`; `tenantTreeTables()` has 73 names | `database/migrations-tenant/`, `database/catalogue/tenant_schema_versions.json`, `MigrationTreeDisciplineTest:152` |
| Branch timezone | **Column exists, no contract publishes it.** `branches.timezone` VARCHAR(64), validated as IANA by organization. `BranchDirectory::state()` answers only unknown / active / inactive. Sales reads the `branches` row raw (`CreateSaleHandler` + `BusinessClock::businessDate($tz)`) | `2026_10_22_000501_create_branches_table.php:56`, `packages/contracts/src/Organization/BranchDirectory.php`, `packages/sales/src/Support/BusinessClock.php` |
| Terminal authority | `TerminalAuthority::activeBranchOf(id): ?string` (null for every non-acting state, paused and revoked indistinguishable) | `packages/contracts/src/Organization/TerminalAuthority.php` |
| Settings registry | **Nothing in the product writes `settings_registry`.** `SetSetting` refuses an unregistered key, `settings.key` is a foreign key onto the registry, and `SettingsResolver::effective()` (organization internal) resolves terminal, branch, company, default. Organization's own tests declare fixture keys by raw insert ("the registry has no writer in the product") | `packages/organization/tests/Support/SettingsSeed.php:9`, `src/Support/SettingsResolver.php`, `src/Support/SettingsRules.php` |
| Settings validation vocabulary | `SettingsRules`: types string, integer, number, boolean, json; rules min, max, max_length, in. Enough for all eight HR keys | `SettingsRules::KEYS_BY_TYPE` |
| Acting status | Access-internal: `EmployeeStatus::ACTING` (active, probation), bound as a substitutable singleton. No contract answers "acting" | `packages/access/src/Support/EmployeeStatus.php:84`, `AccessServiceProvider.php:92` |
| Employee row locks through a contract | Only `EmployeeIdentities::holdLive()` (a **shared** lock). Two shared holders do not exclude each other, so it cannot serialise "one open session" | `packages/contracts/src/Access/EmployeeIdentities.php` |
| Decimal precisions | `TenantDecimalPrecisionTest` allows only (18,4), (18,6), (9,4), (18,8) in the tenant tree (the `docs/database.md` §3 convention). The spec's DECIMAL(4,2) and DECIMAL(5,2) would turn it red | `modules/host/tests/Feature/TenantDecimalPrecisionTest.php:67`, `docs/database.md:117` |
| Expand phase and data | Expand forbids drop, rename and change only; a registry seed would be a `@phase backfill` file by the project's own vocabulary (T-029 precedent) | `SourceRules::expandOnlyAdds`, `2026_11_10_002907_backfill_product_tax_groups.php` |
| HR operation sweeps | `HrOperations::all()` globs `packages/hr/src/Features/*` only, so slices under `packages/hr/src/Attendance/Features/*` are invisible to T-038's matrix, audit sweep, scenario, sentinel and query log | `packages/hr/tests/Support/HrOperations.php:28` |
| Slice layout | `VerticalSliceLayoutTest` accepts nested `src/<path>/Features/<X>/` with a mirror under `tests/<path>/Features/<X>/` | `VerticalSliceLayoutTest.php:24` |
| HR source rules | `QaHrSourceRulesTest` scans all of `packages/hr/src`: L2 (every `*Rows.php` read locked or named `*Unlocked`), B1 (no `employees` table), B3 (no `Route::`, `Cache::`, `select('*')`...), B4 (no token words), B5 (no `Response`, `view(`, the word "inline", case-insensitive), B6 (anchored regexes end `\z`), B7 (contracts in `Contracts/Hr` import only contracts and call no `now(`, `app(`, `config(`). Line 572 pins the exact list of four `*Rows` classes | `QaHrSourceRulesTest.php:206-572` |
| Audit subject | `audit_logs.subject_id` is an identifier column (CHAR(26)); `AuditTrail::record(module, actor, action, subjectType, subjectId, before, after, branchId)` | `0001_01_01_000005_create_audit_logs_table.php:51` |
| Branch-scoped permission precedent | Sales checks the branch-scoped key **after** reading the row (`DecideApprovalHandler`); HR's rule is permission first (T-032 D-24) | `packages/sales/src/Features/DecideApproval/DecideApprovalHandler.php:116` |
| Contracts purity | `Package_Contracts: ~` in deptrac; contracts import nothing outside `Flexipos\Contracts` | `deptrac.yaml:605` |

### 0.2 Rulings

**Ruling 1: placement.** Attendance lives in `packages/hr` (module `hr`) under its own sub-tree `packages/hr/src/Attendance/` with its own `Features/` directory, `Registry/`, `Settings/`, `Rules/` (pure), `Rows/` (gateways) and `Days/`, `Payroll/`. Reasons: the audit and permission module is `hr` (spec AC-9, AC-72), and a separate `Features` directory keeps every T-038 operation sweep green and unedited, while attendance gets its own enumerated sweeps. Tests mirror it under `packages/hr/tests/Attendance/`. No new package, no composer change, no deptrac layer change, no provider registration change.

**Ruling 2: the published contracts (all additive, new interfaces only).** A new interface rather than a widened one wherever a test double implements the old one (T-038 rule).

| Contract (in `packages/contracts/src/`) | Methods | Implemented by | Why |
|---|---|---|---|
| `Access/EmployeeStanding` (enum: `unknown`, `not_acting`, `acting`) and `Access/EmployeeStandings` | `standingOf(string $id): EmployeeStanding` (plain read); `lockStandingOf(string $id): EmployeeStanding` (`SELECT ... FOR UPDATE` on the `employees` row by primary key, **without** a `deleted_at` filter so a soft-deleted row is locked too and answered `unknown`; `LogicException` outside a transaction) | `Access\Support\DatabaseEmployeeStandings`, using the bound `EmployeeStatus` policy for the acting set | the lock target (Ruling 4) and the acting rule without a second home for the status list |
| `Organization/BranchTimezones` | `timezonesOf(list<string> $branchIds): array<string, string>` (live branches only, ids upper-case) | `Organization\Support\DatabaseBranchTimezones` | business date and wall-clock shift times (D-8) |
| `Organization/EffectiveSettings` | `valuesAt(list<string> $keys, ?string $branchId, ?string $terminalId): array<string, mixed>` (registered, non-secret keys only, decoded JSON; an unregistered key is omitted) | `Organization\Support\DatabaseEffectiveSettings` over `SettingsResolver::effective()` | settings hierarchy without reaching into organization (AC-13) |
| `Organization/SettingDeclaration` (readonly value), `Organization/DeclaresSettings` (provider sweep), `Organization/SettingsRegistrySync` | `settingDeclarations(): list<SettingDeclaration>`; `sync(): list<string>` (refused keys) | organization slice `Features/SyncSettingsRegistry` (handler bound to `SettingsRegistrySync`) | Ruling 6 |
| `Hr/PayrollAttendance` plus values `AttendanceDay`, `AttendanceTotals`, `AttendanceReadiness`, `AttendanceLockResult`, exception `PayrollAttendanceRefused` with enum `PayrollAttendanceRefusal` (`validation`, `range_invalid`, `not_ready`, `day_locked`, `not_found`), default `NoPayrollAttendance` | Ruling 9 | `Hr\Attendance\Payroll\DatabasePayrollAttendance` (HR binds it) | section K |

Contract values carry dates as `Y-m-d` strings and instants as `YYYY-MM-DDTHH:MM:SS.mmmZ` strings, so no contract imports a date class (B7). No contract method is named or calls `now`.

**Ruling 3: authorization is the first statement, and where a branch-scoped key is asked.** `Support\Authorize` gains `requireAt(?string $actorId, string $key, ?string $branchId)` and `holdsAt(...)` (the existing `require`/`holds` are untouched). The branch is taken from the command **without reading any HR table**:

| Operation | Key | Branch asked |
|---|---|---|
| `RecordClockEvent` | `hr.attendance.clock` when `employee_id` equals the actor, else `hr.attendance.clock_others` | `web`/`mobile`: the `branch_id` field when it is a well-formed ULID (upper-cased), else none. `pos_terminal`: `TerminalAuthority::activeBranchOf(terminal)` (a published read of `terminals`, not an HR table), falling back to a well-formed `branch_id` field, else none |
| `GetClockStatus` | own: `hr.attendance.clock`; other: `hr.attendance.view` (company) | own: the `branch_id` field |
| `RequestCorrection`, `CancelCorrection` | `hr.attendance.request_corrections` | the `branch_id` field |
| `ApproveCorrection`, `RejectCorrection` | `hr.attendance.approve_corrections` | the `branch_id` field (stated by the caller) |
| `ApproveOvertime`, `RejectOvertime` | `hr.attendance.approve_overtime` | the `branch_id` field (stated by the caller) |
| every other operation | its one company-wide key | none |

A branch-scoped key asked with no branch is refused by the resolver, which is `not_permitted` (AC-11). For the four decision operations and `CancelCorrection`, once inside the transaction a row whose `branch_id` differs from the stated branch is refused `not_permitted` (the spec's "holder at another branch is `not_permitted`"); the positive control states the row's own branch. Question Q-4.

**Ruling 4: the lock target is the employee row, exclusively, first.** Every attendance write transaction opens with `EmployeeStandings::lockStandingOf()` on the employee set, in ascending id order (PHP `sort($ids, SORT_STRING)` equals `ascii_bin` order on upper-case ULIDs):
- the **subject** employee (the one whose punches, days, corrections or overtime are written);
- plus every **other** employee id the transaction writes as a foreign key (the actor as `entered_by`, `voided_by`, `decided_by`, `approved_by`, `rejected_by`; the requester as `entered_by` of manual punches).

Then the subject's standing is re-checked from the locked answer. **All reads of attendance tables inside a write transaction go through `*Rows` methods that lock** (`...ForUpdate` or `...Shared`), so their result is current regardless of when the snapshot was taken.

Why this target, and not the alternatives (FP-468):
- "No open session exists" is a read over the employee's punches that may be empty. On InnoDB a locking read over an empty range takes only gap locks, which do not exclude a second transaction taking the same gap (T-038 review W-4). The `employees` row **always exists** (employees are never hard-deleted), so an exclusive lock on it serialises every writer of that employee's attendance.
- A unique index cannot express "at most one open session" on an append-only table (nothing can clear a marker at clock-out), and a mutex table would be an eighth table (AC-1 says seven).
- The shared `holdLive` does not exclude.

Lock order per operation:

| Operation | Lock sequence |
|---|---|
| Clock event (incl. system close) | employees {subject, actor} ascending FOR UPDATE → record by id `Shared` (replay re-check) → subject's neighbour punches `Shared` → day row (E, D) `ForUpdate` → overtime row `ForUpdate` → inserts, day upsert, overtime reaction |
| Request correction | employees {subject, requester} → day row `Shared` (locked check) → the date's punches `Shared` → insert |
| Approve correction | employees {subject, requester, approver} → correction `ForUpdate` → day row `ForUpdate` → punches `Shared` → voids `Shared` → inserts, day, overtime |
| Reject, cancel correction | employees {subject, actor} → correction `ForUpdate` |
| Approve, reject overtime | employees {subject, actor} → overtime row `ForUpdate` → day row `Shared` |
| Rebuild (slice and the lock's first phase) | **one transaction per employee**: employees {subject, actor} → that employee's days in range `ForUpdate` → punches `Shared` → upserts, reactions |
| Payroll lock (second phase) | one transaction: every listed employee FOR UPDATE ascending (≤ 500) → days in range `ForUpdate` → counts `Shared` → updates, one audit row |
| Payroll unlock | read the employee ids carrying the reference (unlocked), then one transaction: those employees ascending → days with the reference `ForUpdate` → updates |
| Assign, end, delete assignment | employees {subject} → the employee's assignments `ForUpdate` → shift `Shared` (assign only) → insert / update / delete |
| Shift create, update, deactivate, reactivate | shift `ForUpdate` (create: the code check `Shared` over the unique index, backstop the unique violation mapped to `code_in_use`) |
| Shift delete | shift `ForUpdate` → assignment and day counts `Shared` |

> **Note added after review (W-4), 2026-11-30; NOT VERIFIED on an engine; nothing was changed in this task; follow-up FP-527.** This table orders attendance writers among themselves only. Code outside it orders differently: the access seat count (`EmployeeSeats::count`) and last-owner check (`LastOwner`) lock `employees` rows in scan order, after the target employee's row, not in ascending id order. Inside attendance, delete-shift takes the shift row before the shift's assignments (`DeleteShiftHandler`), while assign-shift takes the employee, then that employee's assignments, then the shift (`AssignShiftHandler`). Deadlock cycles between these are therefore possible, and the access handlers do not retry. Whether they occur, and the fix, need a real engine; that work is FP-527.

Deadlock reasoning (NOT VERIFIED on an engine):
- Attendance rows of employee E are written only by a transaction holding E's row. A single-employee transaction holds its employee rows, then requests only E's attendance rows, which nobody else can hold without first holding E. No cycle among attendance writers.
- Multi-employee transactions (payroll lock, unlock, and the two-row sets above) acquire employee rows in ascending order; with every transaction ordering the same way, no cycle among employee rows (lock-ordering argument).
- Locking the actor's row too removes the one known cross-employee cycle: two managers clocking each other in at once would otherwise each hold one employee row exclusively and wait for the other's shared foreign-key check.
- Assignment versus shift delete: assign takes the shift `Shared` **before** inserting; delete takes the shift `ForUpdate` then counts. Neither waits on the other's uncommitted insert, so they serialise. Day recompute reads shifts with a plain read and never waits on a shift writer.
- Residual: foreign-key checks take shared locks on `branches`, `terminals` and `shifts` rows. A writer holding one of those exclusively and then needing an employee row (none found today in organization) would form a cycle; InnoDB rolls one back and `transaction(fn, attempts: 2)` retries it once. Every write handler uses `attempts: 2`, as T-038 and Sales do.
- The stand-in compiles the locks to nothing; their presence is a source rule (step 21) and their effect is the held engine test (step 22).

**Ruling 5: time.** One injected `RunnerClock` per handler; `$now = $clock->now()` is read **once**, right after the permission check, and used for every comparison and for `created_at` and `recalculated_at` (AC-75). All instants are stored UTC as `DATETIME(3)`. `Rules\WallClock` (pure) does every timezone conversion with explicit IANA zones and never reads the process default zone:
- `businessDate(instantUtc, tz)`: the calendar date of the instant in `tz` (D-8);
- `toUtc(date, 'HH:MM', tz)`: a wall time to an instant. A wall time inside a daylight-saving **gap** becomes the transition instant (the first valid instant after the gap); an **ambiguous** wall time takes the earlier instant. Both are computed from `DateTimeZone::getTransitions()`, not from PHP's native handling (which shifts a gap time forward by the gap length). Question Q-12.

The branch timezone comes from `BranchTimezones` (Ruling 2). An unknown or unparseable zone is a `LogicException` (fail closed, no punch written): **never** a fallback to UTC or the server zone, because that would silently move business dates.

Device time (D-7): only `pos_terminal` may carry `occurred_at` (ISO 8601 UTC with `Z`, at most milliseconds). `occurred_at > now + future_skew_seconds` is `time_in_future`; `occurred_at < now - max_offline_age_hours` is `event_too_old`; both bounds inclusive-accepting (exactly at the limit is accepted).

**Ruling 6: where the settings are declared and validated** (spec open question 1).
- **Declared once**, in HR: `Attendance\Settings\AttendanceSettings` holds the eight keys, each with type, default and validation in `SettingsRules` vocabulary, and `sync_to_pos`:

| Key | Type | Default | Validation | `sync_to_pos` |
|---|---|---|---|---|
| `hr.attendance.future_skew_seconds` | integer | 300 | min 0, max 3600 | **true** |
| `hr.attendance.max_offline_age_hours` | integer | 168 | min 1, max 720 | **true** |
| `hr.attendance.max_session_hours` | integer | 16 | min 1, max 48 | false |
| `hr.attendance.break_policy` | string | `recorded_only` | in [`recorded_only`, `deduct_scheduled_when_none`] | false |
| `hr.attendance.default_full_day_minutes` | integer | 480 | min 1, max 1440 | false |
| `hr.attendance.default_half_day_minutes` | integer | 240 | min 1, max 1440 | false |
| `hr.attendance.default_overtime_after_minutes` | integer | 480 | min 0, max 1440 | false |
| `hr.overtime.rate_multiplier_normal` | number | 1.5 | min 1, max 10 | false |

  The till gets the two device-time bounds so it can refuse early; the server re-checks every event regardless.
- **Registered** by organization's new `SyncSettingsRegistry` slice, which sweeps providers implementing `DeclaresSettings` (the access permission-sync shape): it inserts a missing key, updates the definition of a key the same module owns when it differs, never deletes, and refuses a key owned by another module or a declaration whose default fails its own rules (`SettingsRules::check`). It is idempotent. It runs in `seed_core` after `seedPermissions()` (`SeedCore` gains the `SettingsRegistrySync` dependency; a refused key stops provisioning the same way a refused permission does). Upgrading **existing** tenants is the same gap permissions have today: a follow-up for `lead`.
- **Validated on write** by organization's existing `SettingsRules` through `SetSetting` (no new validation code, AC-12).
- **Read** only where needed and **before the first write** of the transaction that needs it, through `EffectiveSettings`, by `Attendance\Settings\AttendancePolicyReader::at(branchId, ?terminalId): AttendancePolicy` (a readonly value of the eight typed fields). A key absent from the answer (registry row missing) takes HR's declared default; a stored value of the wrong type or out of range is a `LogicException` naming the key and never the value (fail closed). Nothing is cached across calls.
- Clock events read at (branch, terminal) of the punch; day computations at (branch of the day's first punch, no terminal); the rebuild collects the branches first and reads each once per call.

Rejected: a backfill migration inserting the eight registry rows. Organization's settings tests run on the migrated tree and pin whole effective lists (`SettingsResolutionTest:141`, `:155`, `ListTerminalSettingsTest:62`), so they would go red outside D-36; and the spec says every migration is expand.

**Ruling 7: idempotent punches, the exact check order** (AC-27, D-9, D-39, D-40). `RecordClockEvent` (one slice; the event `type` is a field):

1. **Permission** (Ruling 3). Nothing read from an HR table.
2. **Shape**: `Fields::only` over `id`, `employee_id`, `type`, `source`, `branch_id`, `occurred_at`; the terminal id is a separate command property set by the transport (never a field: a `terminal_id` field is `validation`); `pos_terminal` without the property, or `web`/`mobile` with it, is `validation`; `id` a well-formed ULID (upper-cased); `source` in the three caller values; `occurred_at` only with `pos_terminal`; `branch_id` required for `web`/`mobile`. A caller `note` is an unknown field (Q-16).
3. **Replay lookup** when `id` is supplied: `PunchRows::byIdUnlocked(id)`. Found and **payload identical** → return the original result with `replayed = true`, nothing written. Found and different → `replay_conflict`. Payload identity: same `employee_id`, `type`, `source`; `terminal_id` equal to the command's terminal (null for `web`/`mobile`); a supplied `branch_id` equal to the stored branch (not compared when not supplied); `occurred_at` supplied ⇔ stored `time_source = device` and equal `punched_at` to the millisecond; a stored `manual` or `system` source never matches. The original result is derived from the row alone: `record_id`, `type`, `state_after` (clock_in → `in`, break_start → `on_break`, break_end → `in`, clock_out → `out`), `business_date`, `punched_at`, `time_source`.
4. **Employee**: `standingOf` unknown → `not_found`; not acting → `employee_not_active`.
5. **Branch and terminal**: `pos_terminal`: `activeBranchOf` null → `terminal_not_active`; supplied `branch_id` different from the terminal's → `branch_mismatch`; the terminal's branch inactive → `reference_inactive`. `web`/`mobile`: `BranchDirectory::state` unknown → `reference_not_found`, inactive → `reference_inactive`.
6. **Settings and timezone** read (Ruling 6; not refusals). **Time rules**: `time_in_future`, `event_too_old`.
7. **Transaction** (`attempts: 2`):
   1. lock the employee set (Ruling 4); re-check standing (`not_found`, `employee_not_active`);
   2. replay re-check by id (`byIdShared`): same answers as step 3;
   3. read the neighbours: the effective predecessor and successor of the candidate's sort key (`punched_at`, then the tie rank clock_in 0, break_start 1, break_end 2, clock_out 3), and the session start (the latest effective clock_in at or before the key); compute the business date (clock_in: `WallClock::businessDate`; any other type: the session's `business_date`; none: skip to sequence);
   4. **locked day** (E, D) → `day_locked`;
   5. **punch limit**: punch rows of E on D, voided included, ≥ 50 → `punch_limit` (the system close is exempt, Q-14);
   6. **sequence** (`Rules\PunchSequence`, Ruling 8), including `session_stale` and `branch_mismatch` for a session at another branch; a stale session with a clock_in candidate schedules the system close;
   7. **unique key** pre-check (E, type, `punched_at`, voided included) → `duplicate_punch`;
   8. insert the system close (if any) then the punch; a unique violation is caught: re-read by id, found → replay or `replay_conflict` (the second-send-for-another-employee race, backstop the primary key); not found → `duplicate_punch`;
   9. recompute the affected day rows (D, and the stale session's date) and their overtime rows (Ruling 8), in the same transaction (AC-40).

A replay is answered at step 3 or 7.2, so it precedes every state rule and still succeeds after a lock, a void, a status change or later punches; it never resurrects a voided punch because nothing is written. Without an `id` the server mints one and the event is not replay-safe.

**Ruling 8: the pure core** (`packages/hr/src/Attendance/Rules/`, no database, no clock of its own):
- `PunchSequence`: the state machine. States out, in, on_break; allowed transitions out→clock_in; in→break_start | clock_out; on_break→break_end | clock_out (clock_out ends the break implicitly, D-10). A candidate that sorts **last** is judged with the specific AC-31 reasons (`already_clocked_in` naming the open session's start, `not_clocked_in`, `already_on_break`, `not_on_break`); a candidate that sorts **before** an existing effective punch (a device-timed insertion, D-40) is valid only if both the predecessor-to-candidate and the candidate-to-successor transitions are allowed and the session branch is unchanged, otherwise `sequence_invalid`. Because the existing sequence is valid, checking the two neighbours is equivalent to re-checking the whole sequence. **Staleness**: a session is stale for a candidate when `candidate.punched_at - session_start > max_session_hours` (strictly greater); a server-timed candidate has `punched_at = now`, so this is the spec's rule, and a device-timed in-order sync of an old session is not refused (Q-7). Clock_out, break_start, break_end on a stale session → `session_stale`; clock_in → accepted, preceded by the system close at the stale session's clock-in instant. Reports and day flags measure staleness against `now`.
- `DaySummary::compute(DayInput): DayFigures`: the day figures (algorithm and worked examples in section 4).
- `OvertimeReaction::decide(?existing, newMinutes, multiplierNow, dayLocked): Reaction` (table in section 4).
- `ShiftRules`, `AssignmentRules` (overlap), `CorrectionChanges` (parse and the resulting-sequence check of AC-48), `WallClock`, `Thresholds`.
- `AttendanceLimits`: every bound as a named constant (page size default and maximum are read from `config/hr.php` as T-038 does; 366 days, 500 employees, 10 changes, 50 punches, reason 5 to 500, decision note 3 to 500, reference 1 to 80, the shift field bounds 480, 120, 1440, 24). No number literal of 2 or more appears in `Attendance/Features/**` (AC-12, step 21).

**Ruling 9: the payroll contract** (spec open question 2, second half): `Contracts\Hr\PayrollAttendance` sits beside `OrgChart` in `packages/contracts/src/Hr/`, with `NoPayrollAttendance` beside it (the `NoOrgChart` precedent, T-038 D-52). Its test is `packages/hr/tests/Contracts/NoPayrollAttendanceTest.php` (contracts has no tests directory).
- `days(string $employeeId, string $from, string $to): list<AttendanceDay>`. `AttendanceDay` has exactly `employeeId`, `businessDate`, `status`, `shiftId`, `firstIn`, `lastOut`, `workedMinutes`, `breakMinutes`, `lateMinutes`, `earlyLeaveMinutes`, `overtimeMinutes`, `approvedOvertimeMinutes`, `overtimeRateMultiplier` (string as stored, null unless approved), `needsReview`, `isLocked`, `final` (the sixteen of AC-67).
- `totals(...)`: `AttendanceTotals` with `daysByStatus` (all four statuses as keys), `workedMinutes`, `breakMinutes`, `lateMinutes`, `earlyLeaveMinutes`, `approvedOvertimeMinutesByMultiplier` (multiplier string → minutes), `unsettledDays`.
- `readiness(list<string> $employeeIds, $from, $to)`: `AttendanceReadiness` with `needsReview`, `notFinal`, `pendingCorrections`, `pendingOvertime`, `missingDays`, `ready`; `ready` is true only when every count is 0 **and** the range ends on or before the UTC date minus two days (so readiness and lock agree, Q-11).
- `lock(list<string> $employeeIds, $from, $to, string $reference, string $actorId): AttendanceLockResult` (`locked`, `unchanged`): phase 1 runs the rebuild (committed, idempotent); phase 2 is one transaction (Ruling 4) that recomputes readiness and refuses `not_ready` carrying the readiness, `day_locked` for a day locked under another reference, or sets `is_locked`, `locked_at`, `locked_ref` on every day in range and writes one audit row `attendance_days_locked` (subject type `attendance_days`, subject id a ULID minted for the call, `after` = reference and counts, Q-15).
- `unlock(string $reference, string $actorId): int`: `not_found` for an unknown reference; otherwise clears and writes `attendance_days_unlocked`.
- `final` and `needsReview` are computed at read time by one helper (`Days\DayFinality`): stored `needs_review`, OR a live open session on that date that is stale now; `final` is false when a live open, non-stale session sits on that date or the date is after the UTC date minus two days. The live open session is found per employee from the latest effective punch (at most one open session per employee, so one indexed read per employee).
- No permission check; ranges at most 366 days and lists at most 500 employees (`range_invalid`); ids and dates malformed → `validation`.
- **Deptrac consequences: none.** The contract and its default import nothing; HR implements `Contracts\Hr` (allowed); a future payroll package reads `Contracts\Hr` only. No new layer, edge or exemption (AC-6).

**Ruling 10: refusals, permissions, audit.**
- `HrRefusal` gains the twenty cases of D-27 (27 → 47).
- `Attendance\Registry\AttendancePermissions`: the ten keys of AC-9, module `hr`, groups `shifts` and `attendance`, the five acts branch-scoped (D-5). `HrServiceProvider::permissionDeclarations()` returns T-038's ten followed by these ten.
- `Attendance\Registry\AttendanceAuditActions::ALL`: built from each handler's `ACTION` constants plus `Days\OvertimeReactor::ACTION_REOPENED`, `ACTION_CANCELLED` and `Payroll\DatabasePayrollAttendance::ACTION_LOCKED`, `ACTION_UNLOCKED` (eighteen). `HrServiceProvider::auditActions()` returns `['hr' => [...HrAuditActions::ALL, ...AttendanceAuditActions::ALL]]`.
- Every attendance handler declares `PERMISSION`; `RecordClockEvent` and `GetClockStatus` also declare `PERMISSION_OTHERS` (Q-5).
- Audit `before`/`after` carry ids, codes, dates, counts and statuses only: no `reason`, `decision_note`, `note` or `changes` payload (corrections show `add_count`, `void_count`), no punch instants on lock rows (AC-73).
- Overtime reactions write their two automatic actions whenever they fire, including during a clock event, a correction approval or a rebuild, with that operation's actor (Q-8).

---

## Approach summary

1. Seven expand-only tenant tables in seven new migration files (catalogue 81 to 87), with the three decimals at the convention's DECIMAL(9,4) (Q-1). No existing table changes. No seed rows.
2. Twenty-nine operations as vertical slices under `packages/hr/src/Attendance/Features/`, each checking its key first (branch-scoped where D-5 says), parsing strictly, and writing in one transaction that opens by locking the subject employee's row exclusively (Ruling 4, the answer to FP-468).
3. Clock events are one slice with a `type`, idempotent by caller id with the check order of Ruling 7; the server clock by default, device time inside two settings' bounds, business date in the branch timezone through a new `BranchTimezones` contract.
4. The day figures, the punch state machine, the overtime reaction and every timezone conversion are pure classes with a table of worked examples; the database code is a thin recompute around them, run in the transaction of every punch and correction, and by the rebuild.
5. Settings are declared by HR, registered by a new organization registry sync (also run at provisioning), validated by organization's existing rules on write, and read through a new `EffectiveSettings` contract with HR's default as the fallback.
6. Payroll reads and locks through `Contracts\Hr\PayrollAttendance`, with a `NoPayrollAttendance` default and a field list pinned in both directions.
7. Attendance gets its own enumerated sweeps (permissions, matrix, audit, lists, scenario, query log, determinism), a host source-rules test, and a held engine test.

## Alternatives rejected

- **A mutex table or a unique "open session" marker** for one open session: an eighth table (AC-1), or impossible on an append-only table.
- **`holdLive` (shared) as the lock:** two shared holders both proceed.
- **Locking the day row:** it does not exist before the first punch, and a session's day differs from the next clock-in's.
- **Four clock slices:** four copies of the same eleven checks; one slice with a `type` (the spec allows either).
- **Attendance slices in `packages/hr/src/Features/`:** every T-038 sweep (matrix, audit list of eighteen, scenario, sentinel, query log) would have to be widened by twenty-nine operations.
- **A registry-seeding migration for the settings:** turns organization's settings tests red outside D-36, and is a backfill file in an all-expand task.
- **HR reading `branches`, `terminals` or `settings` raw (the Sales way):** AC-6 makes the published contracts the boundary.
- **DECIMAL(4,2) / (5,2) as printed in §6.12:** outside the four documented pairs pinned by `TenantDecimalPrecisionTest`.
- **Reading the target row before the permission check** (the Sales `DecideApproval` way): violates "permission first" (T-032 D-24); the caller states the branch instead.
- **Caching settings or timezones:** two tenants share a worker; T-014 Ruling 15 forbids it.

## Files to change / create

`dev` writes every file except `docs/database.md` (step 23, `architect`). `Qa*` files are `qa`-accountable.

### `packages/contracts/src/` (additive)
| Path | What |
|---|---|
| `Access/EmployeeStanding.php`, `Access/EmployeeStandings.php` | Ruling 2 |
| `Organization/BranchTimezones.php`, `Organization/EffectiveSettings.php`, `Organization/SettingDeclaration.php`, `Organization/DeclaresSettings.php`, `Organization/SettingsRegistrySync.php` | Rulings 2, 6 |
| `Hr/PayrollAttendance.php`, `Hr/AttendanceDay.php`, `Hr/AttendanceTotals.php`, `Hr/AttendanceReadiness.php`, `Hr/AttendanceLockResult.php`, `Hr/PayrollAttendanceRefused.php`, `Hr/PayrollAttendanceRefusal.php`, `Hr/NoPayrollAttendance.php` | Ruling 9 |

### `packages/access` (additive)
- `src/Support/DatabaseEmployeeStandings.php`; `src/AccessServiceProvider.php` (one binding).
- Test: `tests/Support/DatabaseEmployeeStandingsTest.php`.

### `packages/organization` (additive)
- `src/Features/SyncSettingsRegistry/{SyncSettingsRegistry,SyncSettingsRegistryHandler,SyncSettingsRegistryResult}.php`; `src/Support/{DatabaseEffectiveSettings,DatabaseBranchTimezones}.php`; `src/OrganizationServiceProvider.php` (three bindings).
- Tests: `tests/Features/SyncSettingsRegistry/SyncSettingsRegistryTest.php`, `tests/Support/{FixtureSettingsProvider,DatabaseEffectiveSettingsTest,DatabaseBranchTimezonesTest}.php`.

### `packages/platform`
- `src/Provisioning/Steps/SeedCore.php`: the `SettingsRegistrySync` dependency and one call after `seedPermissions()`.
- Test: `tests/Provisioning/Steps/SeedCoreSettingsTest.php` (new file; `SeedCoreTest` stays unedited).

### `packages/hr`
| Path | What |
|---|---|
| `src/HrServiceProvider.php` | `implements DeclaresSettings`; binds `PayrollAttendance`; merged permissions and audit actions |
| `src/Exceptions/HrRefusal.php` | +20 cases |
| `src/Support/Authorize.php` | `+ requireAt`, `+ holdsAt` |
| `src/Attendance/Registry/{AttendancePermissions,AttendanceAuditActions}.php` | Ruling 10 |
| `src/Attendance/Settings/{AttendanceSettings,AttendancePolicy,AttendancePolicyReader}.php` | Ruling 6 |
| `src/Attendance/Support/{AttendanceLimits,PunchType,PunchSource,TimeSource,DayStatus,CorrectionStatus,OvertimeStatus,OvertimeType,BreakPolicy,ReviewReason,EventLocation}.php` | closed value sets, one place each; `EventLocation` resolves the permission branch of Ruling 3 |
| `src/Attendance/Rules/{WallClock,PunchSequence,DaySummary,DayInput,DayFigures,Thresholds,OvertimeReaction,ShiftRules,AssignmentRules,CorrectionChanges}.php` | Ruling 8, pure |
| `src/Attendance/Rows/{ShiftRows,AssignmentRows,PunchRows,CorrectionRows,DayRows,OvertimeRows}.php` | gateways; every method locked or named `*Unlocked` (L2) |
| `src/Attendance/Days/{ShiftResolver,DayRecalculator,DayRebuilder,OvertimeReactor,DayFinality}.php` | the recompute glue |
| `src/Attendance/Payroll/DatabasePayrollAttendance.php` | Ruling 9 |
| `src/Attendance/Features/<29 slices>/` | section "Data / API changes" |
| `tests/Attendance/...`, `tests/Contracts/NoPayrollAttendanceTest.php` | section "Test strategy" |

### `modules/host`
| Path | What |
|---|---|
| `database/migrations-tenant/2026_11_29_004101_create_shifts_table.php` … `004107_create_overtime_records_table.php` | seven expand files; no file names its version |
| `database/catalogue/tenant_schema_versions.json` | republished only with `PHP artisan schema:publish --write-fixture` |
| `.env.example` | `APP_REQUIRED_SCHEMA_VERSION` 80 → 87 (equals the catalogue top) |
| `tests/Feature/QaHrAttendanceSourceRulesTest.php`, `tests/Feature/HrAttendanceSettingsWriteTest.php`, `tests/Engine/HrAttendanceEngineTest.php` | steps 21, 5, 22 |
| the predicted-red files | section "Predicted red" |

No change to `composer.json`, `composer.lock`, `deptrac.yaml`, `phpstan.neon.dist`, `bootstrap/providers.php` or `config/hr.php` (page sizes are reused). No file under `modules/host/app/` changes.

## Data / API changes

### Schema (tenant only; seven expand migrations; catalogue 81 to 87)

| Version | File | Table | Keys and indexes |
|---|---|---|---|
| 81 | `2026_11_29_004101_create_shifts_table` | `shifts`: `id`, `code` VARCHAR(20), `name` VARCHAR(150), `start_time` TIME, `end_time` TIME, `crosses_midnight` BOOL, `break_minutes`, `grace_minutes` (unsigned SMALLINT), `half_day_hours`, `full_day_hours` DECIMAL(9,4), `overtime_after_minutes` unsigned SMALLINT NULL, `branch_id` NULL, `is_active` default true, `created_at`, `updated_at`, `deleted_at` NULL | unique `code` (soft-deleted rows included); FK `branch_id` → branches |
| 82 | `004102_create_shift_assignments_table` | `shift_assignments`: `id`, `employee_id`, `shift_id`, `effective_from` DATE, `effective_to` DATE NULL, `weekdays` JSON (validity enforced), `branch_id` NULL, `created_at`, `updated_at` | index (employee_id, effective_from); FKs employees, shifts, branches |
| 83 | `004103_create_attendance_records_table` | `attendance_records`: `id`, `employee_id`, `branch_id`, `type`, `punched_at` DATETIME(3), `business_date` DATE, `source`, `terminal_id` NULL, `time_source`, `is_manual`, `entered_by` NULL, `note` VARCHAR(500) NULL, `created_at` | index (employee_id, business_date), (business_date, branch_id); unique (employee_id, type, punched_at); FKs employees ×2, branches, terminals |
| 84 | `004104_create_attendance_corrections_table` | `attendance_corrections`: spec columns; `changes` JSON (validity enforced), `reason` and `decision_note` VARCHAR(500) | index (employee_id, business_date), (status); FKs employees ×3 (`employee_id`, `requested_by`, `decided_by`), branches |
| 85 | `004105_create_attendance_record_voids_table` | `attendance_record_voids`: `record_id` (primary key), `correction_id`, `voided_by`, `voided_at` | FKs attendance_records, attendance_corrections, employees |
| 86 | `004106_create_attendance_days_table` | `attendance_days`: spec columns; minutes unsigned INT; `is_locked` default false | unique (employee_id, business_date); index (business_date, status), **(locked_ref)** (unlock by reference; an index, not a column); FKs employees, shifts |
| 87 | `004107_create_overtime_records_table` | `overtime_records`: spec columns; `rate_multiplier` DECIMAL(9,4); `note`, `decision_note` VARCHAR(500) | unique (employee_id, business_date, type); FKs employees ×4 (`employee_id`, `approved_by`, `rejected_by`), branches, attendance_days |

- **Foreign keys: 22**, all onto existing or same-batch tables (allowed in expand): eleven onto `employees` (`shift_assignments.employee_id`, `attendance_records.employee_id`, `.entered_by`, `attendance_corrections.employee_id`, `.requested_by`, `.decided_by`, `attendance_record_voids.voided_by`, `attendance_days.employee_id`, `overtime_records.employee_id`, `.approved_by`, `.rejected_by`), five onto `branches` (`shifts`, `shift_assignments`, `attendance_records`, `attendance_corrections`, `overtime_records`), one onto `terminals`, two onto `shifts`, one each onto `attendance_records`, `attendance_corrections`, `attendance_days`. All RESTRICT (the engine default): deleting a referenced employee, shift, branch or terminal row is refused (AC-4).
- Identifiers through `IdentifierColumn` only; instants `dateTime(..., 3)`; enumerations `string(..., 30)`; no native enum, no charset, collation or engine literal; no `down()`; each file declares `@phase expand`.
- **Versions are this branch's.** The tree's sorted file order defines them; the second branch to merge regenerates the catalogue, `.env.example` and the count literals with `schema:publish` and never edits a committed migration.

### The 29 operations (`Attendance/Features/<X>/{X.php, XHandler.php}`, plus `XResult.php` where a shaped result is returned; every command carries `?string $actorId`)

| Area | Slices | `PERMISSION` | Audit |
|---|---|---|---|
| Shifts, write | `CreateShift`, `UpdateShift`, `DeactivateShift`, `ReactivateShift`, `DeleteShift` | `hr.shifts.manage` | `shift_created`, `_updated`, `_deactivated`, `_reactivated`, `_deleted` |
| Shifts, read | `ListShifts`, `GetShift`, `ListShiftAssignments`, `GetShiftForDate` | `hr.shifts.view` | none |
| Assignments, write | `AssignShift`, `EndShiftAssignment`, `DeleteShiftAssignment` | `hr.shifts.assign` | `shift_assigned`, `shift_assignment_ended`, `shift_assignment_deleted` |
| Clock | `RecordClockEvent` | `clock` / `PERMISSION_OTHERS` `clock_others` (branch) | none (D-14); reactions only |
| Clock, read | `GetClockStatus` (own `clock` at branch, other `view`), `ListAttendanceRecords`, `ListOpenSessions` | `hr.attendance.view` | none |
| Corrections | `RequestCorrection`, `CancelCorrection` | `request_corrections` (branch) | `attendance_correction_requested`, `_cancelled` |
| Corrections | `ApproveCorrection`, `RejectCorrection` | `approve_corrections` (branch) | `attendance_correction_approved` (+ reactions), `_rejected` |
| Corrections, read | `ListCorrections`, `GetCorrection` | `hr.attendance.view` | none |
| Days | `RebuildAttendanceDays` | `hr.attendance.recalculate` | reactions only |
| Days, read | `ListAttendanceDays`, `GetAttendanceDay` | `hr.attendance.view` | none |
| Overtime | `ApproveOvertime`, `RejectOvertime` | `approve_overtime` (branch) | `overtime_approved`, `overtime_rejected` |
| Overtime, read | `ListOvertimeRecords`, `GetOvertimeRecord` | `hr.attendance.view` | none |

Payroll lock and unlock write `attendance_days_locked`, `attendance_days_unlocked`; the reactor writes `overtime_reopened`, `overtime_cancelled`. Total eighteen (AC-72). Lists: `ListShifts`, `ListShiftAssignments`, `ListAttendanceRecords`, `ListOpenSessions`, `ListCorrections`, `ListAttendanceDays`, `ListOvertimeRecords` (seven; page size 1 to 200, default 50, `page_size_invalid`, `Cursor` from T-038 with a per-list name, date windows at most 366 days `range_invalid`, reversed `date_order`).

### Config, events, transport

No routes, commands, jobs, events, cache or outbox writes (D-2, D-22). No new dependency.

## Section 4: the pure computations and worked examples

### Day summary algorithm (`DaySummary::compute`)

Input: the effective punches of employee E with `business_date` D (sorted by `punched_at`, then tie rank), the shift in force (or none), the zone of the branch of the day's first punch, `AttendancePolicy`, `now`.
1. Walk the sorted punches: clock_in opens a session; break_start opens a break; break_end closes it; clock_out closes an open break at its own instant (D-10) and closes the session.
2. Every interval is floored to whole seconds (`intdiv(ms, 1000)`). A **closed** session contributes `duration - breaks inside it`; an open session contributes 0, and so do its breaks (Q-13).
3. Policy `deduct_scheduled_when_none`: with a shift in force, `shift.break_minutes > 0` and no recorded break in any closed session, deduct `min(shift.break_minutes × 60, closed-session seconds)` once and add it to the break seconds.
4. `worked_minutes = intdiv(worked_seconds, 60)`, `break_minutes = intdiv(break_seconds, 60)`: floored **once per day**.
5. `first_in` = earliest effective clock_in (open sessions included); `last_out` = latest effective clock_out (a system close included).
6. Late: with a shift and a `first_in`, `start = WallClock::toUtc(D, start_time, zone)`; late = `intdiv(first_in - start, 60 s)` when `first_in > start + grace`, else 0.
7. Early leave: with a shift and a `last_out`, `end = WallClock::toUtc(D (+1 day when crosses_midnight), end_time, zone)`; early = `intdiv(end - last_out, 60 s)` when `last_out < end - grace`, else 0.
8. Thresholds (`Thresholds`): shift: `half = round_half_up(half_day_hours × 60)`, `full` likewise, `overtime_after = overtime_after_minutes` (null = no overtime, D-37); no shift: the three default settings. Hours are parsed to hundredths and computed in integers (`intdiv(h × 60 + 50, 100)`), never floats.
9. Status, first that applies: worked < half → `absent`; worked < full → `half_day`; late > 0 → `late`; else `present`.
10. Overtime: `max(0, worked - overtime_after)`, 0 when `overtime_after` is null.
11. `needs_review = true`, `review_reason = missed_clock_out` exactly when the day holds an open session stale at `now` or a non-voided `system` clock_out; else false and null.

Row existence (Q-9): a row is written for a date with **any punch row** (voided included) and for a past date (≤ UTC date minus two days, ≥ the assignment's `effective_from`) with a shift in force (absent row, rebuild only). An existing row is never deleted (D-29); an all-voided date recomputes to zero figures.

### Worked examples (each becomes a dataset row in `AttendanceDaySummaryTest`)

Shift S1: 09:00–17:00, break 60, grace 10, half 4.00, full 8.00, overtime after 480. Shift S2: 22:00–06:00 (crosses), break 30, grace 5, half 4.00, full 8.00, overtime after 480. Zone `Asia/Colombo` (UTC+05:30) unless stated. Times are local unless marked Z. Policy `recorded_only` unless stated.

| # | Case | Punches | Expected |
|---|---|---|---|
| W1 | on time | S1; in 09:00:00, out 17:00:00 | worked 480, break 0, late 0, early 0, `present`, OT 0 |
| W2 | grace, inside | S1; in 09:10:00, out 17:10:00 | late 0, worked 480, `present` |
| W3 | grace, one second over | S1; in 09:10:01, out 17:20:01 | late 10 (from the start, not from grace), worked 490, `late`, OT 10 |
| W4 | late beats nothing below full | S1; in 09:10:01, out 17:00:00 | worked 469 (28,199 s), late 10, `half_day` (status order) |
| W5 | early, inside | S1; in 09:00, out 16:50:00 | early 0, worked 470, `half_day` |
| W6 | early, one second over | S1; in 09:00, out 16:49:59 | early 10, worked 469 |
| W7 | AC-55 floor once | S1; in 08:00:00, break 12:00:00–12:29:30, out 16:00:30 | session 28,830 s − 1,770 s = 27,060 s → worked 451, break 29, late 0, early 59, `half_day` |
| W8 | split day, floor once | no shift; sessions 08:00:00–08:59:54 and 13:00:00–13:59:54 | 7,188 s → worked 119 (not 118); `absent` (119 < 240) |
| W9 | clock-out during a break | S1; in 09:00, break_start 16:30, out 17:00 (no break_end) | break 30, worked 450, `half_day`; a later break_end is `not_clocked_in` |
| W10 | open session | S1; in 09:00, no out, now 12:00 | worked 0, first_in 09:00, last_out null, late 0, `absent`, needs_review false, final false |
| W11 | night shift across midnight | S2; BD 2026-03-01: in 2026-03-01 22:03 (16:33Z), out 2026-03-02 06:30 (01:00Z) | both punches BD 2026-03-01; worked 507; late 0 (16:33Z ≤ 16:35Z); early 0; `present`; OT 27 |
| W12 | business date boundary | clock_in 2026-03-01T18:30:00Z / 18:29:59Z | BD 2026-03-02 / 2026-03-01; the same instant at a `Europe/London` branch is 2026-03-01; unchanged under two process default zones |
| W13 | null overtime threshold | shift with `overtime_after_minutes` null; worked 700 | OT 0 |
| W14 | no shift, defaults 240/480/480 | worked 239 / 240 / 479 / 480 / 500 | `absent` / `half_day` / `half_day` / `present` / `present`; OT 0/0/0/0/20; late and early 0 |
| W15 | overtime boundary | threshold 480; worked 480 / 481 | OT 0 / 1 |
| W16 | stale boundary | max 16 h; in 2026-03-01T08:00:00Z; now 2026-03-02T00:00:00Z / 2026-03-02T00:01:00Z | not stale (exactly 16 h) / stale → needs_review true |
| W17 | stale then clock-in | as W16 at 00:01Z, then clock_in at 00:01Z | system clock_out at 2026-03-01T08:00:00Z (`source system`, note `missed_clock_out`); BD 2026-03-01: worked 0, first_in = last_out = 08:00Z, `absent`, needs_review true; the new clock_in has BD 2026-03-02 (05:31 local) |
| W18 | correction fixes W17 | void the system clock_out; add clock_out 2026-03-01T16:00:00Z | worked 480, needs_review false |
| W19 | policy deduct, no break | S1; policy `deduct_scheduled_when_none`; in 09:00, out 17:00 | worked 420, break 60, `half_day` |
| W20 | policy deduct, short day | as W19; in 09:00, out 09:40 | deduction capped at 2,400 s: worked 0, break 40 |
| W21 | policy, recorded break | as W19 with a 15-minute break | untouched: worked 465, break 15 |
| W22 | DST, short night | `Europe/London`, S2, BD 2026-03-28 | start 2026-03-28T22:00Z, end 2026-03-29T05:00Z (span 7 h) |
| W23 | DST, long night | `Europe/London`, S2, BD 2026-10-24 | start 2026-10-24T21:00Z, end 2026-10-25T06:00Z (span 9 h) |
| W24 | DST gap | `Europe/London`, wall 01:30 on 2026-03-29 | 2026-03-29T01:00Z (the transition instant, Q-12) |
| W25 | DST fold | `Europe/London`, wall 01:30 on 2026-10-25 | 2026-10-25T00:30Z (the earlier instant) |
| W26 | status with late | S1; in 09:12, out 17:12 | worked 480, late 12, `late` |
| W27 | absent-row cutoff | Mon–Fri assignment from 2026-03-02; no punches; rebuild 2026-03-01..2026-03-10 at now 2026-03-10T03:00Z | absent rows 2026-03-02..2026-03-06 only (03-07, 03-08 rest days; 03-09, 03-10 after the cutoff 2026-03-08; 03-01 before `effective_from`) |
| W28 | thresholds rounding | half_day_hours 4.01 | half threshold 241 minutes |

`PunchSequence` examples (`AttendancePunchSequenceTest`): each AC-31 refusal and its single correcting punch; a device clock_out inserted before its clock_in is `sequence_invalid`, then accepted once the clock_in exists; tie order at one instant (clock_in, break_start, break_end, clock_out) accepted; a lone clock_in inserted before an existing completed session is `sequence_invalid` (Q-6); a session one minute under / over `max_session_hours` for a server-timed clock_out (accepted / `session_stale`).

### Overtime reaction (`OvertimeReaction::decide`; `AttendanceOvertimeReactionTest`)

| Existing row | New minutes | Result | Audit |
|---|---|---|---|
| none | 0 | nothing | none |
| none | > 0 | create `pending`, minutes, multiplier snapshot now, `branch_id` of the first punch, `attendance_day_id` | none |
| `pending`, m | m | untouched | none |
| `pending`, m | n > 0, n ≠ m | minutes n (multiplier kept) | none |
| `pending` | 0 | `cancelled`, minutes 0 | none |
| `approved`, m | m | untouched (status, decision, multiplier) | none |
| `approved`, m | n > 0, n ≠ m | `pending`, minutes n, fresh multiplier, `approved_*`, `rejected_*`, `decision_note` cleared | `overtime_reopened` |
| `approved` | 0 | `cancelled`, minutes 0, decision columns cleared | `overtime_cancelled` |
| `rejected`, m | m | untouched | none |
| `rejected`, m | n > 0, n ≠ m | `pending`, n, fresh multiplier, decision cleared | `overtime_reopened` |
| `rejected` | 0 | `cancelled`, minutes 0 | none |
| `cancelled` | 0 | untouched | none |
| `cancelled` | n > 0 | `pending`, n, fresh multiplier | none |
| any, day locked | any | untouched | none |

The multiplier is stored as the setting formatted to four decimals (`"1.5000"`). A correction removing 30 of 60 minutes reopens an approved record at 30; one that leaves the minutes reopens nothing (AC-65 controls).

## Implementation steps

Rules carried from T-038 §6: red-first by fixture or omission; unique test basenames (prefix `Attendance` or `HrAttendance`); **no test spawns a child process** (if one ever must, register its file in `toolchainGroupFiles()` in `modules/host/tests/Helpers.php` in the same commit); each mutation is run once, reverted, and its red-then-green counts recorded in `dev`'s hand-back; after any step that edits a predicted-red file, compare the red list with the "Predicted red" table and stop on anything else. **Within a chunk `dev` runs the targeted Pest files plus `COMPOSER lint`, `COMPOSER stan`, `COMPOSER deptrac`. `lead` schedules `composer check`** (end of chunks C and F at minimum). `composer test:fast` is never the gate.

### Chunk A: schema, contracts, settings, registries

- [x] **Step 0: verify the base. STOP on any difference.** Tree top 80 (`003804`), `.env.example` 80, `tenantTreeTables()` 73, the literals of every predicted-red row, the contracts of 0.1, and that no other branch has landed tenant migrations since `0db7cee`. Get `ba`'s answers to **Q-1 and Q-3** before step 1 (they decide what step 1 and step 5 turn red). *(No AC.)*
- [x] **Step 1: the seven migrations** (`modules/host/database/migrations-tenant/2026_11_29_00410[1-7]_*.php`) and `packages/hr/tests/Attendance/Schema/{AttendanceTenantSchemaTest,AttendanceMigrationCatalogueTest,AttendanceWidthsTest}.php`.
  - Exact sorted column lists per table, and the absent columns by name (`geo`, `photo_path`, `device_ref`, `leave_request_id`, `holiday_id`, `workflow_instance_id`, `payslip_id`, `tenant_id`) (AC-1, AC-2).
  - The 22 keys each bite (a missing target refused, a real one accepted) and RESTRICT deletes of employee, shift, branch and terminal rows are refused; the three unique keys refuse a second identical row and accept a different one (AC-4).
  - `employees`, `employee_profiles`, `branches`, `terminals`, `settings` columns unchanged, row hash unchanged, zero rows in every new table, a second run applies nothing (AC-1, AC-76).
  - `SourceRules::inspect()` reports nothing for each file; each is `@phase expand`; no `down()` (AC-3).
  - Widths equal `AttendanceLimits` constants; red-first with a fixture `string('code', 21)`.
  - Republish: `PHP artisan schema:publish --write-fixture` (never by hand); `.env.example` 80 → 87; then the schema rows of "Predicted red" (rows 1 to 6). The catalogue test: seven expand rows, `is_destructive` false, versions 81 to 87, fixture equals tree, earlier checksums unchanged, `APP_REQUIRED_SCHEMA_VERSION` equals the top (AC-3).
  - Test: `PEST ../../packages/hr/tests/Attendance/Schema ../../packages/hr/tests/Schema tests/Feature/MigrationTreeDisciplineTest.php tests/Feature/IdempotencyKeysSchemaTest.php tests/Feature/TenantBaselineBuildsTest.php tests/Feature/QaAccessCloseOutSweepsTest.php tests/Feature/QaAccessSchemaShapeTest.php tests/Feature/SchemaCataloguePublishTest.php tests/Feature/TenantDecimalPrecisionTest.php`
  - *(AC-1 stand-in, AC-2 source, AC-3, AC-4, AC-7 schema rows, AC-76.)*
- [x] **Step 2: the contracts** (all files of "Files to change", contracts table). `packages/hr/tests/Contracts/NoPayrollAttendanceTest.php` (each question answers nothing: empty list, zero totals with the four status keys, `ready` true, lock `(0, 0)`, unlock 0) and `packages/hr/tests/Attendance/Payroll/AttendancePayrollShapeTest.php` (the `AttendanceDay` constructor parameter names equal the sixteen, in both directions; mutation: add a seventeenth parameter in a scratch copy, red). `SettingDeclaration` refuses an empty key or a type outside the five. Test: `PEST ../../packages/hr/tests/Contracts ../../packages/hr/tests/Attendance/Payroll` *(AC-67 shape, AC-71.)*
- [x] **Step 3: access `DatabaseEmployeeStandings`** and binding. Test `packages/access/tests/Support/DatabaseEmployeeStandingsTest.php`: unknown, soft-deleted (unknown), suspended (`not_acting`), `active` and `probation` (`acting`); a substituted `EmployeeStatus` policy changes the answer; `lockStandingOf` throws outside a transaction and issues a `for update` read on the builder seam (observed through a query listener on a recording grammar, as `holdLive`'s test does). Test: `PEST ../../packages/access/tests/Support/DatabaseEmployeeStandingsTest.php` *(AC-29 enabler, Ruling 4.)*
- [x] **Step 4: organization: registry sync, effective settings, timezones; `seed_core`.**
  - `SyncSettingsRegistryTest` with `FixtureSettingsProvider`: inserts missing keys; a second run changes nothing; a changed default updates the owning module's row; a key owned by another module is refused and left; a declaration whose default fails its own rules is refused; nothing is deleted.
  - `DatabaseEffectiveSettingsTest`: terminal, branch, company, default order; an unregistered key omitted; a secret key omitted; tenant A and B each answer their own (AC-2 control).
  - `DatabaseBranchTimezonesTest`: live branches only; soft-deleted omitted.
  - `SeedCoreSettingsTest`: a provisioned fixture tenant holds HR's eight registry rows; `SeedCoreTest` unedited and green.
  - Test: `PEST ../../packages/organization/tests/Features/SyncSettingsRegistry ../../packages/organization/tests/Support/DatabaseEffectiveSettingsTest.php ../../packages/organization/tests/Support/DatabaseBranchTimezonesTest.php ../../packages/platform/tests/Provisioning/Steps ../../packages/organization/tests/Features/ListEffectiveSettings ../../packages/organization/tests/Features/ListTerminalSettings`
  - *(AC-12 mechanism, AC-13 enabler, open question 1.)*
- [x] **Step 5: HR registries and settings declaration.** `AttendancePermissions`, `AttendanceAuditActions` (grows with each slice), `AttendanceSettings`, `AttendancePolicy`, `AttendancePolicyReader`, `HrRefusal` +20, `Authorize::requireAt`/`holdsAt`, provider wiring.
  - `packages/hr/tests/Attendance/Registry/AttendanceRegistrySyncTest.php`: the ten keys, groups, descriptions, and exactly the five branch-scoped; the registry sync inserts them, the owner holds all ten, owner holders are bumped in the same transaction, a second sync changes nothing, a custom-role holder is not bumped (AC-9).
  - `packages/hr/tests/Attendance/Settings/AttendancePolicyReaderTest.php`: branch beats company beats default; clearing the branch value falls back; with no registry row HR's default applies; an out-of-range stored value fails closed naming the key, not the value (AC-13).
  - `modules/host/tests/Feature/HrAttendanceSettingsWriteTest.php`: after the sync, `SetSetting` refuses one beyond each end of each range and accepts each end (AC-12 write half).
  - Widen rows 7 to 10 of "Predicted red".
  - Test: `PEST ../../packages/hr/tests/Attendance/Registry ../../packages/hr/tests/Attendance/Settings ../../packages/hr/tests/Support/HrRefusalTest.php ../../packages/hr/tests/Features/HrRegistrySyncTest.php tests/Feature/HrAttendanceSettingsWriteTest.php tests/Feature/QaAccessHttpSurfaceTest.php ../../packages/access/tests/Support/AuditCatalogueTest.php`
  - *(AC-9, AC-12 write half, AC-13, AC-7 rows.)* **End of chunk A: lint, stan, deptrac and the step 1 to 5 targets green.**

### Chunk B: the pure core

- [x] **Step 6: value sets, `AttendanceLimits`, `WallClock`, `EventLocation`.** `AttendanceWallClockTest`: W12, W22 to W25 and a run under two process default zones (`date_default_timezone_set` in-process, restored in `finally`); an unknown zone is a `LogicException`. `AttendanceEventLocationTest`: the branch asked per Ruling 3 for each source, including a malformed `branch_id` (none). Test: `PEST ../../packages/hr/tests/Attendance/Rules` *(AC-34, AC-60 DST, AC-11 location half.)*
- [x] **Step 7: `PunchSequence`.** `AttendancePunchSequenceTest` (section 4 list), each AC-31 refusal with its correcting punch, the ties, insertion, stale boundaries, the system-close schedule. **Mutation M1:** judge only the tail for an insertion (the clock_out-first row goes red). *(AC-31, AC-32, AC-35, AC-36 logic, AC-44, AC-45.)*
- [x] **Step 8: `DaySummary`, `Thresholds`, `OvertimeReaction`.** `AttendanceDaySummaryTest` (W1 to W28 except the rebuild-only W27, which step 17 proves), `AttendanceOvertimeReactionTest` (the table). **Mutations:** M2 floor per session (W8 goes red); M3 measure late from `start + grace` (W3 goes red); M4 deduct the policy break when a break was recorded (W21 goes red). *(AC-46, AC-55 to AC-60, AC-63, AC-65 logic.)*
- [x] **Step 9: `ShiftRules`, `AssignmentRules`, `CorrectionChanges`.** AC-15 datasets (code `fin-01` → `FIN-01`, `FIN 01` and `.AB` refused, 20/21 characters, `24:00`, `7:5`, seconds refused, equal start and end refused, break 0 and 480 boundaries and break not less than the span, grace 120/121, hours with three decimals refused, `half < full`, overtime 1440/1441, supplied `crosses_midnight`/`is_active`/`id` refused); AC-16 spans; AC-21 dates (`2024-02-29` accepted, `2025-02-30` refused), weekdays empty, duplicate, 0, 8, `"1"` refused; AC-22 overlap (same dates disjoint weekdays accepted, adjacent dates accepted, open-ended extends); AC-47/AC-48 change parsing (1 and 10 items accepted, 11 refused, unknown op or key, a non-`Z` instant) and the resulting-sequence check (a missing clock_out added to an open session valid, a second clock_in while open `sequence_invalid`, a duplicate add `duplicate_punch`, 50-punch limit, an add whose business date is not the correction's `validation`, Q-10). Test: `PEST ../../packages/hr/tests/Attendance/Rules` *(AC-15, AC-16, AC-21, AC-22, AC-47, AC-48 logic.)* **End of chunk B: lint, stan, deptrac, `packages/hr/tests/Attendance` green.**

### Chunk C: shifts and assignments on the database

- [x] **Step 10: instruments.** `tests/Attendance/Support/{AttendanceSeed,AttendanceOperations,AttendanceMatrix,AttendanceScenario,AttendanceQueryLog}.php` (`AttendanceOperations::all()` reads `src/Attendance/Features/*` with reflection on `PERMISSION`, `PERMISSION_OTHERS`, `ACTION*`; `AttendanceSeed` registers the twenty HR keys, branch-scoped grants through `AccessSeed::assign(..., $branchId)`, syncs the settings registry through `SettingsRegistrySync`, seeds branches with zones and terminals). `AttendanceOperationsSweepTest` (AC-10: prints each operation with its key or keys; every key registered; one per case; mutations: a scratch slice with no key and one naming `hr.nope.view` are reported; the contract methods listed separately). `AttendanceAuthorizationMatrixTest` (grows per slice; AC-11: every key but the slice's own → `not_permitted`, no statement on an attendance table, no audit row; only its own key → not `not_permitted`; branch-scoped cells at X and Y and with no branch; a platform staff user with no employee refused; matrix keys equal the directory). **Mutation M5:** move `requireAt` after the replay lookup (the "no statement" cell goes red). Test: `PEST ../../packages/hr/tests/Attendance/Features/AttendanceOperationsSweepTest.php ../../packages/hr/tests/Attendance/Features/AttendanceAuthorizationMatrixTest.php` *(AC-10, AC-11.)*
- [x] **Step 11: shift slices** (`CreateShift`, `UpdateShift`, `DeactivateShift`, `ReactivateShift`, `DeleteShift`, `ListShifts`, `GetShift`), one test folder each. AC-14 (no shift after migration; one `shift_created`); AC-15 end to end incl. `code_in_use` from a soft-deleted holder and the unique backstop, branch unknown / inactive / reactivated; AC-17 (merged-result validation, re-derived `crosses_midnight`, `not_updatable_here` for `code`, `is_active`, `id`, `deleted_at`, `crosses_midnight`, a no-change update writes no audit row and keeps `updated_at`); AC-18; AC-19 (`in_use` from a live assignment, an ended one, a day row; a deactivated shift with references refused; success otherwise, code still reserved, `not_found` after); AC-20 (order, filters, paging, `page_size_invalid`, `cursor_invalid`, detail with live-assignment count). Forced-failure seam: neither the change nor the audit row persists (AC-73). Test: `PEST ../../packages/hr/tests/Attendance/Features/CreateShift ...` (each folder) *(AC-14 to AC-20.)*
- [x] **Step 12: assignment slices** (`AssignShift`, `EndShiftAssignment`, `DeleteShiftAssignment`, `ListShiftAssignments`, `GetShiftForDate`). AC-21 (no profile needed, a suspended employee may be rostered, refusals), AC-22 through the handler (the overlap read runs under the employee lock), AC-23 (branch consistency, shift deactivated after assignment stays in force), AC-24, AC-25 (`in_use` while a day row of that employee and shift lies in the range and weekdays; fixture removal then success), AC-26 (Monday–Friday answers "no shift" on Saturday; day before `effective_from`, day after `effective_to`). **Gate: `lead` schedules `composer check`.** *(AC-21 to AC-26.)*

### Chunk D: clock events

- [x] **Step 13: gateways and the recompute.** `PunchRows`, `DayRows`, `OvertimeRows`, `CorrectionRows`, `ShiftResolver`, `DayRecalculator` (punches → `DaySummary` → day upsert → `OvertimeReactor`), `DayFinality`. `AttendanceDayRecalculatorTest`: W1, W7, W11, W17 through the database; a locked day is never written; `recalculated_at` is the clock. Widen predicted-red row 11 (`QaHrSourceRulesTest:572`) by the six new `*Rows` classes. Test: `PEST ../../packages/hr/tests/Attendance/Days tests/Feature/QaHrSourceRulesTest.php` *(AC-55 to AC-60 database half.)*
- [x] **Step 14: `RecordClockEvent`.** One test folder with files per concern (unique basenames: `RecordClockEventBasicsTest`, `...OrderTest`, `...ReplayTest`, `...TimeTest`, `...StaleTest`, `...AtomicityTest`):
  - AC-27: one request violating each adjacent pair returns the earlier reason (permission/shape, shape/replay, replay/employee, employee/acting, acting/branch, branch/time, time/locked, locked/limit, limit/sequence, sequence/duplicate);
  - AC-28 fields, `replayed = false`, no `audit_logs` row; AC-29 who clocks whom; AC-30 sources and terminals (moved terminal records the new branch; revoked refused); AC-32; AC-33 skew and age boundaries (exactly at the limit accepted, one second beyond refused; moving a setting moves the limit); AC-34; AC-35 batches; AC-36 (system close fields, needs_review, not-stale never closed); AC-37 (two and ten sends leave one row; a replay after lock, void, status change and later punches still answers; never resurrects); AC-38 (`replay_conflict` leaves the row, `duplicate_punch` against a voided punch, 49th and 50th accepted and 51st refused); AC-39; AC-40 (a throwing seam after the punch insert leaves neither punch nor day; control persists both).
  - **Mutations:** M6 replay lookup after the employee check (the status-change replay row goes red); M7 stale measured against `now` for device events (the offline-sync row goes red); M8 skip the day recompute (the AC-40 control goes red).
  - Test: `PEST ../../packages/hr/tests/Attendance/Features/RecordClockEvent`
  - *(AC-27 to AC-40, AC-44, AC-45 end to end.)*
- [x] **Step 15: `GetClockStatus`, `ListAttendanceRecords`, `ListOpenSessions`.** AC-41 (states, own needs `clock` at the branch asked, other needs `view`), AC-42 (order and ties, voided shown and flagged with `voided_at` and the correction id, 366/367 days, reversed `date_order`), AC-53 report (`stale_only`, `branch_id`, order). *(AC-41, AC-42, AC-53 report.)* **End of chunk D: lint, stan, deptrac, `packages/hr/tests/Attendance` green.**

### Chunk E: corrections, rebuild, overtime decisions, day reads

- [x] **Step 16: corrections** (`RequestCorrection`, `CancelCorrection`, `ApproveCorrection`, `RejectCorrection`, `ListCorrections`, `GetCorrection`). AC-47 (fields, refusals, `validation` naming the item for a foreign or voided record, `time_in_future`, `day_locked`, the requester may be the employee); AC-48 at request and approval (two conflicting pending requests both accepted, the second approval `sequence_invalid` and still pending); AC-49 (`self_approval` for requester and subject, third person succeeds, holder at another branch `not_permitted`, `not_pending`); AC-50 effect (manual punch fields, void rows, recompute, one audit row, punch list shows both); AC-51; AC-52; AC-53 fix (W18; the session leaves the report); AC-54; AC-73 (no reason or changes in audit rows; forced failure persists nothing). *(AC-47 to AC-54.)*
- [x] **Step 17: `RebuildAttendanceDays`, `ListAttendanceDays`, `GetAttendanceDay`.** AC-58 absent rows (W27), AC-61 (range and list bounds, locked days skipped and counted, idempotent second run, a shift threshold edit followed by unlocked days and not locked ones), AC-66 day reads with `final`. *(AC-58, AC-61, AC-66 days.)*
- [x] **Step 18: overtime** (`ApproveOvertime`, `RejectOvertime`, `ListOvertimeRecords`, `GetOvertimeRecord`). AC-63 end to end (snapshot, a later setting change leaves it, a later row gets the new value), AC-64 (`self_approval`, `not_pending`, `day_locked`, approval changes neither minutes nor multiplier, other branch `not_permitted`), AC-65 through corrections (reopen at 30, untouched), AC-66 lists. **Gate: `lead` schedules `composer check` if chunk E is committed separately.** *(AC-63 to AC-66.)*

### Chunk F: payroll contract, sweeps, source rules, engine, documents

- [x] **Step 19: `DatabasePayrollAttendance`** and its binding. `packages/hr/tests/Attendance/Payroll/AttendancePayrollTest.php`: AC-67 values equal the stored day; no punch, note or reason in any value; AC-68 (only approved overtime payable, flags never dropped, approving moves 0 to payable and nothing else); AC-69 (counts, one pending overtime blocks the whole lock and nothing is locked, then succeeds; same reference no-op, different reference `day_locked`; one audit row with reference and counts); AC-70 (unlock, unknown `not_found`, a locked day then refuses events, corrections and overtime decisions, and the rebuild skips it); 366/367 days and 500/501 employees `range_invalid`. *(AC-67 to AC-70.)*
- [x] **Step 20: the sweeps.** `AttendanceAuditSweepTest` (AC-72: each operation run once in its success shape writes one action of the eighteen or none; `AttendanceAuditActions::ALL` equals the spec's eighteen, printed; mutation: a scratch handler writing `attendance_xyz` is refused by the writer). `AttendanceListsSweepTest` (AC-75: the seven lists enumerated and printed; 0 and 201, a malformed and a foreign cursor, 367 days). `AttendanceScenarioTest` (every operation has a success and a refusal path; mutation: a scratch slice with no script is reported) and over that scenario `AttendanceQueryLogTest`: AC-2 (no tenant predicate on an attendance table; no statement naming an attendance table from a non-HR frame; no `employees` statement from an HR frame, the `DatabaseEmployeeStandings` statements attributed to access; no master write; fixtures A and B with the same ids, settings and zones are A's own), AC-5 (only `insert` and `select` on `attendance_records` and `attendance_record_voids`, statements printed and non-empty; mutation: a scratch update is reported), AC-74 (no `access_log` row, `perm_version` and a hash of `employees` and `employee_profiles` unchanged). `AttendanceDeterminismTest` (AC-62: a scripted month with two shifts, a night shift, a split day, a missed clock-out and a correction; every day deleted and rebuilt equals the original except `id` and `recalculated_at`; days printed; mutation: a rebuild reading a column of the old row is reported). *(AC-2, AC-5, AC-62, AC-72, AC-74, AC-75.)*
- [x] **Step 21: `modules/host/tests/Feature/QaHrAttendanceSourceRulesTest.php`.** Scope proof (the files each rule looks at, printed). Rules: every write handler under `Attendance/Features` calls `requireAt` or `require` as its first statement and opens its transaction with `lockStandingOf` before any `*Rows` call; write handlers have no terminal read of their own; no numeric literal of 2 or more in `Attendance/Features/**` (AC-12; mutation: a scratch literal `1.5` is reported); no table name `employees`, `branches`, `terminals`, `settings`, `settings_registry` in `packages/hr/src/Attendance`; no attendance table name in the `src` of any other package; no `update(`/`delete(` chained on `attendance_records` or `attendance_record_voids`; no `date_default_timezone_get`, `date(` or `new DateTime(` without an explicit zone in `Attendance/`; contracts in `Contracts/Hr` and `Contracts/Organization` pure. Red-first for each rule with a planted file, deleted after. *(AC-6 construction, AC-12 scan, AC-5 construction.)*
- [x] **Step 22: `modules/host/tests/Engine/HrAttendanceEngineTest.php`** (database `flexipos_t8test_t041_tenant`, created and dropped by **exact name** through `EngineDatabase`, never a `LIKE` sweep). Under the hold only the "refuses to reach the engine" case runs. Written in the T-038 two-session shape: AC-1 live listing; AC-3 `information_schema` types (CHAR(26) `ascii_bin`, DATETIME(3), TIME, DECIMAL(9,4)); AC-4 two-engine comparison; AC-22 two overlapping assignments; AC-43 two clock-ins (one `already_clocked_in`), two sends of one id (one row, one replay), a clock event against a correction approval and against a payroll lock on the same day; the docblock states that no attendance guard relies on a gap lock (FP-468). *(Every `[ENGINE]` clause; NOT VERIFIED under ENGINE_HOLD.)*
- [x] **Step 23 (`architect`): `docs/database.md` §6.12.** Insert the "As built (T-041)" text of the next section after the "As built (T-038)" paragraph, describing and never quoting retired vocabulary. *(D-1.)*
- [ ] **Step 24: final.** `lead` runs `COMPOSER check` from `modules/host`, with counts and `test` seconds compared with step 0. *(AC-8.)*
  - *Note (2026-11-30):* the full gate ran at `ebe1dc5` and reported 12 failed tests: nine environment-only, the baseline sweep, and two defects (QA BUG-1 and BUG-2) since fixed in `c3716f0`. Those fixes were verified by targeted runs only; the full gate has not been re-run after them, so this step stays open.

## Built as (2026-11-30, `architect`, steps 0 to 23)

Read against commits `6f670b1`, `906f639`, `0fdff40` and the three developer hand-over notes; each line below was checked in the code named.

**Deviations from the plan as written**
1. **An unpredicted red row.** `packages/hr/tests/Contracts/HrContractShapesTest.php` pins the HR contract file count; it went from 11 to 19 and its allowed-import list gained `RuntimeException` (for `PayrollAttendanceRefused`, the same base the other contract refusals use). It was not in "Predicted red"; it is the HR contract inventory and falls under D-36 by kind.
2. **More pure-core and support classes than the files table lists.** `Rules/` also holds `AssignmentInput`, `AssignmentSpan`, `ClockEventInput`, `CorrectionChange`, `CorrectionDay`, `OvertimeState`, `Punch`, `Reaction`, `ReactionAudit`, `ReactionKind`, `SequenceDecision`, `ShiftInput`, `ShiftTerms` (all pure values or parsers). `Support/` adds `AttendanceClock`, `BranchReferences`, `ClockState`, `DateWindow`, `DecisionNote`, `EmployeeLocks` (the ascending-order lock of Ruling 4), `StatedBranch`; `Days/` adds `DayContext`, `DayOutcome`, `DayReads`, `DayReadSession`, `OpenSession`, `RebuildCounts`, `ResolvedShift`. No new layer or dependency.
3. **AC-35 reading.** A clock-out that sorts last with no effective punch before it is refused `not_clocked_in` (the specific AC-31 reason), not `sequence_invalid`; a clock-out that sorts before an existing later session is `sequence_invalid` (`AttendancePunchSequenceTest`).
4. **A rejected overtime record cancelled at 0 minutes keeps its rejected fields** (`rejected_by`, `rejected_at`, `decision_note`); only the approved-to-cancelled and the reopen and revive reactions clear the decision (`OvertimeReaction`, `OvertimeReactor`).
5. **Registry sync refuses a key two providers declare differently** and writes neither declaration (`SyncSettingsRegistryHandler::declarations`), beyond the plan's other-module and self-contradicting refusals.
6. **Id-keyed write handlers read the row once, unlocked, before the transaction** to learn the employee to lock (approve, reject and cancel correction; approve and reject overtime; end and delete assignment), then lock the employees and re-read the row `ForUpdate`. The employee and requester of those rows never change, so the discovery read cannot name the wrong lock. Payroll unlock works the same way (see residual (b)).
7. **The candidate punch is inserted before the system close** of a stale session (Ruling 7 step 8 said the close first), so a unique violation on the caller's own id leaves nothing written by this request.
8. **A clock-in over a stale session is refused `day_locked` when the stale session's own business date is locked**, checked under `DayRows::forUpdate` before any insert.
9. **The void insert is `PunchRows::insertCancellation`**: `AttendancePunchRowsTest` forbids a public `PunchRows` method whose name contains the word void.
10. **A correction for a business date after the branch's current date is `validation`** on `business_date` (checked before the transaction), separate from the per-item `time_in_future`.
11. **`GetAttendanceDay` is keyed by the day row's id**, not by employee and date.
12. **List date windows are optional** (`DateWindow::of`): none, one end or both; the 366-day bound and `date_order` apply only when both ends are given.
13. **The `needs_review` list filter is applied to the effective flag** (stored flag or a live open session stale now), not to the stored column alone (`ListAttendanceDaysHandler`).
14. **A payroll lock that changes nothing writes no audit row** (every day already locked under the same reference).
15. **Approving a correction whose employee has been soft-deleted is `not_found`**: the locked standing answers unknown for a soft-deleted row.
16. **The §6.12 text applied at step 23 is the plan's text in the next section with these corrections, found by checking it against the code** (`docs/database.md` holds the applied version): the code stays reserved by a soft-deleted shift; weekdays default to all seven; the multiplier is also re-snapshotted on a revive; the employee-row lock is stated for punch, correction, day, overtime and assignment writes (shift writes lock the shift row); the lock's conditions add missing rostered days, the two-day settle rule and another reference's lock; unlock is mentioned. `docs/architecture.md` needed no change (the HR row stays true).

**Residuals raised by the last developer, ruled**
- **(a) A correction's added punches are ordered only within their business date. Ruling: fix needed before QA.** `CorrectionChanges::apply` judges the date's effective punches plus the adds, so an added clock-out or break placed after the next date's clock-in, or an added clock-in placed before the previous date's last punch (a night session ending on this date), passes and leaves two sessions overlapping. That double-counts worked minutes and breaks the invariant the clock event's two-neighbour check rests on (Ruling 8: the existing sequence is valid). Fix: `PunchRows` gains two `Shared` reads, the employee's latest effective punch on an earlier business date and earliest effective punch on a later business date; `correctionDayShared` passes both into `CorrectionDay` (nullable); `apply` refuses `sequence_invalid` when the first punch of the resulting sequence does not sort strictly after the earlier one, or the last does not sort strictly before the later one, using `Punch::compare` (tie order counts). Applies at request and at approval, inside the existing transactions after the employee lock (lock order unchanged: employees, day, punches). Tests in `AttendanceCorrectionChangesTest` and both correction slice folders: an added clock-out after the next date's clock-in refused, one millisecond before it accepted; an added clock-in before the previous night session's clock-out refused; one pending request approved after the next date gained a clock-in is refused and stays pending.
- **(b) Payroll unlock can clear a day whose employee it has not locked. Ruling: fix needed; one line.** A same-reference lock committed for a new employee between the discovery read and the transaction is picked up by `DayRows::byReferenceForUpdate`, written without that employee's row held (Ruling 4's invariant), and missing from the audit row's `employee_count`. Fix: scope the locked read to the discovered set, `byReferenceForUpdate($reference, $carrying)` adding `whereIn('employee_id', ...)`. The result is then the unlock serialised before the concurrent lock: the late employee's days stay locked under the reference and a second unlock clears them. Locking the extra ids late instead would break the ascending order. Test in `AttendancePayrollTest`: a decorated `DayRows` whose discovery call then locks a second employee under the same reference; the unlock clears the first employee's days only, reports `employee_count` 1, and a second unlock clears the second.

**Conformance with Rulings 4 and 7 (read from `0b71e4f` to HEAD)**
- Ruling 4 says every attendance-table read inside a write transaction locks. Built: `ShiftResolver` and `DayRebuilder::rosteredDates` read assignments `*Unlocked`, and `DayFinality` (used by payroll readiness inside the lock transaction) reads punches `*Unlocked`. All run after the employee lock, so on InnoDB the first plain read takes its snapshot after the lock is held, and no writer of those rows can commit meanwhile. Correct by that argument, but not as written; NOT VERIFIED on an engine.
- Ruling 7 step 8's unique-violation fallback re-reads the winner with `byIdUnlocked`, not `byIdShared`. It works only because every earlier read in that transaction is a locking one. Prefer `byIdShared`.
- The stale session's locked-day check (deviation 8) runs after the unique-key pre-check, so a request failing both answers `duplicate_punch`, not `day_locked`, against AC-27's locked-before-duplicate order. Edge case; move the check up to just after step 7.4 if QA wants the strict order.
- Payroll lock checks `day_locked` (another reference) before `not_ready`; the plan names both but no order. It also locks the actor's row with the listed employees, which is harmless.
- Everything else is built as written: permission first, then shape, replay, employee, acting, branch and terminal, settings and time, then in the transaction lock, replay again, locked day, punch limit (voided rows counted, system close exempt), sequence, unique key, inserts and recompute, `attempts: 2` everywhere; the lock sequences of the Ruling 4 table for clock, request, approve, reject and cancel correction, overtime decisions, rebuild, assignments and shifts.

### After review and QA (2026-11-30, `architect`)

Review fixes in `ebe1dc5`, QA fixes in `c3716f0`; each line checked in the code named.
- **R-1:** a correction is judged, at request and at approval, against the employee's effective punches on neighbouring dates as well as its own date (`CorrectionChanges::assertBetweenNeighbours`, fed by `CorrectionDay`); this is residual (a) above, built.
- **W-1:** a new expand migration `2026_11_29_004108` adds an index on `attendance_records (employee_id, punched_at)`, tenant catalogue version 88; the shipped table migration was not edited. Plan shape NOT VERIFIED on an engine.
- **W-2:** a soft-deleted branch still answers its timezone (`DatabaseBranchTimezones`, contract docblock in `BranchTimezones`); a missing row or an invalid zone still fails closed.
- **W-3:** payroll unlock clears only the employees it found and locked (`DayRows::byReferenceForUpdate($reference, $carrying)`); this is residual (b) above, built.
- **W-5:** the source rule for the one discovery read before the employee lock now expands private helpers, keys its exemptions by type and method, and limits the lock pattern to the employee-lock helpers, with planted controls (`QaHrAttendanceSourceRulesTest`).
- **Conformance point 1:** the duplicate-punch fallback re-reads the winning row under a shared lock.
- **Conformance point 2:** the locked-day refusal for a stale session now comes before the duplicate refusal (AC-27 order).
- **S-1:** a comment corrected (an unknown id is not found; a row at another branch is not permitted).
- **S-3:** an overtime record takes the day's current branch on reopen and on revive (`OvertimeReactor`).
- **S-4:** the payroll lock and unlock actor must name a live employee, checked before any lock is taken (`DatabasePayrollAttendance::actor`).
- **S-7:** shift and assignment handlers normalise the actor and read the clock once.
- **QA BUG-1:** the system close of a stale session is written at the session's clock-in instant, or at the first free millisecond after it, within one second, when a row such as a voided earlier close holds that unique key (`RecordClockEventHandler::closeInstant`); a clock-in after a voided system close is no longer refused.
- **QA BUG-2:** the written-tables assertion of `AttendanceQueryLogTest` checks one table per assertion.
- **Not changed:** W-4 (see the note under the Ruling 4 table; FP-527).

## `docs/database.md` §6.12 as-built text (applied at step 23)

> #### As built (T-041)
> Attendance is built in the HR package as seven tenant tables. `shifts`, `shift_assignments`, `attendance_records`, `attendance_days` and `overtime_records` follow the rows above with these differences. `shifts.half_day_hours`, `shifts.full_day_hours` and `overtime_records.rate_multiplier` are DECIMAL(9,4), the rate precision of section 3, rather than the narrower precisions printed above; inputs are still limited to two decimals. `shifts.overtime_after_minutes` is nullable and a null value means the shift accrues no overtime; `crosses_midnight` is derived from the times and never supplied. `shift_assignments.weekdays` is a non-empty list of ISO weekdays (Monday is 1), and one employee's assignments never share a date and a weekday. `attendance_records` adds `time_source` (server, device, correction) and builds neither the biometric device reference, the geolocation nor the photo path. A caller may send only the sources pos_terminal, web and mobile; the system alone writes manual (an approved correction) and system (the automatic close of a stale session, placed at that session's clock-in instant so it adds no worked time); the biometric and import sources are reserved. Punches are append-only: no operation updates or deletes one, and a punch carries a caller-supplied identifier that makes a retried event idempotent. A new table `attendance_record_voids` (`record_id` as primary key and foreign key, `correction_id`, `voided_by`, `voided_at`) cancels a punch by pointing at it. A new table `attendance_corrections` holds a request to add or void up to ten punches of one employee on one business date at one branch, its status (pending, approved, rejected, cancelled) and its decision; approval needs a second person who is neither the requester nor the employee concerned. `attendance_days` adds `needs_review`, `review_reason` (missed_clock_out), `locked_at`, `locked_ref` and an index on `locked_ref`; it builds the statuses present, late, half_day and absent only, and neither the leave nor the holiday reference. A day row is recomputed in the same transaction as every punch, automatic close and approved correction that touches its date, and on demand by the rebuild operation; no scheduled job exists yet. `overtime_records` adds `branch_id`, `rejected_by`, `rejected_at` and `decision_note`, does not carry the created-by and updated-by pair the row above marks, builds the type normal and the statuses pending, approved, rejected and cancelled, and builds neither the workflow link nor the payslip link; its multiplier is a snapshot of the setting `hr.overtime.rate_multiplier_normal` taken when the record is created or reopened. `holidays` is not built. Thresholds, grace and breaks are shift fields; the tenant-wide parameters are eight settings under `hr.attendance` and `hr.overtime`, declared by HR and registered into `settings_registry` by the organization package's registry sync. Every attendance write locks the employee's `employees` row first. Payroll reads attendance only through the published contract `Flexipos\Contracts\Hr\PayrollAttendance` (days, totals, readiness, lock, unlock), which returns derived days and approved overtime and never a punch, a note or a reason; locking sets `is_locked`, `locked_at` and `locked_ref` on every day of the range, all or nothing, and only when no day needs review or is unfinished and no correction or overtime record is pending.

## Test strategy

- **Unit (pure, datasets):** `AttendanceWallClockTest`, `AttendanceEventLocationTest`, `AttendancePunchSequenceTest`, `AttendanceDaySummaryTest`, `AttendanceOvertimeReactionTest`, `AttendanceShiftRulesTest`, `AttendanceAssignmentRulesTest`, `AttendanceCorrectionChangesTest`, `NoPayrollAttendanceTest`, `AttendancePayrollShapeTest`.
- **Integration (SQLite stand-in, `AccessTenantFixture`, tenants A and B):** one folder per slice under `packages/hr/tests/Attendance/Features/<X>/`; `AttendanceTenantSchemaTest`, `AttendanceMigrationCatalogueTest`, `AttendanceRegistrySyncTest`, `AttendancePolicyReaderTest`, `AttendanceDayRecalculatorTest`, `AttendancePayrollTest`, the sweeps of step 20; access `DatabaseEmployeeStandingsTest`; organization `SyncSettingsRegistryTest`, `DatabaseEffectiveSettingsTest`, `DatabaseBranchTimezonesTest`; platform `SeedCoreSettingsTest`; host `HrAttendanceSettingsWriteTest`.
- **Static:** `AttendanceWidthsTest`, `QaHrAttendanceSourceRulesTest`, deptrac (no new layer or exemption).
- **Engine:** `HrAttendanceEngineTest` (held).
- **Mutations:** M1 to M8 plus the planted-file controls of steps 10, 20, 21.

| ACs | Proved by |
|---|---|
| 1 to 4, 7 (schema rows), 76 | step 1 (`[ENGINE]` halves step 22) |
| 5 | step 20 (construction step 21) |
| 6 | deptrac at every chunk end; step 21; step 20 query log |
| 7 (other rows) | steps 5, 13 ("Predicted red") |
| 8 | step 24 |
| 9 | step 5 |
| 10, 11 | step 10 (cells added in steps 11 to 18) |
| 12 | steps 4, 5 (write half), 21 (scan) |
| 13 | step 5; step 17 (locked days untouched) |
| 14 to 20 | steps 9, 11 |
| 21 to 26 | steps 9, 12 (AC-22 race step 22) |
| 27 to 40, 44, 45 | steps 6, 7, 14 |
| 41, 42 | step 15 |
| 43 | step 22 (`[ENGINE]`) |
| 46, 55 to 60 | steps 6, 8, 13 |
| 47 to 54 | steps 9, 16 (AC-53 report step 15) |
| 61, 58 (absent rows) | step 17 |
| 62 | step 20 |
| 63 to 66 | steps 8, 18 (days reads step 17) |
| 67 to 71 | steps 2, 19 |
| 72, 74, 75 | step 20 |
| 73 | forced-failure seams in steps 11, 12, 16, 18, 19; audit content in step 20 |

## Predicted red (lists only gain rows)

| # | File | Edit | Step | In D-36? |
|---|---|---|---|---|
| 1 | `modules/host/tests/Helpers.php` `tenantTreeTables()` | +7 names under a T-041 comment | 1 | yes (table inventory) |
| 2 | `modules/host/tests/Feature/MigrationTreeDisciplineTest.php:152` | 73 → 80 | 1 | yes (migration count) |
| 3 | `modules/host/tests/Feature/IdempotencyKeysSchemaTest.php:122-124` | top → 87, `2026_11_29_004107_create_overtime_records_table`, `expand` | 1 | yes (top version) |
| 4 | `modules/host/tests/Feature/TenantBaselineBuildsTest.php` | +22 keys sorted into the inventory; the branch-referencing list + `attendance_corrections`, `attendance_records`, `overtime_records`, `shift_assignments`, `shifts` | 1 | yes (foreign-key inventory) |
| 5 | `modules/host/tests/Feature/QaAccessCloseOutSweepsTest.php:151-153`, `QaAccessSchemaShapeTest.php:233-235` | `$t041` = the seven tables, added to the `array_diff` | 1 | yes (table inventory) |
| 6 | `packages/hr/tests/Schema/HrMigrationCatalogueTest.php:68` | the top migration literal → `2026_11_29_004107_create_overtime_records_table` | 1 | yes (top version) |
| 7 | `packages/hr/tests/Support/HrRefusalTest.php` | +20 values, 27 → 47 | 5 | yes (`HrRefusal` count) |
| 8 | `packages/hr/tests/Features/HrRegistrySyncTest.php:97` | `module = hr` rows 10 → 20 | 5 | yes (HR permission count) |
| 9 | `packages/hr/tests/Features/HrRegistrySyncTest.php:154` | `['hr' => [...HrAuditActions::ALL, ...AttendanceAuditActions::ALL]]` | 5 | yes (audit catalogue) |
| 10 | `modules/host/tests/Feature/QaAccessHttpSurfaceTest.php:684` | the branch-scoped key list + the five `hr.attendance.*` act keys | 5 | **no: Q-3** |
| 11 | `modules/host/tests/Feature/QaHrSourceRulesTest.php:572` | the `*Rows` class list + six `Attendance/Rows/*Rows.php` | 13 | **no: Q-3** |
| - | `database/catalogue/tenant_schema_versions.json`, `SchemaCataloguePublishTest` | republished by the command; no test source edit | 1 | n/a |
| - | `modules/host/.env.example` | 80 → 87 | 1 | n/a |
| - | `packages/hr/src/HrServiceProvider.php`, `Exceptions/HrRefusal.php`, `Support/Authorize.php`; `packages/access/src/AccessServiceProvider.php`; `packages/organization/src/OrganizationServiceProvider.php`; `packages/platform/src/Provisioning/Steps/SeedCore.php` | additive production edits | 2 to 5 | n/a |

**Measured, no edit expected (red-list watch):** `TenantDecimalPrecisionTest` (only with Q-1's DECIMAL(9,4); its exact map lists other files only); `AuditCatalogueTest` (`hr` already a module); `HrAuditSweepTest`, `HrAuthorizationMatrixTest`, `HrOperationsSweepTest`, `HrScenarioTest`, `HrSentinelTest`, `HrQueryLogTest` (they enumerate `src/Features` only); `HrTenantSchemaTest` (its globs name `2026_11_16_0038*`; the prior-tree case copes with later files); `HrWidthsTest`; `SeedCoreTest`; organization's settings tests (no registry rows reach their fixtures); `VerticalSliceLayoutTest` (obey the mirror); `QaAuditSourceRulesTest`, `QaPlatformSourceRulesTest` (watch the new organization and platform lines); `QaToolchainRegistryCoverageTest` (`hr` present, no new package). Anything red outside this table: stop and report to `architect`.

## Risks & rollback

1. **Employee row as a hot lock.** Every attendance write holds the `employees` row exclusively for its transaction; a sale inserted for the same cashier waits on its foreign-key shared lock for that long. Transactions are short (one day's recompute). NOT VERIFIED; measured in the engine test when G-1 lifts.
2. **Engine divergence.** Locks are no-ops on SQLite; presence is step 21, effect is step 22, NOT VERIFIED. Residual deadlocks (foreign-key shared locks on branches or terminals) resolve by InnoDB rollback plus the one retry.
3. **Scope and gate time.** Twenty-nine operations plus four contract questions and three small additions in access, organization and platform. Roughly 60 % of the cases are pure datasets. `lead` measures at each gate; above +10 % on the `test` step, stop and report.
4. **Settings on existing tenants.** Until an upgrade-time registry sync exists (the same gap permissions have), an existing tenant runs on HR's defaults and cannot override them (`SetSetting` refuses an unregistered key). Follow-up for `lead`.
5. **Read cost of `final`.** The contract and the day list find each employee's live open session with one indexed read per employee (at most 500); `ListOpenSessions` uses a `not exists` over `(employee_id, business_date)`. No figure was given; scaling note only.
6. **Merge renumbering.** Any branch adding tenant migrations makes the second to merge regenerate the catalogue, `.env.example` and the count literals with `schema:publish`; no committed migration is edited.
7. **Labour-law defaults** stay settings and shift fields (D-15, D-19); owner questions 1 to 12 stand.

**Rollback:** every attendance file is new; the migrations are expand-only and no tenant outside this branch has run them, so rollback is abandoning the branch. The access, organization and platform additions are inert without HR's declarations.

## Follow-ups for `lead` (backlog rows or notes)

- Upgrade-time sync of the permission and settings registries for existing tenants (risk 4).
- FP-505 (routes) must pass the terminal id as the command's terminal property, never from the body.
- FP-468: once G-1 lifts, run `HrAttendanceEngineTest` alongside T-038's cases.
- FP-470 / FP-433: one more copy of the HR support helpers is not added (attendance reuses HR's).

## Questions for `ba` (none blocking except where marked; the plan builds the recommendation)

- **Q-1 (blocks step 1).** The spec's DECIMAL(4,2) for `half_day_hours`, `full_day_hours` and DECIMAL(5,2) for `rate_multiplier` are outside the four precision pairs `docs/database.md` §3 fixes and `TenantDecimalPrecisionTest` pins (a test D-36 does not name). **Recommended:** DECIMAL(9,4), the rate precision; input still limited to two decimals; AC-1's table amended.
- **Q-2.** Nothing writes `settings_registry` today. **Recommended:** Ruling 6 (HR declares; a new organization registry sync, also run by `seed_core`; organization's existing rules validate on write; HR falls back to its declared default when a row is missing). Read AC-12's "not new organization code" as "no new validation code". The two device-time bounds sync to the till.
- **Q-3 (blocks step 5, then step 13).** Two tests outside D-36's closed list must gain rows: `QaAccessHttpSurfaceTest:684` (the branch-scoped key list gains the five act keys) and `QaHrSourceRulesTest:572` (the `*Rows` scope list gains six classes). **Recommended:** add both to D-36 as "the branch-scoped key list" and "HR's source-rule scope list".
- **Q-4.** Branch-scoped decisions name the branch before any read: `ApproveCorrection`, `RejectCorrection`, `CancelCorrection`, `ApproveOvertime`, `RejectOvertime` take a required `branch_id`; a row at another branch is `not_permitted`. A clock event with a missing or malformed `branch_id` (web, mobile), or a `pos_terminal` event whose terminal is inactive and that carries no `branch_id`, is `not_permitted` (asked at no branch, AC-11), not `validation` or `terminal_not_active`. **Recommended:** accept and add the field to AC-49, AC-51, AC-64.
- **Q-5.** AC-10's "every operation names exactly one key" has a second exception besides the status read: the clock event (`clock` for oneself, `clock_others` for another). **Recommended:** name it in AC-10.
- **Q-6.** AC-35's third control (a clock-in dated before an existing completed session is accepted) contradicts the alternation it rests on: alone, that clock-in is followed by another clock-in. **Recommended:** it is `sequence_invalid`; a past session before an existing one enters by correction; reword the control to a clock-in dated after the latest session's clock-out.
- **Q-7.** Staleness for a device-timed event is measured at the event's own time, not the server's, so an in-order offline sync of a session older than `max_session_hours` is accepted. **Recommended:** add to AC-36.
- **Q-8.** AC-72 says a clock event writes no audit row, but its recompute can reopen or cancel an approved overtime record (AC-65). **Recommended:** the automatic reaction's row is written with the event's actor; "none" means the punch itself.
- **Q-9.** "Has punches" in AC-58 read as "has punch rows, voided included", so an all-voided date keeps its row (zero figures) and AC-62 still reproduces it; day rows are never deleted (D-29).
- **Q-10.** A correction's `add` must fall on the correction's business date (a clock-in add whose branch-local date differs is `validation` naming the item).
- **Q-11.** Readiness's `ready` is also false when the range ends after the UTC date minus two days, so readiness and lock never disagree; `notFinal` counts existing rows.
- **Q-12.** A daylight-saving gap time becomes the transition instant (01:30 on 2026-03-29 in London becomes 01:00Z), not PHP's shift by the gap length (which would give 01:30Z).
- **Q-13.** Breaks inside a still-open session count toward `break_minutes` only when the session closes.
- **Q-14.** The system close is exempt from the 50-punch limit; caller events and correction adds are not.
- **Q-15.** The lock and unlock audit rows use subject type `attendance_days` with a ULID minted per call (the audit subject is an identifier column; the 1 to 80 character reference sits in `after`).
- **Q-16.** A clock event accepts no caller `note` (unknown field, `validation`).
- **Q-17.** A soft-deleted employee's days may still be locked by payroll (final pay); the lock does not refuse them.

## Questions for the human

None. The owner-visible items are the twelve in the decisions file, all defaulted.
