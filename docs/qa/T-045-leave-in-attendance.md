# QA Report: T-045 (HR: approved leave shown in attendance days)

## Verdict: FAIL

One existing test is red on this branch and it is not an environment failure: `modules/host/tests/Feature/BranchForeignKeysContractRunTest.php` (two cases, T-011's run-schedule test, not edited by this task and not in the architect's predicted-red table) refuses the new contract migration (version 95), because the test's fixed schedule of stops has no stop at version 94. It fails the same way when run alone (506 s), so it is not the `config:cache` load flake. One defect: **BUG-1 (major)**. Every acceptance criterion AC-1 to AC-54 is mapped to at least one passing test, nothing in production code is wrong, and the rest of the closing gate is as expected; AC-9 (`composer check` exits 0) does not hold until BUG-1 is fixed.

Summary: 0 critical, 1 major, 0 minor. 47 new QA tests in 4 files (906 assertions), 94 distinct mutants (97 runs), 10 pins the shipped suite lacked now added. `git status` at the end shows only the five new files under `packages/hr/tests/Qa/` and this report as non-memory changes: no production file, no developer test, no fixture, no `.env` was touched by qa.

## Acceptance criteria coverage

"dev" = a developer test (path under `packages/hr/tests/` unless a host path is given). "QA" = a file of this run (`packages/hr/tests/Qa/HrLeaveAttendanceQa<Name>Test.php`: Door, Operations, Month, Bounds). Every row was run on the SQLite stand-in; `[ENGINE]` halves are in the NOT VERIFIED list and are not counted as passing.

