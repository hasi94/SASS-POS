# QA Report: T-041 (HR attendance: shifts, assignments, clock events, corrections, day summary, overtime, payroll read-and-lock contract)

## Verdict: FAIL

Two defects: BUG-1 (minor, a failing test qa added) and BUG-2 (major for the gate, trivial to fix, found by the full gate: a developer test the suite's own assertion-shape guard rejects). Everything else in the 76 criteria passes on the SQLite stand-in; the engine halves are NOT VERIFIED (ENGINE_HOLD). Base for the diff: `489907c` (T-038 tip) to `ebe1dc5` (HEAD, after the review fix round). 272 files changed. No production file, `.env`, spec, plan, decision file or migration was touched by qa (`git status` shows no change under `packages/*/src`, `modules/*/app` or `modules/host/database` at the end).

## Test run summary

Commands (all from `modules/host`, throwaway `APP_KEY` in the process environment, no `.env`, one PHP tool at a time):

- `composer lint`: `{"tool":"pint","result":"passed"}`, rc 0.
- `vendor/bin/phpstan clear-result-cache` then `composer stan`: `[OK] No errors`, rc 0 (94 s), with all qa files included.
- `composer deptrac`: Violations 0, Skipped violations 0, Errors 0, Warnings 0 (Uncovered 1491, Allowed 2993), rc 0. No new exemption.
- `QaHrSourceRulesTest`, `QaHrAttendanceSourceRulesTest`, `ToolchainGroupCoverageTest`, `QaVocabularyRenameSweepTest` (run after adding files): the first three pass; the sweep has exactly the two baseline hits (the old T-026 developer memory note line 43 and `frontend/package-lock.json:2371`), nothing from qa files.
- Baseline before any qa edit, `packages/hr/tests` (T-038 plus attendance): 377 passed (13,228 assertions), 1,495 "warnings" (DB-backed cases, which are passes here), 0 failed, 262 s.
- qa files only (12 files, 105 tests): 104 passed, 1 failed (BUG-1's test), 1,609 assertions, 26 s.
- Closing full gate, run after the last qa edit and after lint, PHPStan (cache cleared) and deptrac were green on the final tree: `composer test`, **12 failed, 6,383 warnings, 1 skipped, 1,416 passed (52,293 assertions)**, 1,509 s. Lint rc 0 (`{"tool":"pint","result":"passed"}`), PHPStan `[OK] No errors` rc 0, deptrac Violations 0 rc 0, repeated on the final tree.
  - 9 env-only (missing `.env`, known): `HostTestSuiteCollectionTest`, `ModuleMakeAtomicGenerationTest`, `QaGeneratedModuleTestDiscoveryTest`, `QaHostSuiteCollectionProofTest` (2), `QaModuleConnectionRemovalTest`, `QaRegenerationGuardTest` (2), `QaTestSuiteIsolationTest`.
  - 1 baseline: `QaVocabularyRenameSweepTest`, the hit list checked: exactly the two known places (the old T-026 developer memory note line 43 and `frontend/package-lock.json:2371`), nothing from this task's files.
  - 1 qa-owned: `HrAttendanceQaStaleCloseTest` "lets the employee clock in again after a correction voided the system close and added nothing" = BUG-1.
  - 1 NEW, developer-owned: `QaAssertionShapeGuardTest` "it has no ambiguous negated assertion anywhere in the test suite" = BUG-2.
  - No `config:cache` timeout flake this time (the first gate, 1,661 s, had the same twelve failures; the extra qa test and a second qa edit changed only the pass count and assertions).
  - NEW failures against the product itself: none.

## Acceptance criteria coverage

"dev" = developer tests under `packages/hr/tests/Attendance/` unless a path is given; "QA" = files qa added under `packages/hr/tests/Qa/` (`HrAttendanceQa<Name>Test.php`, abbreviated). Every AC below was run; the result is as of the stand-in. `[ENGINE]` clauses are listed under NOT VERIFIED and are not counted here.

| AC | Test(s) | Result |
|----|---------|--------|
| 1 | dev Schema/AttendanceTenantSchemaTest, AttendanceWidthsTest; diff: master untouched, no existing table changed | PASS (stand-in). Live listing: NOT VERIFIED |
| 2 | dev Schema/AttendanceTenantSchemaTest (no tenant column, forbidden columns), Features/AttendanceQueryLogTest (no tenant predicate, two tenants A, B, A); QA ClockHostile (same event id in tenant B, B's own zone and rows, A unchanged) | PASS |
| 3 | dev Schema/AttendanceMigrationCatalogueTest; host MigrationTreeDisciplineTest, TenantBaselineBuildsTest; diff: migrations 81 to 88 are new files, none of 81 to 87 edited since `6f670b1`; `.env.example` 88 equals catalogue top 88 | PASS. `information_schema` half: NOT VERIFIED |
| 4 | dev Schema/AttendanceTenantSchemaTest (22 foreign keys with controls, three unique keys) | PASS. Two-engine comparison: NOT VERIFIED |
| 5 | dev Features/AttendanceQueryLogTest ("only insert and select on the punch and void tables", printed, not none), Rows/AttendancePunchRowsTest, AttendanceQueryLogRecorderTest (mutation control) | PASS |
| 6 | `composer deptrac` rc 0, no new exemption; host QaHrAttendanceSourceRulesTest; dev AttendanceQueryLogTest (nothing outside HR touches attendance tables) | PASS |
| 7 | whole-tree, widened: see "Whole-tree widening" below | PASS, one note |
| 8 | lint, stan, deptrac as above; full gate below | FAIL until BUG-2 is fixed: `composer check` is red on `QaAssertionShapeGuardTest` (and the nine env-only cases) |
| 9 | dev Registry/AttendanceRegistrySyncTest | PASS |
| 10 | dev Features/AttendanceOperationsSweepTest (enumerated from the directory, both keys of the two exceptions printed, scratch controls) | PASS |
| 11 | dev Features/AttendanceAuthorizationMatrixTest (every slice, no attendance statement before refusal, branch cells), Support/AttendanceAuthorizeAtTest, each slice test; QA ClockHostile (malformed, array, int, bool, padded, short branch ids: all not_permitted; self versus others keys; non-employee actor), Corrections (approve, reject, cancel at stated, foreign, missing branch), Overtime (decide at stated branch), Reads (every read refused to a clock-only holder, known and unknown id alike) | PASS |
| 12 | dev Settings/AttendancePolicyReaderTest, host HrAttendanceSettingsWriteTest, QaHrAttendanceSourceRulesTest (literal scan), organization SyncSettingsRegistryTest; QA Settings | PASS |
| 13 | dev AttendancePolicyReaderTest, DatabaseEffectiveSettingsTest; QA Settings (terminal, branch, company, default, cleared one at a time; terminal stricter than its branch), Days (a changed setting moves only days recalculated after it) | PASS |
| 14 | dev Features/CreateShift/CreateShiftTest; QA Roster (17 accepted and 40 refused boundary cases, field named) | PASS |
| 15 | dev CreateShiftTest, Rules/AttendanceShiftRulesTest; QA Roster (code, name, times, break, grace, hours, overtime, branch, unknown and derived fields, code reserved after delete) | PASS |
| 16 | dev AttendanceShiftRulesTest; QA Roster (22:00 to 06:00 crosses, 00:00 to 08:00 does not) | PASS |
| 17 | dev UpdateShift/UpdateShiftTest; QA Roster (merged result, five fixed fields not_updatable_here, no-op writes nothing and does not move `updated_at`, audit before and after) | PASS |
| 18 | dev DeactivateShift, ReactivateShift tests; QA Roster (once each, assignment stays in force, new assignment refused while inactive, restored after) | PASS |
| 19 | dev DeleteShift/DeleteShiftTest; QA Roster (in_use by live, ended, deactivated, day-only; control succeeds; code stays reserved) | PASS |
| 20 | dev ListShifts, GetShift tests; QA Reads (paging, filters, `%` and `_` literal, case-insensitive), Bounds (live assignment count) | PASS |
| 21 | dev AssignShift/AssignShiftTest; QA Roster (16 validation shapes, date order, not found, soft-deleted shift, leap day, suspended employee) | PASS |
| 22 | dev AssignShiftTest, Rules/AttendanceAssignmentRulesTest; QA Roster (shared date and weekday refused at either edge; disjoint weekdays, adjacent dates, end first all accepted; open end extends) | PASS. Simultaneous race: NOT VERIFIED |
| 23 | dev AssignShiftTest; QA Roster (branch consistency, inactive and unknown branch, deactivated shift stays in force) | PASS |
| 24 | dev EndShiftAssignment/EndShiftAssignmentTest; QA Roster (strictly earlier, same value a no-op, date before start, malformed) | PASS |
| 25 | dev DeleteShiftAssignmentTest; QA Roster (weekday-specific census, date range, control) | PASS |
| 26 | dev GetShiftForDateTest, ListShiftAssignmentsTest; QA Roster (calendar weekday, first and last date, none outside), Bounds (window ends inclusive) | PASS |
| 27 | dev RecordClockEvent/RecordClockEventBasicsTest, OrderTest, StaleTest; QA StaleClose (stale-day lock before duplicate), ClockHostile | PASS |
| 28 | dev RecordClockEventBasicsTest; QA ClockHostile (fields, entered_by, created_at), Misc (no audit row, no identity change over a day of events) | PASS |
| 29 | dev RecordClockEventBasicsTest; QA ClockHostile (self versus others, every non-acting status, soft-deleted, probation, no profile) | PASS |
| 30 | dev RecordClockEventBasicsTest; QA ClockHostile (terminal at another branch, branch_mismatch, paused and revoked, unknown, no branch) | PASS |
| 31 | dev Rules/AttendancePunchSequenceTest, RecordClockEventOrderTest; QA ClockHostile (every refusal and its correcting punch) | PASS |
| 32 | dev RecordClockEventOrderTest; QA ClockHostile (break and clock-out at another branch refused, new session there after close) | PASS |
| 33 | dev RecordClockEventTimeTest, Rules/AttendanceClockEventInputTest; QA ClockHostile (skew and age limits to the millisecond, branch setting moves the limit, device `created_at` is the server clock), Settings (terminal-level limit) | PASS |
| 34 | dev Rules/AttendanceWallClockTest, RecordClockEventBasicsTest (two process zones); QA ClockHostile (fail closed on 6 bad zones, nothing written; spring and autumn dates), Days (night session stays on its date) | PASS |
| 35 | dev RecordClockEventOrderTest; QA ClockHostile (offline batch in any arrival order, tie order at one instant) | PASS |
| 36 | dev RecordClockEventStaleTest; QA ClockHostile (16 h exact, +1 ms), StaleClose (full day and on-break close at the session's branch). **BUG-1** in the corner where a correction voided the system close | FAIL in one corner |
| 37 | dev RecordClockEventReplayTest; QA ClockHostile (id replayed after a suspension, a deactivated branch and a paused terminal; lower-case id; no answer without the key) | PASS |
| 38 | dev RecordClockEventReplayTest; QA ClockHostile (replay conflict for type, source, branch, employee, device time; 49th, 50th, 51st), StaleClose | PASS |
| 39 | dev RecordClockEventReplayTest; QA StaleClose (locked day of the stale session) | PASS |
| 40 | dev RecordClockEventAtomicityTest | PASS |
| 41 | dev GetClockStatus/GetClockStatusTest; QA ClockHostile (own state at a branch, view for another's, stale flag at the limit) | PASS |
| 42 | dev ListAttendanceRecords/ListAttendanceRecordsTest; QA Reads (voided shown and flagged), Reads (paging) | PASS |
| 43 | none on the stand-in | NOT VERIFIED (ENGINE) |
| 44, 45 | dev RecordClockEventBasicsTest, PunchSequenceTest; QA ClockHostile (clock-out during a break, no `break_end` row, a later `break_end` refused) | PASS |
| 46 | dev Rules/AttendanceDaySummaryTest; QA Days (policy, recorded break untouched, cap at the day's time, locked day not changed) | PASS |
| 47 | dev RequestCorrection/RequestCorrectionTest; QA Corrections (10 and 11 items, 13 malformed item shapes, void probes as validation, future date and add, reason 5 to 500) | PASS |
| 48 | dev Rules/AttendanceCorrectionChangesTest, RequestCorrectionTest; QA Corrections (cross-date cases of the fix round at request and at approval, two conflicting requests) | PASS |
| 49 | dev ApproveCorrection/ApproveCorrectionTest; QA Corrections (requester and subject refused, third person succeeds, stated branch) | PASS |
| 50 | dev ApproveCorrectionTest; QA Corrections (note id plus reason cut to 500, `entered_by` the requester, `created_at` the approval instant) | PASS |
| 51 | dev Reject/Cancel tests; QA Corrections (decision note 3 to 500, requester only cancels, re-request) | PASS |
| 52 | dev ApproveCorrectionTest; QA Corrections (day locked, stays pending, still rejectable; second void refused with no second void row) | PASS |
| 53 | dev ListOpenSessions/ListOpenSessionsTest; QA Reads (stale only, branch, voided clock-out reopens the session) | PASS |
| 54 | dev ListCorrections, GetCorrection tests; QA Reads, Bounds | PASS |
| 55 | dev AttendanceDaySummaryTest, AttendanceDayRecalculatorTest; QA Days (119 not 118; 451 and 29) | PASS |
| 56 | dev AttendanceDaySummaryTest; QA Days (grace and one second, short and long DST nights, gap and fold starts) | PASS |
| 57 | dev AttendanceDaySummaryTest; QA Days (239, 240, 479, 480, 500 with defaults) | PASS |
| 58 | dev RebuildAttendanceDaysTest; QA Days (absent rows only for rostered, unpunched dates up to UTC date minus two; flips with one millisecond) | PASS |
| 59 | dev AttendanceDaySummaryTest, Days/AttendanceOvertimeReactorTest; QA Overtime (null threshold, 480 and 481, night session) | PASS |
| 60 | dev AttendanceDaySummaryTest, AttendanceDayRecalculatorTest; QA Days (DST), Finality (live open, stale at 16 h and one millisecond) | PASS |
| 61 | dev RebuildAttendanceDaysTest; QA Days (range 366 and 367, reversed, 501 employees, idempotent) | PASS |
| 62 | dev Features/AttendanceDeterminismTest; QA Days (delete a day and rebuild) | PASS |
| 63 | dev AttendanceOvertimeReactorTest; QA Overtime (snapshot never rewritten, later record takes the new value) | PASS |
| 64 | dev ApproveOvertime, RejectOvertime tests; QA Overtime (self approval, branch, not pending, day locked, note bounds) | PASS |
| 65 | dev Days/AttendanceOvertimeReactorTest, Features/AttendanceOvertimeLifecycleTest; QA Overtime (end to end through correction approval and a clock event: reopen, cancel, revive, rejected reopen, untouched when minutes unchanged, branch follows the day) | PASS |
| 66 | dev ListOvertimeRecords, GetAttendanceDay, ListAttendanceDays tests; QA Reads, Bounds, Finality | PASS |
| 67 | dev Payroll/AttendancePayrollShapeTest, Contracts/AttendanceContractValuesTest; QA Payroll (ranges 366 and 367, 500 and 501 employees, malformed input, no punch or note in the answer) | PASS |
| 68 | dev AttendancePayrollTest; QA Payroll (only approved payable, nothing else moves on approval), Finality (final flag at two UTC dates, in progress, stale) | PASS |
| 69 | dev AttendancePayrollTest; QA Payroll (all or nothing, same and different reference, readiness agrees with lock at the cutoff, soft-deleted employee, live-employee actor, reference bounds), Bounds (inclusive range ends of every count) | PASS |
| 70 | dev AttendancePayrollTest; QA Payroll (unlock scope, unknown reference, locked day refuses events and decisions) | PASS |
| 71 | dev Contracts/NoPayrollAttendanceTest, AttendancePayrollTest (binding) | PASS |
| 72 | dev Features/AttendanceAuditSweepTest; QA Overtime (reaction rows by the event's actor), Misc | PASS |
| 73 | dev AttendanceAuditSweepTest and the forced-failure seams in the slice tests; QA Corrections (no reason, note or instant in any audit row), Overtime (no note), Payroll (lock row: reference and counts only) | PASS |
| 74 | dev AttendanceQueryLogTest (hash and `perm_version` comparisons sound; its written-tables line is the ambiguous assertion of BUG-2); QA Misc (employees and branch attachments unchanged, no audit row for a day of events, twelve non-attendance tables never written, one table at a time) | PASS (BUG-2 on the developer test shape) |
| 75 | dev Features/AttendanceListsSweepTest; QA Reads (all seven lists: page size, cursor garbage, foreign, altered; windows; walk once per row) | PASS |
| 76 | dev Schema/AttendanceTenantSchemaTest | PASS |

### Whole-tree widening (AC-7)

`git diff 489907c..HEAD` over pre-existing tests: 12 edited, all rows added and nothing removed or loosened except as noted. Whole-tree, widened: host `MigrationTreeDisciplineTest` (top 88, 80 tables, 22 foreign keys, 8 files), `TenantBaselineBuildsTest`, `QaAccessSchemaShapeTest` (foreign-key inventory and the migration list), `QaAccessCloseOutSweepsTest`, `IdempotencyKeysSchemaTest`, `QaAccessHttpSurfaceTest` (the five branch-scoped keys), `QaHrSourceRulesTest` (row class list), `HrRegistrySyncTest` (20 keys; the attendance actions appended to the audit list), `HrRefusalTest` (47), `HrMigrationCatalogueTest`, `modules/host/tests/Helpers.php` (rows only). **Note, not a defect:** `packages/hr/tests/Contracts/HrContractShapesTest.php` is not in D-36 or D-43's closed list; it was widened (file count 11 to 19) and its allowed-import list gained `RuntimeException`. The architect recorded it as deviation 1 in the plan. It is a loosening of an allow-list rather than a row added; the lead should decide whether the closed list needs a third addition.

## Defects

### BUG-1 (minor)

- BUG-1 | AC-36 | failing test: `packages/hr/tests/Qa/HrAttendanceQaStaleCloseTest.php` ("lets the employee clock in again after a correction voided the system close and added nothing")
- Steps: an employee forgets to clock out; the next clock-in over the stale session writes the system close (`clock_out`, source `system`, at the session's own clock-in instant). A correction voids that system close and adds nothing (AC-48 allows a result that ends with an open session) and the later session is voided too. The old session is open and stale again; the employee clocks in.
- Expected: AC-36: a clock-in over a stale session is accepted; the system closes the old session first.
- Actual: refused `duplicate_punch` ("The employee already has a punch of that type at that instant"). The close wants the unique key (employee, `clock_out`, the session's clock-in instant), and the voided system close still holds it (voided rows count for the key, AC-38). Nothing the employee can do unsticks them; only a further correction that adds a real clock-out does.
- Suspected location: `packages/hr/src/Attendance/Features/RecordClockEvent/RecordClockEventHandler.php`, `closeStale()` (the `byKeyShared` check and the insert at the session's instant). A fix is a design choice for the architect (for example refuse the void-only correction, or place a second close one millisecond after the clock-in, or reuse the voided close).
- Severity reasoning: reachable only through an unusual correction and recoverable by another correction; the refusal reason is misleading; no data is lost or invented. A test that is red in the suite is the cost of keeping the evidence (house practice, T-038 BUG-1).

### BUG-2 (major for the gate, trivial to fix)

- BUG-2 | AC-8, AC-74 | failing test: `modules/host/tests/Feature/QaAssertionShapeGuardTest.php` ("it has no ambiguous negated assertion anywhere in the test suite")
- Expected: no test file carries a negated `toContain`, `toHaveKey`, `toHaveProperty` or `toThrow` with two or more arguments (such an assertion passes when any one argument fails to match, so it proves less than it reads).
- Actual: `packages/hr/tests/Attendance/Features/AttendanceQueryLogTest.php` line 238 reads `->and($tables)->not->toContain('employees', 'employee_profiles', 'access_log', 'departments', 'designations')`. It is the written-tables check of AC-74; as written it passes as long as any one of the five tables is absent from the written list, so `employees` could be written and it would stay green. `composer check` is red because of it.
- Suspected location: that line (added in `0fdff40`). Fix: one needle per assertion (a loop of `->not->toContain($table)`), as qa did in `HrAttendanceQaMiscTest` ("writes only attendance tables and the audit trail over a day of events, a correction and its approval, one table checked at a time"). qa did not edit the developer's file; the weakness of AC-74's scan is closed meanwhile by that qa test (which would turn red if any of twelve non-attendance tables were written) and by the developers' own hash comparison of `employees`, `employee_profiles` and `perm_version` in the same test, which is sound.

## Mutation testing

114 mutants run against production files from copies (the file copied, one exact string replaced, a targeted Pest set run, the file copied back and compared by SHA-256; `git status` showed no production change after every batch and at the end). Groups: clock event and sequence (C, 16), day, payroll and overtime logic (D, 22), shift and assignment rules and the unread handlers (R, 20), corrections and decisions (K, 16), range ends of the row classes (B, 17), reads and shift guards (E, 12), organization timezone reader (F, 1), lock presence and order (S, 10).

Results: 9 mutants survived their first run; 7 were closed by new qa tests and killed on the re-run, 1 (D21) was killed once the roster tests were in its test set, 1 (R04) is equivalent. Final: 113 killed, 1 survived (equivalent).

| Mutant | First run | Disposition |
|---|---|---|
| C15 replay lookup before the transaction removed | survived (qa files only had in-transaction path) | test added (retry after suspension, deactivated branch, paused terminal); killed |
| C16 `branch_mismatch` for a session at another branch removed | survived | test added; killed |
| D01 final flag at exactly two UTC dates (`>=` to `>`) | survived | Finality test added (day read, list, contract; one millisecond flips); killed |
| D21 shift resolver ignores the assignment's date and weekday | survived (wrong test set) | killed by Roster on re-run |
| R04 `crossesMidnight` `<` to `<=` | survived | **equivalent**: start equal to end is refused earlier, so the two never differ on an accepted input |
| R16 day list review filter on the stored flag instead of the effective one | survived | fixture gained a day whose stored flag is off but whose date holds a stale open session; killed |
| B13 overtime list `from` made exclusive | survived | Bounds test (window ends for corrections, overtime, days); killed |
| E01 clock status `stale` always false | survived | ClockHostile test (stale flag at the limit and one millisecond over); killed |
| E19 punch `created_at` taken from the device time | survived | ClockHostile test (device time and receipt time differ); killed |

Notable kills: stale boundary `>` to `>=` (C03), device skew and age limits (C01, C02), 50-punch limit (C04), stale-day lock check before the duplicate check (C05, fix round), replay payload checks (C06, C07), self versus others key (C08), terminal's own branch (C09, C10), non-acting employee (C11), automatic close at the clock-in instant and its note (C13, C14), cutoff of absent rows and readiness (D02, D08, D09), locked day never rewritten (D10), overtime branch on reopen (D11, fix round), reopen multiplier and cancel audit (D12, D13), rounding half up of hour thresholds (D14), late and early boundaries (D15, D16), break deduction and its cap (D17, D18), DST fold earlier instant (D20), lock rebuilds first (D22), payroll actor must be a live employee (D05, fix round), self-approval for corrections and overtime (K04, K12, K13), cross-date checks (K01 to K03, fix round), void of another branch (K09), `entered_by` (E17), business date from the branch zone (E18), the timezone of a soft-deleted branch (F01, fix round), and every lock-order and lock-presence mutant (S01 to S10: removing a sort, removing an employee lock in reject overtime, end and delete assignment, payroll lock and unlock, approve overtime, cancel correction).

Not mutated, by reason: row locks and their effect on a real engine (equivalent on the stand-in, NOT VERIFIED); the payroll unlock's scoped read (`byReferenceForUpdate` with the employees found) is a race fix and cannot be told apart from the plain read without a concurrent writer.

## Hostile and edge coverage added (qa files, 105 tests)

Files (all under `packages/hr/tests/Qa/`): `HrAttendanceQaClockHostileTest.php`, `HrAttendanceQaCorrectionsTest.php`, `HrAttendanceQaDaysTest.php`, `HrAttendanceQaOvertimeTest.php`, `HrAttendanceQaPayrollTest.php`, `HrAttendanceQaReadsTest.php`, `HrAttendanceQaRosterTest.php`, `HrAttendanceQaSettingsTest.php`, `HrAttendanceQaStaleCloseTest.php`, `HrAttendanceQaBoundsTest.php`, `HrAttendanceQaFinalityTest.php`, `HrAttendanceQaMiscTest.php`. None spawns a child process, so none is in `toolchainGroupFiles()`; `ToolchainGroupCoverageTest`, `QaHrSourceRulesTest` and `QaHrAttendanceSourceRulesTest` pass with them. No folder was created under the attendance slice directories.

Covered, each with a positive control: replay (same id and payload, different payload for five fields, another employee's punch id, another tenant's, after suspension and branch and terminal changes); device events out of order and ties at one instant; device-time limits to the millisecond at terminal, branch and company level; double clock-in, clock-out and break without a session, clock-out during a break; the 50-punch limit; stale at exactly 16 hours and one millisecond over, on a full day and on a break; a terminal at another branch, paused, revoked and unknown; inactive, terminated, suspended, resigned, on-leave, soft-deleted employees and probation; six unusable branch zones fail closed; spring and autumn dates at London, night shifts over both nights, a start time inside the gap and the fold; self versus others keys and branch-scoped keys with nine malformed branch ids; reads by id by a clock-only holder (known and unknown id answered alike); corrections (approval by requester, subject, third person; after a lock; cross-date overlap into the next date, before the previous night session, a void that leaves an old session open, approval after the neighbours changed, 10 and 11 items, 13 malformed items, probing other employees' records); overtime (null threshold, snapshot, reopen, cancel, revive, rejected reopen, branch, approve twice); payroll (only approved payable, lock twice with the same and a different reference, unlock scope, readiness agrees with lock at the cutoff, 500 and 501 employees, 366 and 367 days, soft-deleted employee, ghost actor, reference bounds); settings range ends through the real write path are the developers' host test; audit rows without free text.

## Regression risks / notes

- **Test-world clock capture (not a product defect):** handlers and the `PayrollAttendance` singleton keep the `RunnerClock` they were built with; `fixClock()` rebinds the container but not an instance already held. The developers' helpers resolve per call; qa did the same.
- **Same-instant events:** with a frozen clock two events at one millisecond sort by the tie rank of AC-35, so a second `clock_in` at the instant of a `break_start` is `sequence_invalid`, and a `break_end` at the instant of a `clock_out` is accepted. Per the spec's tie rule, and not reachable with a moving server clock.
- **Dead code:** `CorrectionRows::countPendingInRangeUnlocked` has no caller.
- **Shift names in audit rows:** `shift_*` audit before and after carry the shift `name` (up to 150 characters, typed by a person). AC-73 forbids reason, decision note, note text, `changes` payloads and lock instants; a name is not on that list, so this is a note, not a defect. T-038's departments do the same.
- **Plan lock table:** the reviewer's W-4 (lock order against access's seat and last-owner checks, and delete-shift versus assign-shift) is not resolvable on the stand-in; qa confirmed only that every attendance writer takes the employee rows in ascending order (mutants S01 to S03 are killed).
- **AC-22 and AC-43 races, the W-1 index plan, JSON validity DDL on MariaDB 10.4, the effect of any lock:** see NOT VERIFIED.
- Pest prints "warnings" for DB-backed cases without a `.env`; the assertions ran (the mutants prove it).

## NOT VERIFIED (ENGINE_HOLD: no real MySQL or MariaDB was connected; the stand-in is SQLite)

- AC-1 live table listing and AC-3 `information_schema` half (identifier collation, `DATETIME(3)`, no native enum) on a real engine.
- AC-4 two-engine comparison; foreign-key enforcement semantics on the engine (RESTRICT) beyond what SQLite shows.
- AC-22 two simultaneous overlapping assignments for one employee.
- AC-43 two simultaneous clock-ins; two simultaneous sends of one event id; a clock event racing a correction approval or a day lock.
- The effect of every `FOR UPDATE` and shared lock (they compile to nothing on SQLite); gap and next-key locks at repeatable read; that the ascending employee-row order prevents deadlocks (review W-4); the read view after a unique violation inside a retried transaction.
- The new index on `(employee_id, punched_at)` (review W-1): that the engine uses it for the neighbour, latest and open-session reads.
- JSON validity DDL (`weekdays`, `changes`) on MariaDB 10.4 and MySQL 8.4.
- The scoped payroll unlock against a concurrent lock of a new employee (review W-3).
- `modules/host/tests/Engine/HrAttendanceEngineTest.php` is a held test; it was never run.
- The three reads inside write transactions that take no lock of their own (shift resolution, rostered dates, day finality) are correct only because the employee row is already locked.
- Upgrade-time sync of the permission and settings registries for existing tenants (out of scope, D-42).

Run 1: FAIL (BUG-1 minor, BUG-2 major for the gate).

---

# Round 2 (tip `c3716f0`: BUG-1 and BUG-2 fixes; diff `c698b52..HEAD`)

## Verdict: PASS for BUG-1 and BUG-2; the round is targeted only, so the full gate is NOT VERIFIED

Both fixes hold. No new defect. No production file touched by qa (`git status` shows no change under `packages/*/src`, `modules/*/app` or `modules/host/database` after every mutant and at the end).

## What was re-tested
- BUG-2: host `QaAssertionShapeGuardTest` passes (the developer test now asserts one table per negated assertion).
- BUG-1: `HrAttendanceQaStaleCloseTest` ("lets the employee clock in again after a correction voided the system close and added nothing") now passes, as do the developer's seven `RecordClockEventVoidedCloseTest` cases.
- The gap the developer left, a system close written at an offset instant, probed in the new `packages/hr/tests/Qa/HrAttendanceQaVoidedCloseTest.php` (6 tests, all pass). Scenario: a session began at 2026-03-01T18:29:59.999Z, one voided system close (or two) holds the clock-out key, the clock-in at 2026-03-02T11:00Z closes it at the first free millisecond.
  - Close: written at 18:30:00.000, `system`, note, day of the 1st: zero worked minutes, `absent`, flagged for review; the next date's day is not flagged.
  - (a) A correction of that date: a break after the kept close is `sequence_invalid`; voiding the close and adding nothing is `sequence_invalid` (open session ahead of the next date's clock-in); adding a clock-out at the voided instant or at the close's instant is `duplicate_punch`; a clock-out past the next date's clock-in is `sequence_invalid`. Void the close, add a break and the true clock-out: approved, 420 worked, 30 break, review flag off.
  - (b) A correction of the next date still sees the offset close as its earlier neighbour: an added clock-in at the close's own instant (18:30:00.000Z) is `sequence_invalid` (a clock-in sorts before a clock-out, so the old session would still be open), at 18:29:59.999Z it is refused as not on the date, at 18:30:00.001Z it is accepted and again at approval; the old day is untouched.
  - (c) Day figures, readiness (`needsReview` 1), payroll days (`final`, `needsReview`, 0 worked) and the lock (`not_ready`, nothing locked); after a correction voids the close and adds the true clock-out the lock succeeds with 450 worked minutes.
  - (d) Status says `in` since the new clock-in, the open-session list shows only the new session, the punch list shows clock-in, the voided close (flagged) and the offset close (source `system`); after the new clock-out nobody is open and the status is `out`.
  - (e) With two voided closes the close sits at 18:30:00.001: a device clock-out at 18:30:00.000 is `sequence_invalid` (two clock-outs), a device clock-in there is `sequence_invalid`, a device break start and end at 18:30:00.000 are accepted and leave 0 worked and 0 break minutes, a break after the close is `sequence_invalid`.

## Mutation of the fix (9 mutants, restored by copy, `git status` clean)
All 9 killed: V1 scan ignores voided rows (key check made always true), V2 step zero (instant never advances), V3 bound removed, V4 close written at the candidate's instant, V5 scan steps backwards, V6 scan starts at 1 ms, V7 bound one step too wide (`<=`), V8 bound shortened to 2 ms, V9 step of 2 ms. V3 and V7 are killed by one test each (the developers' exhausted-scan case).

## Runs (targeted; no second full Pest run)
- `packages/hr/tests` (whole): 377 passed, 1,613 warnings (DB-backed cases, passes here), 0 failed (14,987 assertions, 284 s). The round-1 failing BUG-1 test is now among the passes.
- Host `QaAssertionShapeGuardTest`, `QaHrSourceRulesTest`, `QaHrAttendanceSourceRulesTest`, `ToolchainGroupCoverageTest`: pass. `QaVocabularyRenameSweepTest`: fails with exactly the two baseline hits (the old T-026 developer note line 43, `frontend/package-lock.json:2371`), nothing else.
- `composer lint` `{"tool":"pint","result":"passed"}` rc 0; PHPStan after `clear-result-cache` `[OK] No errors` rc 0; deptrac Violations 0, Skipped 0, Errors 0, Warnings 0, rc 0.

## NOT VERIFIED
- The full Pest suite was not re-run. The two fixes were verified by targeted runs only. Expected full-gate result, not re-measured: the nine env-only failures plus the sweep baseline, nothing else.
- Everything in round 1's NOT VERIFIED list still stands (all ENGINE_HOLD items). In addition, the offset-scan's behaviour under concurrent writers (two clock-ins racing on the same stale session) is engine-only.

Round 2: BUG-1 FAIL -> PASS, BUG-2 FAIL -> PASS (targeted).
