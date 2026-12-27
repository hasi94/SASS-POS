# QA Report: T-044 (HR leave: leave types, entitlements and balances kept as a ledger, requests with half days, approval, rejection, cancellation, revocation, payroll leave read contract)

## Verdict: PASS

Base for the diff: `ddc08c4` (T-041 tip) to `494f7e1` (HEAD, after the review fix round and spec revision 3). 18 operations, no HTTP routes. Every criterion AC-1 to AC-68 was mapped to at least one test that was run; the `[ENGINE]` clauses are NOT VERIFIED (ENGINE_HOLD: no real MySQL or MariaDB was contacted, the held engine tests were not run). qa found no defect in production code: 0 critical, 0 major, 0 minor. Seven observations are listed under "Regression risks / notes". No production file, `.env`, spec, plan, decision file, migration or developer test was touched by qa (`git status` at the end shows only the eleven new files under `packages/hr/tests/Qa/` and this report; the mutation runs were made from copies and restored byte for byte, see the mutant table).

## Test run summary

Commands (all from `modules/host`, a throwaway `APP_KEY` in the process environment, no `.env` read or created, one PHP tool at a time):

- Targeted runs while writing: each QA file alone (all pass; the last of each shown by the final combined run below), the four mutation batches (about 60 file runs), then all eleven QA files with `QaHrSourceRulesTest`, `QaHrLeaveSourceRulesTest`, `ToolchainGroupCoverageTest` and `QaAssertionShapeGuardTest`: 143 tests, 1,784 assertions, 0 failed. (The developer's own leave tests were not run as a separate baseline; they ran inside the closing gate.)
- Closing gate, run once on the final tree, after every qa edit, after Pint and PHPStan were clean on the qa files (an earlier gate attempt failed lint and PHPStan on two of qa's own files, which were fixed and the whole gate was then repeated from the start):
  - `composer lint`: `{"tool":"pint","result":"passed"}`, rc 0 (whole tree).
  - `vendor/bin/phpstan clear-result-cache` then `composer stan`: `[OK] No errors`, rc 0 (all qa files included).
  - `composer deptrac`: Violations 0, Skipped violations 0, Uncovered 1543, Allowed 3288, Warnings 0, Errors 0, rc 0. No new exemption.
  - `composer test` (full Pest): **10 failed, 7,387 warnings, 1 skipped, 1,517 passed (59,927 assertions)**, 2,994.83 s, rc 1. Passed / failed / skipped: 1,517 / 10 / 1. The 7,387 "warnings" are DB-backed cases printed without a `.env`; the mutants prove the assertions ran.
    - 9 env-only (missing `.env`, expected): `HostTestSuiteCollectionTest`, `ModuleMakeAtomicGenerationTest`, `QaGeneratedModuleTestDiscoveryTest`, `QaHostSuiteCollectionProofTest` (2), `QaModuleConnectionRemovalTest`, `QaRegenerationGuardTest` (2), `QaTestSuiteIsolationTest`.
    - 1 baseline: `QaVocabularyRenameSweepTest`; the hit LIST checked, exactly the two known places and nothing else: `.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`. No hit from any T-044 file, qa's included.
    - No `config:cache` timeout flake. No other failure. New failures against the product: none.

QA files (new, eleven, `packages/hr/tests/Qa/`, all `HrLeaveQa<Name>Test.php`, basenames unique in the repository, none spawns a child process so none needs `toolchainGroupFiles()`): Ledger, Requests, Decisions, Reads, Types, Replay, Balances, Access, Payroll, Privacy, Gaps. Run together with `QaHrSourceRulesTest`, `QaHrLeaveSourceRulesTest`, `ToolchainGroupCoverageTest` and `QaAssertionShapeGuardTest`: 143 tests, 1,784 assertions, 0 failed (59 s). The QA files alone are 96 tests (Ledger 8, Requests 11, Decisions 16, Reads 8, Types 8, Replay 7, Balances 8, Access 6, Payroll 10, Privacy 4, Gaps 10).

## Acceptance criteria coverage

"dev" = developer tests (`packages/hr/tests/Leave/...` unless a path is given), "QA" = `HrLeaveQa<Name>Test` (the name is given). Every row was run on the SQLite stand-in; `[ENGINE]` halves are in the NOT VERIFIED list and are not counted as passing.

| AC | Test(s) | Result |
|----|---------|--------|
| AC-1 | dev LeaveTenantSchema, LeaveWidths (listing, columns, decimals, generated marker); HrLeaveEngine held | PASS (stand-in); live listing NOT VERIFIED |
| AC-2 | dev LeaveTenantSchema, LeaveQueryLog, LeaveScenario, LeavePayroll (two tenants, same ids A then B then A); QA Access (two-tenant request id, IDOR across tenants) | PASS |
| AC-3 | dev LeaveMigrationCatalogue, LeaveTenantSchema; host MigrationTreeDiscipline, IdempotencyKeysSchema | PASS; information_schema half NOT VERIFIED |
| AC-4 | dev LeaveTenantSchema (every key, direct insert past the application check, marker); QA Ledger (one entitlement per triple, other year, type, employee, any number of adjustments) | PASS (stand-in); two-engine and live generated column NOT VERIFIED |
| AC-5 | dev LeaveQueryLog, LeaveQueryLogRecorder, LeaveRows; QaHrLeaveSourceRules | PASS |
| AC-6 | `composer deptrac` 0 violations, no exemption; diff scope read (below); QaHrLeaveSourceRules | PASS |
| AC-7 | diff of every pre-existing test the task edited (below): the list is exactly the closed list of D-35, D-42, D-43 and D-56, rows only added, nothing removed or loosened | PASS (whole-tree, widened) |
| AC-8 | `composer check` steps run separately (lint, stan, deptrac, full Pest) | see Test run summary |
| AC-9 | dev LeaveRegistrySync, LeaveAuthorizationMatrix | PASS |
| AC-10 | dev LeaveOperationsSweep, LeaveAuthorizationMatrix; QA Access (the sweep names all 18 directory slices) | PASS |
| AC-11 | dev every slice test, LeaveAuthorizationMatrix; QA Access (18 operations x 5 actors x 16 malformed values = 1,440 calls: every one `not_permitted`, no leave table read, nothing written; platform user with no employee row); QA Decisions (malformed or missing branch before any read on the four decisions; stored branch differing from the stated one; two-stage cancellation naming the right key at each stage) | PASS |
| AC-12 | dev LeavePolicyReader, HrLeaveSettingsWrite (host), QaHrLeaveSourceRules; QA Balances (stored -1, 367, "7", 7.5, true, [3] and a secret string fail closed naming the key never the value; 0 and 366 accepted; default 0 when the row is removed) | PASS |
| AC-13 | dev LeavePolicyReader, RequestLeaveDates; QA Requests (company 7 accepts 7 days back and refuses 8, branch value wins), QA Balances (a changed setting rewrites nothing) | PASS |
| AC-14 | dev CreateLeaveType, LeaveTypeRules; QA Types (defaults, upper-cased code, one audit row) | PASS |
| AC-15 | dev CreateLeaveType, LeaveTypeRules; QA Types (25 invalid bodies, each field named and nothing written; boundary controls 20-character code, 366, 0.5; every required field missing; code in use including a soft-deleted type) | PASS |
| AC-16 | dev UpdateLeaveType, LeaveTypeRules, LeaveRows; QA Types (merged-result rules, `not_updatable_here`, `in_use` for each of the four immutable fields, no-change update writes no audit row and does not move `updated_at`), QA Gaps (pinned by a request alone, by a balance row alone) | PASS |
| AC-17 | dev DeactivateLeaveType, ReactivateLeaveType, ApproveLeave, RejectLeave; QA Decisions (decide, reject, cancel, revoke after deactivation), QA Types, QA Gaps (reactivation restores the ability to request) | PASS |
| AC-18 | dev DeleteLeaveType, LeaveRows; QA Types (each reference kind alone refuses, deactivated with references refuses, code stays reserved) | PASS |
| AC-19 | dev ListLeaveTypes, GetLeaveType; QA Reads (filters, detail fields, soft-deleted `not_found`), QA Gaps (the name filter treats percent, underscore and `!` literally) | PASS |
| AC-20 | dev LeaveLedger, LeaveBalanceSweep, LeaveBalanceFigures, RequestLeaveBalance; QA Ledger (every figure kept by a model in half days and compared with the stored row at 20 checkpoints, the developer's recompute and a raw aggregate written in the test) | PASS |
| AC-21 | dev GrantLeaveEntitlement; QA Ledger (default amount, 0.5 and 366 bounds, years 2000 and current+1) | PASS |
| AC-22 | dev GrantLeaveEntitlement, LeaveThirdPerson; QA Balances (every adjacent pair of the stated order), QA Ledger (self grant, second grant, other triples) | PASS |
| AC-23 | dev AdjustLeaveBalance; QA Ledger (zero, thirds, over 366, notes 2/3/500/501, `+1` then `-1`), QA Gaps (strict parsing of 31 hostile `days` values, 11 good ones, exact sum) | PASS |
| AC-24 | dev AdjustLeaveBalance, LeaveThirdPerson; QA Balances (adjacent pairs, negative type, positive adjustment staying below zero, exactly zero) | PASS |
| AC-25 | dev GetLeaveBalances; QA Reads (own balance only at the stated branch, colleague, other branch, missing branch; soft-deleted employee readable with the view key; ordering; inactive type kept; filters) | PASS |
| AC-26 | dev ListLeaveLedgerEntries; QA Reads (other employee's entries never shown, order with equal `created_at`, paging loses nothing, filters, soft-deleted employee listed) | PASS |
| AC-27 | dev RequestLeaveOrder; QA Gaps (locked day before overlap before balance; standing before branch before type; branch mismatch), QA Requests, QA Types | PASS |
| AC-28 | dev RequestLeaveBasics | PASS |
| AC-29 | dev RequestLeaveBasics; QA Gaps (first key for another refused, second key for oneself refused, requester recorded, both keys) | PASS |
| AC-30 | dev RequestLeaveBasics, LeaveRequestRules, RequestLeaveReplay; QA Requests (26 malformed shapes each naming its field; a missing or malformed branch is `not_permitted`), QA Replay (look-alike ULIDs), QA Gaps (lower-case ids everywhere) | PASS |
| AC-31 | dev RequestLeaveBasics; QA Gaps (on_leave, suspended, soft-deleted, inactive and unknown branch, profile mismatch) | PASS |
| AC-32 | dev RequestLeaveCounting, RequestLeaveDates; QA Types (half day on a no-half-day type, max consecutive days exact), QA Gaps (366 days in a leap year) | PASS |
| AC-33 | dev RequestLeaveDates, LeaveRequestRules; QA Requests (order of the year rules, year bound moves with the clock at the UTC year boundary, backdate 0 and 7, branch midnight to the second, two zones at one instant under three server zones), QA Gaps | PASS |
| AC-34 | dev RequestLeaveCounting, LeaveDayCount; QA Requests (Friday to Monday counts 4, one row per date) | PASS |
| AC-35 | dev RequestLeaveCounting, LeaveAttendanceForLeave, LeaveDayCount; QA Requests (Friday to Monday counts 2, weekend only refused, no roster refused, calendar type accepted) | PASS |
| AC-36 | dev RequestLeaveCounting, LeaveRequestRules; QA Requests (morning half day, unrostered half day refused, Saturday half day on a calendar type) | PASS |
| AC-37 | dev RequestLeaveOverlap, LeaveOverlap; QA Requests (morning and afternoon coexist across types, same period, half against full, containing range, adjacent, rejected and cancelled never block, approved blocks) | PASS; concurrent half NOT VERIFIED |
| AC-38 | dev RequestLeaveBalance; QA Balances (4.5 available against 5 days refused with `4.5000` and `5.0000`, negative type to -0.5 and back, exact fit then half a day over) | PASS |
| AC-39 | dev LeaveTransitionsLedger, RequestLeaveBalance; QA Balances (no entry and no balance row through every transition, grant and adjust refused naming `leave_type_id`) | PASS |
| AC-40 | dev RequestLeaveCounting, LeaveAttendanceForLeave; QA Gaps (a locked Saturday inside Friday to Monday blocks submission; other employee's and outside-range locks do not), QA Decisions (approve, cancel, revoke) | PASS |
| AC-41 | dev RequestLeaveReplay, LeaveReplayPayload; QA Replay (ten sends, trimmed and absent fields replay, replay after approval, rejection, cancellation, employee terminated and deleted, no id means no replay) | PASS |
| AC-42 | dev RequestLeaveReplay; QA Replay (nine single-field differences each conflict and show nothing of the stored request; no-key caller learns nothing) | PASS |
| AC-43 | dev RequestLeaveAtomicity; QA Privacy (a failing audit writer after the change undoes all twelve write operations) | PASS |
| AC-44 | dev RequestLeaveLockOrder (source and query order only), HrLeaveEngine held | stand-in checks PASS; races NOT VERIFIED |
| AC-45 | dev GetLeaveRequest, ListLeaveRequests; QA Reads (field list pinned, every filter, window of 366 accepted, 367 `range_invalid`, reversed `date_order`), QA Access (IDOR across tenants) | PASS |
| AC-46 | dev ApproveLeave; QA Ledger (approve in every mixed order) | PASS |
| AC-47 | dev ApproveLeave, RejectLeave, RevokeLeave, LeaveThirdPerson; QA Decisions (a manager who filed the request and the employee are both refused on approve, reject and revoke; a holder at another branch is `not_permitted`) | PASS |
| AC-48 | dev ApproveLeave; QA Decisions (planted overlap with its controls, balance not re-checked, suspended and deleted employee, order of refusals) | PASS |
| AC-49 | dev ApproveLeave, RejectLeave; QA Decisions (notes 2/3/500/501, null, integer, array; terminated employee's request can be rejected) | PASS |
| AC-50 | dev CancelLeave; QA Decisions (branch midnight to the millisecond, two-stage permission, optional note bounds) | PASS |
| AC-51 | dev CancelLeave; QA Decisions (started plus locked is `leave_started`, unstarted plus locked is `day_locked`, pending never refused for locks, after unlock it succeeds) | PASS |
| AC-52 | dev RevokeLeave, LeaveThirdPerson; QA Decisions (ahead, under way and over, pending is `not_approved`, requester and employee refused) | PASS |
| AC-53 | dev LeaveTransitionsLedger, LeaveTransitions; QA Ledger (every row twice and mixed) | PASS |
| AC-54 | dev ApproveLeave, RejectLeave, RevokeLeave; QA Decisions (locked non-counting Saturday blocks approval, reject never refused) | PASS |
| AC-55 | dev HrLeaveEngine held; per-slice lock probes of the four decisions | stand-in checks PASS; races NOT VERIFIED |
| AC-56 | dev LeaveQueryLog; QA Balances (hash of attendance tables, employees, profiles, roles, access log, branches unchanged across a scripted run) | PASS |
| AC-57 | dev LeaveAttendanceInteraction | PASS |
| AC-58 | dev LeaveAttendanceInteraction; QA Balances (no `perm_version` or employee column moves) | PASS |
| AC-59 | dev NoPayrollLeave, LeavePayrollShape, LeavePayroll; QA Payroll (pinned eight fields in order, four-decimal strings only, 11 bad quantities refused at construction, ranges 366 and 367, 500 and 501 employees) | PASS |
| AC-60 | dev LeavePayroll; QA Payroll (approved only, date then request order, inclusive range ends, cancel and revoke remove dates at once) | PASS |
| AC-61 | dev LeavePayroll; QA Payroll (intersection edges inclusive, deleted employee counts, duplicates counted once, approving the last pending request turns `ready` true) | PASS |
| AC-62 | dev NoPayrollLeave, LeavePayrollShape; QA Payroll (production binds the database implementation, the default answers nothing) | PASS |
| AC-63 | dev LeaveAuditSweep, LeaveOperationsSweep, LeaveRegistrySync; QA Privacy (action, module, subject type and id; replay, refusal and no-change write none; grant and adjust audited with the entry as subject) | PASS |
| AC-64 | dev LeaveWriteFailure, QaHrLeaveSourceRules and every slice test; QA Privacy (sentinel reason and every note: audit rows, log records with a positive control, 14 refusals, and a forced database failure on a request insert, a request update and a ledger insert) | PASS |
| AC-65 | dev LeaveAttendanceInteraction, LeaveQueryLog; QA Balances | PASS |
| AC-66 | dev LeaveListsSweep and the lists; QA Reads (sizes 0, -1, 201, 1000, "0", 1.5, "x", [1] on three lists; foreign and damaged cursors; a cursor of one list refused by the others) | PASS |
| AC-67 | dev LeaveTenantSchema | PASS |
| AC-68 | dev LeaveOperationsSweep, LeaveRefusalSweep; `HrRefusalTest` (51) | PASS |

### Whole-tree widened (AC-7), diff-verified

`git diff ddc08c4..HEAD` over the pre-existing tests: 17 edited, all rows added, nothing removed or loosened except the figures a task must move. host `MigrationTreeDisciplineTest` (80 to 85 tables), `IdempotencyKeysSchemaTest` (top 88 to 93), `QaAccessSchemaShapeTest` and `QaAccessCloseOutSweepsTest` (the five leave tables excluded as T-041's were), `QaAccessHttpSurfaceTest` (three branch-scoped keys added), `QaHrSourceRulesTest` (row class list), `TenantBaselineBuildsTest` (14 foreign keys, one table onto branches), `Helpers.php` (five table names), `HrRegistrySyncTest` (20 to 26 keys, actions appended), `AttendanceRegistrySyncTest`, `AttendanceMigrationCatalogueTest` (88 to 93), `AttendancePolicyReaderTest` (8 to 9 settings), `HrMigrationCatalogueTest`, `HrRefusalTest` (47 to 51, four values added), `HrContractShapesTest` (19 to 26 files, a count only), platform `SeedCoreSettingsTest` (nine registry rows, the leave key added). Also edited and additive (11 lines, 0 removed): access `DatabaseEmployeeStandingsTest` for the one added method of D-56; it is not named in the closed list of D-42 but is covered by AC-6's clause for that method. Outside the HR package the production changes are limited to: the contracts package (`PayrollLeave`, `NoPayrollLeave`, `LeaveDay`, `LeaveTotals`, `LeaveReadiness`, `PayrollLeaveRefused`, `PayrollLeaveRefusal`), access (`existsIncludingDeleted` on the standings contract and its one implementer, D-56), `.env.example` (`APP_REQUIRED_SCHEMA_VERSION` 88 to 93), the catalogue fixture and the five migrations. Within HR attendance: the new `AttendanceForLeave` door, `ShiftResolver::forDates` and `DayRows::lockedDatesInRangeShared` (reads only).

## Defects

None. No failing test, no failing AC, no production defect found.

## Mutation results

56 mutants of production files, each made from a copy (the file's bytes saved, one exact string replaced once, a targeted Pest set run, the bytes put back and the MD5 compared with the saved copy: identical every time), `git status` identical before and after the batches and at the end: no production change. 54 killed, 2 survived as equivalent. Four mutants survived the first run and each needed a new test (marked "test added"); a fifth (E8) was added with that test.

| Group | Mutants | Result |
|---|---|---|
| A limits (`LeaveLimits`) | A1 NOTE_MIN 3 to 2, A2 NOTE_MAX 501, A3 REASON_MAX 501, A4 ENTRY_DAYS_MAX 367, A5 YEAR_MIN 1999, A6 YEARS_AHEAD 2, A7 CONTRACT_EMPLOYEES_MAX 501, A8 CONTRACT_RANGE_MAX 367, A9 MAX_CONSECUTIVE_MAX 367, A10 BACKDATE_DAYS_MAX 367, A12 NAME 151 | killed (QA Ledger, Decisions, Requests, Payroll, Types, Balances) |
| A13 REQUEST_SPAN_MAX 366 to 365 | survived the Requests file (366 days is reachable only in a leap year) | test added (Gaps, leap year 2028 with the clock in 2027), killed |
| A11 `LeaveLimits::CODE` 20 to 21 | survived | EQUIVALENT: the constant is never read; the code width is `Limits::CODE` of the shared input class, which the Types test pins at 20 and 21 characters |
| B rules (third person, overlap, dates, counting, locks, decisions) | B1 requester check removed, B2 employee check removed, B3 cancel `<=` to `<`, B4 stage-2 key named wrongly, B5 half-day exception off (always collides), B6 overlap edge `>=`, B7 half-day type rule off, B8 max length `>=`, B9 backdate `<=`, B10 same-year rule off, B12 negative-allowed ignored at submission, B13 approve ignores requester, B14 approve overlap removed, B15 approve lock range from-only, B16 revoke ignores requester, B17 reject ignores requester, B18 roster check off | killed |
| B11 request-time lock range from to from | survived the Requests file | test added (Gaps, locked non-counting Saturday), killed |
| C reads and entries | C1 balance read of a deleted employee made live-only, C2 ledger list likewise, C3 adjust ignores the type's negative flag, C4 grant self check removed, C5 adjust self check removed | killed |
| D payroll contract | D1 distinct dates not distinct, D2 reversed range with one day of slack, D3 readiness edges strict, D4 days include pending, D5 readiness counts approved | killed |
| E types and settings | E2 negative on a no-balance type allowed, E3 ledger count removed from the in-use update guard, E5 setting upper bound off, E6 reader range check off, E7 note minimum off | killed |
| E1 name filter escaping removed | survived the Reads file | test added (Gaps, percent, underscore and `!` literal), killed |
| E4 request count removed from the in-use guard | survived (the world's ledger and balance rows also pin the type) | test added (Gaps: a request alone, a balance row alone, E8), killed |
| E8 balance count removed from the in-use guard | new | killed |
| F fix round | F1 replay re-check after the lock made a locking read, F4 grant backstop widened (any duplicate reported as already granted) | killed (QaHrLeaveSourceRules and the lock-order test; the developer's grant test) |
| F2, F3, F6, F7 the leave type read after the request is locked, in approve, cancel, reject, revoke | first run against `QaHrLeaveSourceRulesTest` and `RequestLeaveLockOrderTest` only: SURVIVED | killed by the developer's per-slice probes (`ApproveLeaveTest`, `CancelLeaveTest`, `RejectLeaveTest`, `RevokeLeaveTest`, two failing tests each); see note 3 |
| F5 own-balance read of a soft-deleted actor made lenient | survived | EQUIVALENT: a soft-deleted actor holds no permission, so the call is refused `not_permitted` before the branch is reached (QA Reads asserts that) |

Mutants that the stand-in cannot see at all (a lock that compiles to nothing): the after-lock plain reads (D-57) and the lock order (D-58) are held by the source rules and the query-order probes above; the effect is NOT VERIFIED.

## Regression risks / notes

1. **Float input rounds to the stored scale (not a defect, a decision to confirm).** `LeaveDays::parse` accepts a float and formats it with four decimals, so `1.99999` and `2.00004` are accepted as `2.0000` and `0.00001` as zero (run during this QA with a one-off script: 2.00001 gives 2.0000, 1.99999 gives 2.0000, 0.00001 gives 0.0000, 2.4999 is refused). String input is strict (31 hostile strings and floats refused, see AC-23). A caller that sends a JSON number with more than four decimals is rounded, not refused. Spec wording: "a multiple of 0.5". Low risk; owner or architect may prefer strictness.
2. **Fixture-only hazard.** A leave type seeded directly with a lower-case code (the fixture helper does this) makes the update handler see a "change" of `code` on a name-only update and write an audit row. Production cannot hold such a row (codes are upper-cased on write). Not reachable; recorded because it cost one false failure in qa's first audit-count test.
3. **Guard gap, covered elsewhere.** `QaHrLeaveSourceRulesTest` does not pin "the leave type is read before the request is locked" for the four decisions; the developer's per-slice probes do (mutants F2, F3, F6, F7 killed there). If those probes are ever loosened, nothing else catches the order on the stand-in.
4. **Unused constants.** `LeaveLimits::CODE` (and the sibling width constants not read by any class) are never read; the real width is the shared one. Harmless; a mutation of them is silent.
5. **Permissions follow standing.** A suspended, terminated or soft-deleted employee loses every permission (access's rule), so such an actor is refused `not_permitted` before any leave rule: AC-25's "own balance of a soft-deleted employee is `not_found`" is in practice `not_permitted`. Consistent with the spec's intent ("it needs a live employee"); stated so that nobody writes the other expectation.
6. **AC-32 "366 accepted and 367 refused (within one year)".** 367 is unreachable (the same-year rule fires first) and 366 only exists in a leap year; with the clock in 2027 a full 2028 request counts 366 and is accepted (qa test). The 367 half is the unreachable protective bound.
7. **Concurrent runs share one fixture directory.** Two Pest processes in one worktree fail each other with `database is locked` and unlink warnings (qa caused one such false failure by overlapping a filtered run with a file run). Never overlap gate runs or ad-hoc Pest runs in a worktree.

## NOT VERIFIED (ENGINE_HOLD)

- AC-1 live listing on a real engine; AC-3 `information_schema` half; AC-4 two-engine comparison and the live behaviour of the stored generated marker column and its unique key on MySQL and MariaDB (the stand-in shows it nullable, set to the employee id on an entitlement, null otherwise, refusing an insert that names it, refusing a second entitlement with the application check bypassed).
- AC-37, AC-44 and AC-55 concurrency: two simultaneous overlapping requests, two requests racing for the last days, two sends of one id, a grant racing a request, an approval racing a cancellation or the payroll lock. The employee-row lock, the type-before-request order (D-58), and the plain pre-insert reads (D-57, a locking read of an empty range takes a gap lock) are checked by source rules, query order and the mutants above, never by an engine. The held `HrLeaveEngineTest` was not run.
- The stated residuals D-54 (deadlock order against access seat-count and HR profile writers) and D-65 (two simultaneous type creations) cannot be shown without an engine.

## History

Run 1: PASS (no defect; two qa files needed Pint and PHPStan fixes before the closing gate, nothing in production).
