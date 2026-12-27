# QA Report: T-050 salary assignments, overrides, salary reads, the calculation and the pay-lock seam

## Verdict: PASS (closing full gate PENDING)

No production defect found. No Critical, major or minor defect. The closing `composer check` is **pending**: the lead runs it after this report, and this verdict does not stand without it.

Branch `ai/T-050-salary-assignments-k`, code tip `a0a158f`, base `9153da8`. Engine claims are **NOT VERIFIED** (ENGINE_HOLD): no MySQL or MariaDB was connected to.

## Acceptance criteria coverage

Paths are under `packages/payroll/tests/` unless stated. "QA" means a file added by this run (`Qa/QaSalaryHostileTest.php`, `Qa/QaSalaryProcessAndSecrecyTest.php`, `Qa/QaSalaryRawStatementTest.php`). Every test listed ran and passed on the stand-in.

| AC (T-048 text, T-050 part) | Test(s) | Result |
|----|---------|--------|
| T-050 AC-1 | the rows below; no file of the "Not T-050" list edited except as reported under "Edits to existing tests" | PASS |
| T-050 AC-2 (R-1 to R-8 mutation controls) | R-1 `SetSalaryOverrideTest`; R-2 `SalaryOverrideInputTest`; R-3 `SalaryReproducibilitySweepTest` controls; R-4 `CalculateSalaryStatementCountTest`; R-5 list tests; R-6 view, cursor and list tests; R-7 the retry tests; R-8 pay-lock tests. R-1, R-2, R-4 to R-8 confirmed by mutation; R-3 by its planted controls only | PASS |
| T-050 AC-3 | diff review, below | PASS |
| AC-4 salaries half | `SalaryQueryLogTest`, `SalaryRowsTest`, `QaPayrollSourceRulesTest` (a), (b); QA raw-statement scan | PASS |
| AC-6 reader | `RoundingPlacesReaderTest`, `CalculateSalaryStatementCountTest` (one contract call), `CalculateSalaryTest` (0, 2, 4, unset) | PASS |
| AC-8, AC-9 | `PayrollAuditSweepTest`, `PayrollOperationsSweepTest`, `SalaryRefusalSweepTest` | PASS |
| AC-16, AC-20 | `CalculateSalaryTest` (worked example 1 after deactivation), `SalaryReproducibilitySweepTest` | PASS |
| AC-25, AC-26 | `AssignSalaryTest`, `SalaryAssignmentInputTest`; QA date boundaries, frequencies | PASS |
| AC-27, AC-40 order | `AssignSalaryTest`, `SetSalaryOverrideTest`, the two input tests | PASS |
| AC-28 | `AssignSalaryTest`, input tests; QA folded ids and self change by case | PASS |
| AC-29, AC-41 | `AssignSalaryTest`, `SetSalaryOverrideTest`, `SalaryRowsTest`; QA eleven corrections, leap day, both range ends | PASS |
| AC-30, AC-33 | `AssignSalaryTest` | PASS |
| AC-31 | `SalaryScenarioTest` | PASS |
| AC-32, AC-87 | `PayLockTest`, the two slice tests; QA first assignment and clear | PASS |
| AC-34, AC-42 | slice tests; QA return to an earlier figure, clear against zero | PASS |
| AC-35 | `SalaryTimelineSweepTest` | PASS |
| AC-36, AC-43 | the two list tests, `HistoryCursorTest`, `SalaryRowsTest`, `GetSalaryInForceTest`; QA walk at every page size, one-day window, superseded per component | PASS |
| AC-37, AC-38, AC-39 | `SetSalaryOverrideTest`, `SalaryOverrideInputTest` | PASS |
| AC-45, AC-48, AC-49, AC-50, AC-51, AC-55, AC-58 | `SalaryInputsTest`, `CalculateSalaryTest`; QA employee-only percentage components and rounding | PASS |
| AC-53 | `CalculateSalaryTest` (order, refusals) | PASS |
| AC-54 | `SalaryScenarioTest` | PASS |
| AC-57, AC-61 | `SalaryReproducibilitySweepTest` against an independent reference | PASS |
| AC-59 | `CalculateSalaryStatementCountTest`, the slice statement counts, `SalaryRowsTest` (index, stand-in) | PASS; engine plan NOT VERIFIED |
| AC-60 | view tests in `SalaryRowsTest`, list tests | PASS |
| AC-63, AC-64, AC-65, AC-70 | `PayrollOperationsSweepTest` (22 operations, 16 by 22 matrix, each cell asserted), `SoftDeletedEmployeeTest`; QA replay without the key | PASS |
| AC-66, AC-67 | `PayrollAuditSweepTest`, slice tests | PASS |
| AC-68, AC-69 | `SalarySentinelTest`, `SalaryWriteFailureTest`; QA conflict, no_change and backdating text for both writes | PASS |
| AC-71 | input tests, read tests; QA lower-case ids on all six operations | PASS |
| AC-72, AC-73 | slice tests; QA each override field altered, replay after later state | PASS |
| AC-74 | slice tests (failing audit, failing after insert) | PASS |
| AC-75, AC-76, AC-77 | `SalaryRefusalSweepTest`, `SalaryQueryLogTest` | PASS |
| AC-78 | `CalculateSalaryTest`; QA the writes | PASS (this host) |
| AC-79 | retry tests, `EmployeeRowLocksTest`, statement-order tests | stand-in PASS; concurrency NOT VERIFIED |
| AC-80 | source rule (i), held cases in `PayrollEngineTest` | NOT VERIFIED (engine) |
| AC-81 | source rule (i), replay tests | PASS |
| AC-82, AC-83, AC-84 | `SoftDeletedEmployeeTest`, list tests; QA deleted creator on in-force and calculation | PASS |
| AC-85 | `SalaryTenancyTest`; QA one employee against another | PASS |
| AC-86 | `SalaryCalculationShapeTest` (shape), `CalculateSalary` tests. That FP-281 uses no second path cannot be tested yet | PASS as far as testable |