| AC | Test(s) | Result |
|----|---------|--------|
| AC-1 | dev Attendance/Schema/AttendanceLeaveColumnsSchemaTest (listing, one extra and one missing column control), AttendanceTenantSchemaTest, LeaveTenantSchemaTest; HrLeaveEngineTest held for the live listing | PASS (stand-in); live listing NOT VERIFIED |
| AC-2 | dev AttendanceLeaveColumnsSchemaTest (unknown link refused, real one accepted, deleting a named request refused, DECIMAL(18,4), kernel helper); host TenantDecimalPrecisionTest | PASS; two-engine comparison NOT VERIFIED |
| AC-3 | dev AttendanceLeaveMigrationCatalogueTest (two rows 94 expand, 95 contract, no exemption, fixture equals tree, earlier checksums, `.env.example` 95), AttendanceLeaveColumnsSchemaTest (dangling link refused with table, column and count; key present skipped; second run applies nothing); host MigrationTreeDisciplineTest, MigrationSourceRulesTest | PASS; `information_schema` half NOT VERIFIED |
| AC-4 | dev AttendanceLeaveColumnsSchemaTest (counts and a hash of every pre-existing column before and after, old days read null link and zero) | PASS (stand-in); populated-table engine case held |
| AC-5 | dev AttendanceLeaveColumnsSchemaTest (no banned column or token), LeaveForAttendanceTest (A then B then A); **QA Bounds** (a tenant-A refresh and a tenant-B refresh over the same employee, request and branch ids and dates: each writes only its own leave, A unchanged after B) | PASS |
| AC-6 | host QaHrLeaveAttendanceDoorsTest (D1 to D7, planted controls); `composer deptrac` (below); diff scope read by QA (no route, no operation, no new contract file; contracts package changes are `AttendanceDay`, `AttendanceTotals`, the default's docblock); grep by QA: only `DayRecalculator`, `DayRebuilder`, `DatabasePayrollAttendance` import a `Leave\Days` class, no attendance file names a leave table, no leave file names an attendance table | PASS |
| AC-7 | host/hr pins not edited and green: HrRegistrySyncTest, HrRefusalTest (51), AttendanceRegistrySyncTest, SeedCoreSettingsTest, the two operations sweeps | PASS (in the gate) |
| AC-8 | diff of every pre-existing test file the task edited, by kind (section "AC-8 by kind" below) | PASS |
| AC-9 | `composer check` steps (Test run summary): lint, stan, deptrac pass; the full Pest run has one defect outside the baseline, BUG-1 | **FAIL (BUG-1)** |
| AC-10 | dev LeaveForAttendanceTest (pending, rejected, cancelled one at a time), AttendanceLeaveRecalculatorTest; **QA Month** (oracle: quantities and link against plain queries for 126 employee-dates over three seeds) | PASS |
| AC-11 | dev AttendanceLeaveRecalculatorTest (ex. 1), LeaveDayRefreshTest | PASS |
| AC-12 | dev ex. 2, 15; **QA Operations** (two halves, same paid type and paid plus unpaid, both creation orders) | PASS |
| AC-13 | dev ex. 5, LeaveDayRefreshTest (the cancelled control) | PASS |
| AC-14 | dev AttendanceLeaveStatusTableTest; **QA Operations** (real clock events, six rows) | PASS |
| AC-15 | dev AttendanceLeaveStatusTableTest, ex. 9 and 13; **QA Operations** (a morning half and an afternoon half through clock events, a colleague with no leave as control) | PASS |
| AC-16 | dev AttendanceLeaveStatusTableTest (every row); **QA Month** (status oracle on every generated day) | PASS |
| AC-17 | dev ex. 3, 4; **QA Operations** (10:30 to 15:00 on whole-day leave: both facts kept, flagged, nothing changed) | PASS |
| AC-18 | dev AttendanceLeaveTriggersTest (revoke, void both punches, unrelated event, a correction that keeps the work) | PASS |
| AC-19 | dev AttendanceLeaveTriggersTest, ex. 22 to 24; **QA Bounds** (the stored reason read while the session goes stale, then the rebuild stores the other) | PASS |
| AC-20 | dev AttendanceLeaveStatusTableTest, LeaveAttendanceWritesTest (AC-50 cases); **QA Operations** (600 minutes with whole-day, morning half and no leave; 300 minutes on an afternoon half; the approval and the revocation leave the record, the minutes and the audit rows untouched) | PASS |
| AC-21 | dev ex. 17, LeaveDayRefreshTest (Friday to Monday), AttendanceLeaveMonthTest (AC-41 sweep); **QA Month** (weekends under calendar types) | PASS |
| AC-22 | dev ex. 15, AttendanceDayLeaveTest, LeaveDayRefreshTest; **QA Operations** (revoking the linked half moves the link and the quantity; the last revoke removes a future row), **QA Month** (largest share then lowest id oracle) | PASS |
| AC-23 | dev ex. "no leave, nothing changes", the T-041 day suites unedited | PASS |
| AC-24 | dev AttendanceLeaveRecalculatorTest (one day flips `final`), AttendanceLeaveReadsTest; **QA Bounds** (to the millisecond, and nothing else of the day moves) | PASS |
| AC-25 | dev LeaveDayRefreshTest, AttendanceLeaveTriggersTest | PASS |
| AC-26 | dev LeaveDayRefreshTest, LeaveDayRefreshAtomicityTest (soft-deleted employee); **QA Operations**, **QA Bounds** (the cancel cut-off at 18:29:59.999 and 18:30:00.000 UTC, the cutoff of the owed absent row at 23:59:59.999 and 00:00:00.000) | PASS |
| AC-27 | dev LeaveDayRefreshTest (Friday and Monday only); **QA Door** (a request with no counted date through approval, approved cancellation and revocation: no `attendance_days` statement; the door's empty list, 0 and 367 dates, 366 accepted, dates unordered and repeated) | PASS |
| AC-28 | dev LeaveAttendanceWritesTest | PASS |
| AC-29 | dev LeaveDayRefreshTest; **QA Door** (the door beside a locked date: reported, untouched, the neighbour written) | PASS |
| AC-30 | dev LeaveDayRefreshAtomicityTest (audit failure, forced gateway failure, unreadable zone) | PASS |
| AC-31 | dev AttendanceLeaveTriggersTest (seven triggers, reproduction after each, the mutation control); **QA Operations** (shuffled order) | PASS |
| AC-32 | dev LeaveDayRefreshAtomicityTest; **QA Operations** (ten placements of three approvals among four clock events, equal to the canonical order, each also equal to its reproduction) | PASS; true concurrency NOT VERIFIED |
| AC-33 | dev AttendanceLeaveRemovalTest (each of the five conditions alone), LeaveAttendanceWritesTest, door rule D5; **QA Door** (record of every status and of a type the code does not build keeps the row; scenario of every recalculating operation under the log: one delete, on `attendance_days`, inside the door; the helper fails closed for an unknown or locked id) | PASS |
| AC-34 | dev AttendanceLeaveRebuildTest; **QA Operations** (no employee named: an old absent row corrected, a locked row skipped and counted, an employee walked for leave alone) | PASS |
| AC-35 | dev AttendanceLeaveRebuildTest (rebuilding equals approving on clean data); **QA Operations** | PASS |
| AC-36 | dev AttendanceLeaveMonthTest (scripted month, mutation controls), AttendanceDeterminismTest; **QA Month** (every stored day of three generated fortnights reproduced), **QA Operations** | PASS |
| AC-37 | dev AttendanceLeaveReadSetTest (tables read, the independent recompute sweep, the ledger mutation), AttendanceLeaveReadCountTest (once per range); **QA Month** (an independent oracle) | PASS |
| AC-38 | dev AttendanceLeaveContractTest (19 names by reflection and source, both mutation controls, 16-argument equals the defaults), AttendancePayrollShapeTest | PASS |
| AC-39 | dev AttendanceLeaveContractTest, AttendanceContractValuesTest; **QA Bounds** (20 malformed quantities for each of the two fields, with and without a link; a float; every inconsistent pair; seven status spellings; the large and the smallest accepted) | PASS |
| AC-40 | dev AttendanceLeavePayrollTest (3 on leave, 2.0000, 0.5000); **QA Bounds** (23 halves summed exactly: 9.5000 and 2.0000; malformed sums, keys and counts refused; the sums default to zero) | PASS |
| AC-41 | dev AttendanceLeaveMonthTest (scripted month and the half-a-day mutation); **QA Month** (generated fortnights, the two contracts agree on every date, 126 employee-dates) | PASS |
| AC-42 | the T-044 payroll leave tests are not edited (diff) and pass | PASS |
| AC-43 | dev AttendanceLeaveContractTest (default answers), NoPayrollAttendanceTest | PASS |
| AC-44 | dev AttendanceLeaveReadsTest, AttendanceLeaveMonthTest (status filter); **QA Bounds** (the stored reason on a read) | PASS |
| AC-45 | dev AttendanceLeavePayrollTest (six cases); **QA Bounds** (a rostered date that also has leave and no row counts once: 6 not 7) | PASS |
| AC-46 | dev AttendanceLeavePayrollTest (lock, refusals, unlock) | PASS |
| AC-47 | host HrLeaveEngineTest (held), QaHrLeaveAttendanceDoorsTest (source half) | NOT VERIFIED (engine); source half PASS |
| AC-48 | host QaHrLeaveAttendanceDoorsTest (D2, D4, D6 with planted controls), LeaveForAttendanceTest (no statement is marked locking) | PASS; effect NOT VERIFIED |
| AC-49 | dev LeaveDayRefreshAtomicityTest (only the leave key completes; every attendance key without it is `not_permitted`) | PASS |
| AC-50 | dev LeaveAttendanceWritesTest; **QA Bounds** (an independent literal list of the sixteen audit fields before and after, no quantity, no punch instant, no request reason in any row), **QA Operations** (one audit row per decision around an unchanged overtime record) | PASS |
| AC-51 | dev LeaveAttendanceWritesTest, LeaveQueryLogTest (K3), LeaveDoorLog controls; **QA Door** (every recalculating operation under the log) | PASS |
| AC-52 | dev LeaveDayRefreshAtomicityTest, LeaveAttendanceInteractionTest (K4) | PASS |
| AC-53 | **QA Bounds** (four one-millisecond flips: the owed-absent cutoff, `final`, the start of a cancellation, `recalculated_at` from the injected clock); no test sleeps | PASS |
| AC-54 | the register is mapped below | PASS |

### AC-8 by kind (diff `502b0d2..HEAD`, 21 pre-existing test files edited)

Method: `git diff -U1 502b0d2 HEAD` over every file with status `M` under a tests directory, read line by line. Every removed line was matched to a line that replaces it. Nothing was loosened beyond what each kind allows; liveness controls and mutation controls are intact.

| Kind | Files | Verdict |
|---|---|---|
| K1 whole-tree, widened (inventory, listing, version, value sets) | host `IdempotencyKeysSchemaTest` (top 93 to 95, phase contract), host `TenantBaselineBuildsTest` (one foreign key row added); hr `AttendanceTenantSchemaTest` (three columns, nullable `leave_request_id`, 23 keys not 22, index, the one stated removal `leave_request_id` leaves the deferred list, and the prior-tree case's extra exclusion `2026_11_30_0045`), `AttendanceMigrationCatalogueTest` (95 rows), `AttendanceValueSetsTest` (`on_leave`, `worked_on_leave` appended), `ListAttendanceDaysTest` (item gains the three fields; the refused status filter moves from `on_leave` to `holiday`, which stays refused), `LeaveMigrationCatalogueTest`, `HrMigrationCatalogueTest` | rows only added, as D-26 and D-42 say; the two stated K1 extras are exactly as worded |
| K2 whole-tree, widened (published contract shape, values, defaults) | hr `AttendancePayrollShapeTest` (16 to 19 in three places, the twentieth-parameter mutation control rewritten on the new last line, three words added to the banned list), `AttendanceContractValuesTest` (the unknown status becomes `holiday`; a new separate case refuses `on_leave` with no link; five statuses; five keys), `NoPayrollAttendanceTest` (five keys, both sums), `AttendancePayrollTest` (the `on_leave` key in the two expected totals lines) | widened in both directions on purpose; no assertion dropped |
| K3 revised by design (T-044 query-log and unchanged-tables rules) | hr `LeaveQueryLogTest` (`attendance_days` and `overtime_records` leave the untouched list; the door log judges them instead; mutation controls added for a write outside the door and a write to `attendance_records`), `LeaveTenantSchemaTest` (T-044 AC-1 and AC-2: the prior-tree comparison excludes the `0045` files and allows exactly the three new `attendance_days` columns; `leave_request_id` is absent from every attendance table but the day table) | revised by design |
| K4 revised by design (T-044 interaction) | hr `LeaveAttendanceInteractionTest` (the colleague comparison now differs only in the six leave columns; the rebuild before and after approval; vocabulary and 19 fields) | revised by design |
| K5 revised by design (determinism sweep) | hr `AttendanceDeterminismTest` (two leave requests added to the scripted month by fixture, the junk overwrite also covers the three leave columns, `on_leave` and an unpaid half asserted present, mutation control kept) | revised by design |
| Instrument, widened (D-42) | hr `AttendanceSeed.php` (`day()` stays insert-only: its body is unchanged, only the docblock; one new helper `dayUpdate()` that asserts the row exists, refuses a change of its key, and updates only the named columns) | as ruled |
| Instrument call sites (D-42, "tests that edit a day an approval already wrote use an explicit update helper") | hr `CancelLeaveTest` (2 lines), `RevokeLeaveTest` (1 line), `Qa/HrLeaveQaDecisionsTest` (2 lines): `AttendanceSeed::day(` becomes `AttendanceSeed::dayUpdate(` for a date an approval wrote; these three files are not in K1 to K5 by name, the D-42 clause covers them; **reported as an observation, not a defect** | clause-covered |
| Engine, appended, held | host `HrLeaveEngineTest` (338 lines added, 0 removed, five new `[ENGINE]` cases appended, none run) | as ruled |

Nothing else of the pre-existing tests was edited: the files not listed above show no diff.

### Register of revised criteria (AC-54): each has a test that proves the revised wording

| Register row | Proof |
|---|---|
| T-041 data table, deviation | AttendanceLeaveColumnsSchemaTest; AttendanceValueSetsTest |
| T-041 AC-2 (banned columns) | AttendanceTenantSchemaTest (only `leave_request_id` leaves the list; `holiday_id` and the rest stay), AttendanceLeaveColumnsSchemaTest (AC-5 half) |
| T-041 AC-40 (atomic) | LeaveDayRefreshAtomicityTest |
| T-041 AC-56 (late, early) | AttendanceLeaveStatusTableTest; QA Operations |
| T-041 AC-57, D-18 (status order) | AttendanceLeaveStatusTableTest; QA Month |
| T-041 AC-58, D-22 (which rows) | AttendanceLeaveRecalculatorTest (ex. 17, future date); AttendanceLeaveRebuildTest; QA Month |
| T-041 AC-60 (needs review) | ex. 3, 22 to 24; AttendanceLeaveTriggersTest; QA Bounds |
| T-041 AC-61 (rebuild) | AttendanceLeaveRebuildTest; QA Operations (no employee named; first and last date of the range) |
| T-041 deferred-column list | AttendanceTenantSchemaTest |
| T-041 AC-62 (determinism) | AttendanceDeterminismTest, AttendanceLeaveMonthTest, AttendanceLeaveReadSetTest; QA Month |
| T-041 AC-66 (reads) | AttendanceLeaveReadsTest |
| T-041 AC-67 (contract) | AttendanceLeaveContractTest, AttendancePayrollShapeTest; QA Bounds |
| T-041 AC-69 (readiness) | AttendanceLeavePayrollTest; QA Bounds |
| T-041 AC-71 (default) | AttendanceLeaveContractTest, NoPayrollAttendanceTest |
| T-041 D-29, D-49 (no deletion) | AttendanceLeaveRemovalTest; QA Door |
| T-044 AC-1, AC-2 | LeaveTenantSchemaTest |
| T-044 AC-6 | QaHrLeaveAttendanceDoorsTest |
| T-044 AC-43 | LeaveDayRefreshAtomicityTest |
| T-044 AC-46, AC-50, AC-52 | LeaveDayRefreshTest; QA Operations |
| T-044 AC-51, AC-54 | LeaveDayRefreshTest (`day_locked`, no attendance statement); QA Door |
| T-044 AC-55 | HrLeaveEngineTest (held) |
| T-044 AC-56, AC-65 | LeaveQueryLogTest, LeaveAttendanceWritesTest; QA Door |
| T-044 AC-57, AC-58 | LeaveAttendanceInteractionTest |
| T-044 D-5, D-25, D-26 | superseded in the code, covered by the rows above |

## Test run summary

Environment: Windows, PHP 8.2.12 (`E:\xampp\php\php.exe`), a throwaway `APP_KEY` in the process environment, no `.env` read or created, SQLite stand-in, ENGINE_HOLD (no MySQL or MariaDB contacted, the held engine cases never ran). Base `502b0d2`, HEAD `6644678` (review fix round included).

QA files (new, `packages/hr/tests/Qa/`; basenames unique in the repository; none spawns a child process, so none needs `toolchainGroupFiles()`):

| File | Tests | What it is |
|---|---|---|
| `HrLeaveAttendanceQaDoorTest.php` | 13 | the refresh door and the one deletion, black box: guards, bounds, order, a locked date, no-counted-date decisions, an overtime record of every status, every recalculating operation under the query log, a locked day the decision did not see |
| `HrLeaveAttendanceQaOperationsTest.php` | 19 | a day through real handlers only: both halves through clock events, two half-day requests (four orders), the link after a revocation, overtime unchanged, a night shift beside leave, ten placements of three approvals among four clock events, the rebuild with no employee named, first and last date of the range |
| `HrLeaveAttendanceQaMonthTest.php` | 3 | a seeded generated fortnight (three seeds, 3 employees, 14 dates: 126 employee-dates, 88 with leave) judged by an oracle written from the spec with plain queries, reproduced day by day, compared with the leave contract |
| `HrLeaveAttendanceQaBoundsTest.php` | 12 | contract values, totals, exact sums, four one-millisecond flips, tenant isolation, the audit row, readiness counted once, the stored reason read while a session goes stale |
| `HrLeaveAttendanceQaWorld.php` | n/a | shared instrument (not a test file) |

Targeted runs: the four QA files with `QaAssertionShapeGuardTest`, `QaHrSourceRulesTest`, `QaHrLeaveSourceRulesTest`, `QaHrLeaveAttendanceDoorsTest` and `ToolchainGroupCoverageTest`: 105 tests, 1,313 assertions, 0 failed (the "warnings" are DB-backed cases printed without a `.env`). The QA files alone: 47 tests, 906 assertions, 0 failed. The developer's new T-045 files (non-schema): 143 tests, 0 failed.

Closing gate (run once, from `modules/host`, after every QA edit, with Pint and PHPStan clean on the QA files first; no other Pest process of mine was running):

- `composer lint` (whole tree, `pint --test .. ../../packages`): `{"tool":"pint","result":"passed"}`, rc 0.
- `vendor/bin/phpstan clear-result-cache`, then `composer stan`: `[OK] No errors`, rc 0 (the QA files included).
- `composer deptrac`: Violations 0, Skipped violations 0, Uncovered 1548, Allowed 3299, Warnings 0, Errors 0, rc 0. No new exemption.
- `composer test` (full Pest, the gate's own invocation), rc 2: **12 failed, 7,565 warnings, 1 skipped, 1,544 passed (63,732 assertions)**, 5,791.95 s (96.5 min). Passed / failed / skipped: 1,544 / 12 / 1. The 7,565 "warnings" are DB-backed cases printed without a `.env`.
  - 9 env-only (the missing `.env`, expected): `HostTestSuiteCollectionTest`, `ModuleMakeAtomicGenerationTest`, `QaGeneratedModuleTestDiscoveryTest`, `QaHostSuiteCollectionProofTest` (2), `QaModuleConnectionRemovalTest`, `QaRegenerationGuardTest` (2), `QaTestSuiteIsolationTest`.
  - 1 baseline: `QaVocabularyRenameSweepTest`; the hit LIST was checked and is exactly the two known places and nothing else: `.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`. No hit from any T-045 file, QA files and this report included.
  - **2 defects: `BranchForeignKeysContractRunTest` (BUG-1).** Re-run alone: 2 failed, 4 warnings (80 assertions), 506 s, rc 2, the same refusal. Not a flake.
  - No `config:cache` timeout flake. No other failure. With BUG-1 fixed the expected result is 10 failed (the nine and the baseline).
- Gate headroom: the test step printed `FLEXIPOS-GATE-LOW-HEADROOM step=test ratio=1.35` (5,792 s elapsed against a 7,800 s limit, below the required 2x of D-1). The machine was shared with other agents' Pest runs for the whole step (the T-044 gate took 2,995 s here); two cases of `BranchForeignKeysContractRunTest` alone took 111 s and 89 s. Noted for the lead, not a T-045 defect.

## Defects

### BUG-1 (major) | AC-8, AC-9 | failing test: `modules/host/tests/Feature/BranchForeignKeysContractRunTest.php`, the cases "it takes a tenant at T-011s top carrying T-010 data to the top in exactly four runs, every seeded row unchanged (AC-4)" and "it takes a fresh tenant at version 0 to the top, in five runs because each earlier contract step has the same rule (AC-4)"

- Steps: from `modules/host`, `vendor/bin/pest tests/Feature/BranchForeignKeysContractRunTest.php` (with a throwaway `APP_KEY`). Also red inside `composer test`.
- Expected: green, as at the T-044 tip. The file's own rule: every contract step of the shipped tree needs a run of its own, so the test stops one version before each (`bfkRunT011Top() - 1`, `bfkRunV() - 1`, `bfkRunT029V() - 1`, `bfkRunT030V() - 1`, then the top). T-029 and T-030 each added their stop when they added their contract file (commits `dfe1909`, `86e8a09`).
- Actual: `MigrationRunRefused`: "The contract migration [2026_11_30_004502_add_attendance_day_leave_request_foreign_key] (version 95) cannot be planned while these tenants are below version 94: tenant-a". T-045's new contract file (version 95) is a fifth contract step the test's schedule does not stop in front of, so its last run (to the top) starts from 93 and the planner refuses it. The first case stops at `bfkRunT030V() - 1` and then runs to the top; the second runs `$stops = [..., bfkRunT030V() - 1, null]`.
- Suspected location and fix: the test's run schedule, `BranchForeignKeysContractRunTest.php` lines 299 to 365 (the four-run case: add a run to `version 94`, a helper like `bfkRunT029V()` that names `2026_11_30_004502_add_attendance_day_leave_request_foreign_key`, and "four runs" becomes "five") and line 377 (the five-run case: add the stop, "five runs" becomes "six"). The production behaviour is correct and by design (D-24: no tenant may take the contract step before the expand step; the operator runs `tenant:migrate --all --to=94` first); only the test's schedule is stale. The test is not in the closed kinds K1 to K5 and not in the architect's predicted-red table, so per AC-8 it is reported to the architect and was not edited by qa.
- Why the developer's checks missed it: no full gate had been run with the contract file on the branch (the review notes say so); the file is slow (about 100 s a case) and lives in the host, outside the HR targeted lists.

## Mutation results

Method: 94 distinct mutants of 19 production files (97 runs, three source-rule mutants were run both ways). Each is one exact string replacement (two for an order change), served from a copy through a prepended autoloader, so the production tree is never written. A byte-identical control through the same bootstrap passed, and every mutant printed `MUTANT-SERVED=yes`; the md5 of the production file was identical before and after every run. The 8 mutants of the source-scan rules cannot be shown that way (those rules read the file on disk), so they were edited in place and restored, with an md5 and a byte compare after each (all identical) and `git status` clean of production files at the end. Pass 1 ran against the developer's tests (a targeted set of 5 to 12 files that includes the two door and source rule files), pass 2 ran each survivor against the four QA files.

| Group | Mutants | Against the shipped suite | With the QA files |
|---|---|---|---|
| A. Pure day rules (`DayLeave`, `LeaveDayRules`, `DaySummary`; m01 to m19): link tie and order, whole-day threshold, which half excuses late and which early, the paid flag, a zero-half share, a half day always on leave, any leave as whole, a flag on a half day or with no clock-in, the order of the two reasons, late or early not excused, a clock-in needing a clock-out, status ignoring leave, overtime reduced by leave | 19 | 19 killed | not needed |
| B. Recalculator and writer (m20 to m33): refresh ignoring the lock, deleting an owed absent row, a row with leave, a row with punches, a row an overtime record names, the overtime check restricted to `pending`, a locking overtime read in the refresh and in the writer, the rebuild skipping leave-only rows, the clock event ignoring leave, the link never written, the quantities swapped, the once-per-range leave read lost, the request's branch | 14 | 12 killed; **m25 survived** (overtime check restricted to `pending`); **m33 survived, equivalent** (the `$fallbackBranchId` parameter is passed by no caller) | m25 killed (Door, five record variants) |
| C. The door `AttendanceForLeave` (m36 to m44, n02, n10): transaction guard, the 366 bound, the empty list, owed never, leave ignored, a locked date not reported, a range of the first date only, no sort, no de-duplication, per-date leave reads | 11 | 6 killed; **m36, m37, m38, m43, m44 survived** | all five killed (Door) |
| D. The rebuild walk (m45, m46b, m47, m48, n01, n11): leave employees, leave dates, leave ignored, the owed cutoff, per-date leave reads, a truncated range | 6 | 6 killed | not needed |
| E. The leave read and its two gateway queries (m50 to m55): pending read, from exclusive, to exclusive, overlap bounds, any status | 6 | 5 killed; **m54 survived** (the last date of the range as the only reason to walk an employee) | m54 killed (Operations) |
| F. Handlers (m56 to m64, n07, n15): refresh removed from approval and revocation, a refresh on a pending cancellation, none on an approved cancellation, the empty-dates skip removed in all three, refresh before the status update, refresh after the audit row, a locked date swallowed | 11 | 9 killed; **m62 survived** (cancel handler's empty-dates skip), **m64 survived** (a locked date swallowed) | m62 and m64 killed (Door) |
| G. Payroll read, reads, rows and contract (m70 to m75, m80 to m83, m90 to m96, n08, n12): link dropped, quantities swapped, totals from the wrong side, readiness without leave dates, **readiness without de-duplication**, unsettled ignoring the flag, the read session's link and quantities, the lock clause and fail-closed count of the one deletion, every constructor invariant of the day and of the totals | 19 | 18 killed; **m74 survived** | m74 killed (Bounds: 6, not 7) |
| H. Source-scan rules, in place (i01 to i08): the rebuilder or the door calling the deletion or the rebuild, a data call before the employee lock, an attendance file importing a leave class it may not, a leave class naming the day table, a second delete in the day gateway, a leave identifier in the overtime threshold, a second refresh in a handler | 8 | 8 killed by the door and source rule files; the autoload twins n03, n04 and n06 "survived" only because those rules read the disk | n/a |
| Harness faults, not mutants | m46 (an exact string that matched nothing, re-run as m46b); the first run of m70 to m75 and m90 to m96 (a Pest folder-plus-file registration error, re-run as the `-r` series) | | |

Totals: 75 of the 86 autoload mutants were killed by the shipped suite; the 11 survivors are m25, m33, m36, m37, m38, m43, m44, m54, m62, m64, m74; 10 of them are killed by the new tests and m33 is equivalent. All 8 in-place mutants are killed.

Not run for time (the machine was shared and a mutant run went from 40 s to 5 min): n05 (a locking read added to the leave read; the developer's lock-marking case already checks "no statement is locking"), n09 (the owed-date range of the door), n14 (the lock-state read selecting the whole row; its column list is pinned by a developer test). n13 was never built.

What the shipped suite does well: the status, link, excuse and flag rules are pinned from several sides (m01 to m19 are killed by 1 to 21 tests each), the lock order and the door rules are carried by the two source-rule files and the runtime probes (m20, m26, m31, m39, m56 to m59, m63, n07 and all of i01 to i08), and the read-once-per-range fix by the read-count test (m32, n01, n02).

## Regression risks / notes

1. **Dev suite blind spots (all closed by the new tests, none a defect).** The refresh door's transaction guard, its 366 bound, its refusal of an empty list and its handling of unordered or repeated dates were pinned by no developer test. An overtime record of a status other than pending was not shown to keep a row (the fix round tested any type only). The last date of a rebuild range as the only reason to walk an employee, a rostered leave date counted once by readiness, the cancel handler's skip for a request with no counted date, and a locked date reaching the refresh were also unpinned.
2. **AC-27, first sentence** (a request with no counted date completes and writes no `attendance_days` row) was reached by the developer tests only indirectly (fixture requests in a query-log scenario); it is now pinned directly for all three decisions in `HrLeaveAttendanceQaDoorTest`.
3. **Dead parameter.** `DayRecalculator::recalculate(..., $fallbackBranchId)` and `writeDay` carry a branch fallback no caller passes (D-34 removed the caller fallback). Harmless; a later clean-up.
4. **AC-8 call sites.** Three pre-existing tests (`CancelLeaveTest`, `RevokeLeaveTest`, `Qa/HrLeaveQaDecisionsTest`) changed `AttendanceSeed::day(` to `dayUpdate(` for a date an approval wrote. They are not in K1 to K5 by name; the D-42 clause covers them, and the change is stronger than before (the helper asserts the row exists).
5. **Singleton clock.** The container's `PayrollAttendance` keeps the clock it was built with. Production has a real clock; a test that moves the fixed clock must forget the instance (QA Bounds does).
6. **A revoked request is stored with status `cancelled`** (T-044); its audit action says `leave_revoked`. Not a T-045 matter; stated because a test author expects otherwise.
7. **Unnamed rebuild bound.** The 500-employee bound applies to a named list only; the set a rebuild with no employee named walks (punch, assignment or leave overlap) is unbounded, as in T-041. The leave part adds employees to it. Not new.
8. **Shared machine.** Another agent's Pest run (another worktree) was present for most of this run; no cross-talk was seen (each worktree has its own fixtures), but the timings are not representative.

## NOT VERIFIED (ENGINE_HOLD: no real MySQL or MariaDB was contacted and no held engine case was run)

- AC-1 live listing of `attendance_days` on an engine; AC-2 the two-engine comparison; AC-3 the `information_schema` half (char(26) `ascii_bin`, decimals, RESTRICT, the index present, and whether the contract file's key reuses the expand file's index); AC-4 every existing row keeping its columns across the two files on a populated table, and a second run applying nothing, on an engine.
- AC-32 and AC-47: an approval racing a clock event for one employee and date, a revocation racing a correction approval, two approvals of one request, an approval racing a payroll lock of the same dates; every decision and every attendance write taking the employee row first and the day rows after. The source rules and the query-order probes show the order on the stand-in; the lock itself compiles to nothing there.
- AC-48 effect: plain reads after the employee lock seeing all committed work, and no gap lock from a leave read or from the refresh's inserts.
- D-37: two decisions for employees adjacent in id order deadlocking on gap locks, and one retry absorbing it.
- D-45: the expand migration after a failure between its column and its index statements on MySQL.
- Decimal round trips of the two quantity columns on MySQL (the stand-in returns numbers; the code reads exact ten-thousandths from both shapes, and that is tested).
- The five held `[ENGINE]` cases appended to `HrLeaveEngineTest` (AC-1, AC-2 with AC-3, AC-4, AC-47, AC-47 with D-37) were read, not run.

## History

Run 1: FAIL (BUG-1, one stale run schedule in a pre-existing host test; everything else PASS). Re-run after the fix: re-run `BranchForeignKeysContractRunTest` alone, then the full gate; expected 10 failed (the nine env-only and the baseline sweep).
