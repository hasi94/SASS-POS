# Code review: T-050 salary assignments, overrides, reads and the calculation operation

Reviewed by `reviewer` (read-only), saved by the lead. Range `9153da8..9babd35`, branch `ai/T-050-salary-assignments-k`, 2026-12-27. Line numbers are those at `9babd35`.

## Verdict: APPROVE

No Critical finding and no defect found in production code. Three warnings, all tests or rules that would let a regression through.

## Warnings

| # | Where | Problem | Fix |
|---|---|---|---|
| W-1 | `AssignSalaryTest.php:52`, `SetSalaryOverrideTest.php:88`, and the same double in `SalaryRefusalSweepTest`, `SalarySentinelTest`, `PayLockTest` (R-8, AC-32, AC-87) | Every pay-lock double answers yes and ignores its arguments. Passing the actor, today's date or the latest row's date, or asking before the employee lock, stays green. The handlers pass the right values today | A recording double asserting one call with the employee, the request's date and an open transaction; a double that answers yes only for that pair; a positive control for the override |
| W-2 | `PayrollEngineTest.php:812`, `:820`, `:828` (AC-59, held) | The plan check searches the whole `EXPLAIN` row, which lists candidate indexes, so it passes whichever index is used; the tables are empty | Assert the `key` column and that `type` is not a full scan; seed rows; name the acceptable indexes |
| W-3 | `QaPayrollSourceRulesTest.php:202-207` (AC-3, D-64) | For the two allow-listed writers, `updateOrInsert`, `increment`, `decrement`, `truncate`, `insertOrIgnore` and `insertGetId` are not caught. `insertOrIgnore` would swallow the revision collision R-7 depends on | Forbid every write verb except a plain insert, with planted controls |

## Suggestions

- **S-1** `CalculateSalaryHandler.php:59-79`: four reads without a transaction (as AC-77 requires) can combine an old assignment with a new override when both commit in between. Note that FP-281 must call it inside its own transaction or after its period lock.
- **S-2** `Money`, `Percent`, `Input::text`: with `zend.exception_ignore_args` off, a trace can print a malformed salary. Tracked as FP-582; the sensitive-parameter attribute is a cheap defence.
- **S-3** `HistoryCursor.php:89-93`: the cursor's date check lacks the 2000 to 2099 range. Harmless.
- **S-4** `PayrollOperationsSweepTest.php:155` (older than this task): the "holder of a key of another module" holds no key.
- **S-5** `SoftDeletedEmployeeTest`: the deleted-actor test is labelled AC-84 but proves AC-83 and AC-64; the deleted creator is tested for one list only.

## Checked and found sound

- Order of checks in both writes (AC-27, AC-40, R-1, R-2); replay comparison (AC-72); only a unique-key violation retries, at most once, with a fresh snapshot.
- In-force, superseded and keyset queries, including equal-date revisions; a clear differs from a zero.
- Decimals throughout; the rounding setting is read once, never cached, and fails closed.
- Lock order, first plain read after the last lock, insert and audit row in one transaction; no cycle found with the definition writers.
- Authorization is the first statement of all six handlers; the self-change check precedes any employee read.
- No figure or reason reaches audit rows, refusals, messages or write failures.
- Only published contracts imported; everything on the tenant connection; no migration, route, job or event.

## Not verified

- The reviewer ran nothing; the surviving mutations in W-1 to W-3 were reasoned from the code.
- All engine behaviour (ENGINE_HOLD). The held race cases run with foreign-key checks off, so they will not exercise foreign-key locks even once released.
- The stand-in cannot hold decimals beyond about 15 significant digits. The comma-decimal half of AC-78 depends on the host's locale.
- The M7 documents, which were being written at the time.

## Outcome

The lead sent W-1 to W-3, S-1, S-4 and S-5 to `dev`. S-2 stays with FP-582; S-3 is not taken.

All were fixed in `a0a158f`, together with A-1 from the architect (the reproducibility sweep now compares every date after an undated change). QA then passed the work with 0 defects.

Closing gate on `d56b1fd`, 2026-12-27: lint, static analysis and the boundary check clean; host suite 10 failed, exactly the 10 expected without a `.env`; all 17 package suites 0 failed. A first package run with a shared storage folder was discarded (FP-597); the kernel suite was run again alone in the default folder after three location-dependent failures, and passed.