### AC-78, comma decimal

The comma-decimal half **took effect on this host** (`comma-decimal locale took effect: yes`), in the calculation test and in the QA write test. Not verified on Linux.

## Edits to existing tests (T-050 AC-3, AC-8, plan section 8)

No test was deleted or skipped. None of these edits loosens a check.

| File | Edit | Judgement |
|---|---|---|
| `QaPayrollSourceRulesTest` rule (a) | two writers added to the exact list; message says five | List addition |
| `QaPayrollSourceRulesTest` rule (b), **the narrowing (D-64), reported as its own item** | an exact allow-list of two (writer, own table) pairs may use a plain `insert`; planted controls for update, crossed table, a handler, delete, raw update and each other verb | Permitted by AC-3 (b). The only relaxation is the two pairs; the verb list is wider than before (`insert...`, `update...`, `increment...`, `decrement...`, `truncate`, `replace into`) |
| `QaPayrollSourceRulesTest` `qaPayBuilderWriters` | verb pattern replaced by a superset | Stricter |
| `QaPayrollSourceRulesTest` rules (i), (k) | new branches for the salary writes and reads and the override writer, with controls | Additions |
| `PayrollAuditSweepTest` | two actions, two writes, nine keys, counts 12 to 14, titles | List additions |
| `PayrollAuditSweepTest`, **expected actor (not listed in plan section 8; recorded in "Built as" item 12)** | `->toBe($actor)` became the salary actor for the two salary actions and `$actor` for the other twelve | Not loosened: each action still has one exact expected actor |
| `PayrollOperationsSweepTest` | six map rows and calls, two constants, `16 * 22`, titles | List additions |
| `PayrollOperationsSweepTest` other-module holder (review S-4) | now holds two real keys of other modules instead of none | Stricter |
| `tests/Support/PayrollOps.php` | eight helpers | Support only |
| `tests/Engine/PayrollEngineTest.php` | 430 lines added, none removed; all held | Addition, never run |

## Test run summary

- Commands (from `modules/host`, throwaway `APP_KEY` in the process only):
  - `php -d memory_limit=3G vendor/bin/pest ../../packages/payroll/tests tests/Feature/QaPayrollSourceRulesTest.php`
  - `php vendor/bin/pint --test ../../packages/payroll/tests/Qa/QaSalary*.php`
  - `composer stan` (equivalent `phpstan analyse`), `composer deptrac`
- Passed / failed / skipped:
  - Before the new files: 629 tests, 0 failed (295 passed, 334 warnings for the missing `.env`; warnings are passing tests). 84 s.
  - With the new files: 655 tests, 0 failed (303 passed, 352 warnings). 82 s.
  - New files alone after the last edit: 26 tests, 0 failed, 190 assertions.
  - Pint on the new files: passed. PHPStan: exit 0. deptrac: 0 violations, 0 skipped, 0 errors.
  - `QaVocabularyRenameSweepTest` and `QaDocumentationAccuracyTest` (after this report was written): 1 failed, 8 warnings, 90 assertions. The failure is the known baseline with exactly its two hits (`.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43`, `frontend/package-lock.json:2371`); no third hit.

## Mutation testing

120 mutants of production code, one at a time, serially, each restored byte for byte. Run set: every test file that calls a salary operation, the salary row, input, cursor, settings and lock tests, and the payroll source rules.

| | count |
|---|---|
| Killed by the developer's tests | 111 |
| Survived them | 9 |
| of those, killed by the new QA tests | 8 |
| Survivor left (equivalent) | 1 |

Survivors of the developer's tests (test gaps, not defects; the production code is right in each case):

| Mutant | Gap | Closed by |
|---|---|---|
| Pay lock never asked when the employee has no assignment yet | first assignment on a locked day | QA process file |
| Pay lock never asked for a clear | clear on a locked day | QA process file |
| Override marked superseded by another component's revision | no fixture had unequal revision counts on one date | QA process file |
| Override list refuses `from` equal to `to` | one-day window tested on assignments only | QA process file |
| Override next cursor always carries revision 1 | no walk across a corrected date | QA hostile file |
| Calculation always reports `monthly` | no non-monthly calculation | QA process file |
| Override conflict message carries the stored amount | the sentinel sweep has no override conflict (AC-68) | QA process file |
| Raw `insert or ignore into` in the override writer | host rule misses raw `insert ignore` / `insert or ignore` | QA raw-statement file |
| Collision handler ignores the same-id winner | **equivalent**: the retried transaction's replay re-check returns the same answer | not killed |

Focus areas: **W-1** ten mutants (actor, clock date, latest date, asked before the lock, asked twice, two skip variants); eight killed, the two skip variants above. **W-3** `insertOrIgnore`, `updateOrInsert`, `insertGetId` killed by the fixed rule; only the raw-SQL form escaped.

## Tests added

- `packages/payroll/tests/Qa/QaSalaryHostileTest.php` (11)
- `packages/payroll/tests/Qa/QaSalaryProcessAndSecrecyTest.php` (7)
- `packages/payroll/tests/Qa/QaSalaryRawStatementTest.php` (8)

## Defects

None.

## Regression risks and notes

- The host source rule still does not see a raw `insert ignore into`. The new QA scan forbids any raw statement in `packages/payroll/src`; a later legitimate raw statement there must be weighed against it.
- `CalculateSalary` reads without a transaction (review S-1, documented in the handler). FP-281 must call it inside its own transaction or after its period lock.
- A holder of `payroll.salaries.manage` alone can learn whether a guessed figure equals the stored one from `no_change`. This follows from AC-34 as specified; noted, not a defect.
- FP-582 (a trace can print a submitted figure when exception arguments are not ignored) is unchanged and was not re-tested.

## Not verified

- Anything on MySQL or MariaDB: locks, concurrency (AC-79, AC-80), query plans, DECIMAL beyond about 15 significant digits, DATE ordering, the held cases.
- Linux locales.
- The whole suite, whole-tree lint and `composer check` (the lead's gate).
- Edits to documents under `docs/` other than the sweeps.

History: Run 1: PASS (gate pending).
