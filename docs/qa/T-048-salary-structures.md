# QA Report: T-048 (FP-280) HR payroll: salary structures, half A

Branch `ai/T-048-salary-structures`, worktree `.claude/worktrees/salary`. Code under test: `f9af728..HEAD` (tip `16cd5f2`; review fixes `24df289` and `6cd4a45` included). Scope is the delivery map of spec revision 2: T-048 is the definitions half and the pure core. The salary operations (AC-25 to AC-43, AC-45, AC-53, AC-54, AC-57 to AC-59, AC-79, AC-82, AC-83, AC-86, AC-87) and the T-050 halves of shared ACs are not judged and are not defects here.

## Verdict: FAIL

One existing test is red because of T-048 code (BUG-1). Every T-048 AC maps to at least one passing test and the calculation core, the handlers, the audit fences and the schema held up under 229 mutants, 393 independent oracle vectors and about 450 hostile requests; no defect was found in them. `composer lint`, `composer stan` (warm and cold) and `composer deptrac` pass. `composer check` would stop at its test step.

## Defects

### BUG-1 (major) | AC-8, AC-44 (regression of an existing guard) | failing test: `modules/host/tests/Feature/QaPricingSourceRulesTest.php` "AC-25 (b): no file outside packages/pricing/src/Engine multiplies by a rate or a percent"
- Steps: run the whole suite (or that file alone) on the branch tip.
- Expected: no existing test fails because of T-048 (AC-8: existing tests are edited by rows only, never made red); the scan returns `[]`.
- Actual: the scan returns `packages/payroll/src/Calculation/SalaryCalculator.php`.
- Suspected location: `packages/payroll/src/Calculation/SalaryCalculator.php`, `amountOf()`: `$base->multipliedBy(BigDecimal::of((string) $line->percent))`. The pricing rule (T-029) scans every `packages/*/src` outside `packages/pricing/src/Engine` with the pattern `multipliedBy\s*\([^;]*?(?:rate|percent)\b`, which this line matches.
- Control run by QA: with that one line spelled `$points = BigDecimal::of((string) $line->percent);` then `$base->multipliedBy($points)`, the rule passes (the production file was restored byte-identical afterwards). So this is the only trigger; no other payroll file is flagged and none of the other pricing rules fail.
- Not on main: the file named is payroll's. This is the first whole-suite run on a tree holding all merged work plus payroll, which is why neither the developer nor the reviewer saw it (neither ran the whole suite).
- Two ways out, for the lead and `dev` to choose (QA does not edit production code or the pricing test): (a) re-spell the call so the argument carries no `percent` or `rate` token, with no behaviour change; (b) add `packages/payroll/src/Calculation` to the directories that rule excludes (a row added to an exact list, which AC-8 allows, but it narrows a T-029 guard, so it needs a decision).

No other defect. Severity count: critical 0, major 1, minor 0.

## Acceptance criteria coverage

"Dev" is a developer test, "QA" is a new file under `packages/payroll/tests/Qa/`. Every test named was run in the whole-suite run below and passed unless the row says otherwise. [ENGINE] rows are written, held under ENGINE_HOLD and listed in NOT VERIFIED.

| AC | Test(s) | Result |
|----|---------|--------|
| 1, 1.a tables, `cloned_from_id` | Dev `PayrollTenantSchemaTest` (exact columns per table, forbidden names one assertion each, other tables unchanged, `cloned_from_id`), `PayrollWidthsTest`. [ENGINE] live listing in `PayrollEngineTest` (held) | PASS on the stand-in; engine NOT VERIFIED |
| 2, 2.a, 2.b migrations | Dev `PayrollMigrationCatalogueTest`, host `PayrollMigrationsTest` (expand-only, no down step, second run is a no-op, populated tenant unchanged, two tenants), `PayrollTenantSchemaTest` (keys, indexes, ordering), `QaPayrollSourceRulesTest` (all 21 index and key names at most 64 characters). QA read the catalogue diff: rows 1 to 122 untouched, five rows added, example environment 127. Mutants M1 and M2 killed | PASS; engine half NOT VERIFIED |
| 3, 3.a keys | Dev `PayrollTenantSchemaTest` (eleven foreign keys all restricting; missing-target refusals with controls; hard-delete refusals; every unique key) | PASS; two-engine comparison NOT VERIFIED |
| 4 writers (three definition tables) | Dev `PayrollQueryLogTest`, `PayrollRowsTest`, `QaPayrollSourceRulesTest` rules (a) and (b) with planted controls. M27 (an in-place line update) is killed by rule (b) and, separately, by the behavioural tests | PASS |
| 5 placement | Dev `PayrollProviderTest`, `QaPayrollSourceRulesTest` (c)(d); `composer deptrac` 0 violations | PASS |
| 6 setting (declaration, range, default; core takes `p`) | Dev `PayrollRegistrySyncTest` (declared once; organization refuses a non-integer and out-of-range; both ends accepted); core tests pass `p` as an argument | PASS |
| 7 no leak; figures in three tables | Dev `PayrollTenantSchemaTest`; the existing shape tests are unedited (diff review) | PASS |
| 8 edits to existing tests | Diff review below: additions and renumbering only. The one existing test that is red (BUG-1) is red because of production code, not an edit | PASS for the edits; BUG-1 open |
| 9 closed vocabulary | Dev `PayrollRefusalTest` (33, both directions, snake_case), `PayrollRefusalSweepTest` (raises every code a definition operation or the core can raise). M3 (a 34th case) killed | PASS |
| 10, 11, 12, 13 component create, code, fields, combinations | Dev `CreatePayComponentTest`, `PayrollInputTest`; QA `QaHostileInputTest` (101 hostile requests with exact reason and field, nothing echoed, tables unchanged; legal edges: 150 characters counted as characters, 20-character codes, case folded, text trimmed) | PASS |
| 14 order of checks, create | Dev adjacent pairs; QA `QaOrderOfChecksTest`: all 55 pairs of 11 violations | PASS |
| 15, 15.a update and in-use | Dev `UpdatePayComponentTest`; QA `QaOrderOfChecksTest` (resulting-value rules after the read and before the in-use rule, in every combination), `QaFrozenInUseReplayTest` (eleven use shapes, one row at a time; update and delete agree) | PASS |
| 16 deactivate, reactivate | Dev `DeactivatePayComponentTest`, `ReactivatePayComponentTest`; QA deleted rows are not found (mutants K6a to K6d killed). The "same lines after deactivation" sentence is T-050 | PASS |
| 17 delete | Dev `DeletePayComponentTest`; QA use matrix | PASS |
| 18, 19 structure create and update | Dev `CreateSalaryStructureTest`, `UpdateSalaryStructureTest`; QA `QaHostileInputTest`, `QaOrderOfChecksTest` (28 pairs), `QaAuditExactContentTest` | PASS |
| 20 structure state and delete | Dev `DeactivateSalaryStructureTest`, `ReactivateSalaryStructureTest`, `DeleteSalaryStructureTest`; QA four kinds of assignment row (current, future-dated, superseded, soft-deleted employee's), each refusing with the right count | PASS |
| 21, 21.a line shape | Dev `ReplaceStructureLinesTest`, `PayrollMoneyTest`, `PayrollInputTest`; QA `QaHostileInputTest` (61 hostile amounts and percents, 23 hostile list or element shapes, exact zero-based paths) | PASS |
| 22, 22.a lines, frozen once assigned | Dev `ReplaceStructureLinesTest`; QA `QaFrozenInUseReplayTest` (an equal or empty set on an assigned structure is `in_use` too; a mode change at an equal number is a change), `QaOrderOfChecksTest` (per-line order across lines) | PASS |
| 23, 23.a clone | Dev `CloneSalaryStructureTest`; QA `QaOrderOfChecksTest` (45 pairs), `QaTimestampsAndCloneFieldsTest` (name, description, code, actor and clock come from the request, source untouched, a clone of an inactive source is active) | PASS |
| 24 reads | Dev get and list tests; QA `QaListPagingTest` (every page size from 1 to 200 over a list of 14, exact and short pages, a cursor past the end, 19 malformed cursors, 15 bad page sizes, `%` `_` `!` in a search, loose filters refused) | PASS |
| 31 (clone and replace steps) | Dev `CloneSalaryStructureTest` "supported sequence"; QA frozen test | PASS (assign step is T-050) |
| 44 pure core | Dev `SalaryCalculatorTest`, `SalaryCalculatorOracleTest` (500 inputs against a bcmath oracle), `QaPayrollSourceRulesTest` (e)(f); QA `QaCoreVectorsTest`: 393 vectors, 1,311 lines, against an independent exact-rational oracle written in Python | PASS |
| 46, 47 rounding and steps | Dev `RoundingTest`, oracle test; QA ties at places 0 to 4, both signs, plus the value one digit under each tie, and the vectors | PASS |
| 48 (core half) | Dev W7 (a zero override is a visible waiver); QA vectors with zero values | PASS |
| 49, 50, 51 worked examples | Dev `SalaryCalculatorTest` W1, W2a/b/c (p = 2, 0, 4), W3 with its control | PASS |
| 52 result shape | Dev `SalaryCalculationShapeTest`; QA vectors (four decimals everywhere, line order, never `-0.0000`) | PASS |
| 55 negative net | Dev `SalaryCalculatorTest`; QA 40 negative-net vectors, net exactly zero is not negative | PASS |
| 56, 56.a edge | Dev overflow rows, tie rows; QA 16 overflow vectors naming `basic`, `lines.N.amount`, `earnings_total`, `gross`, `deductions_total` in order, also with the lines reversed. [ENGINE] stored edge held | PASS (core); engine NOT VERIFIED |
| 60 money in reads | Dev `GetSalaryStructureTest`, `PayrollMoneyTest`; QA line view flags and four-decimal strings | PASS |
| 61 guards | AC-15 and AC-22 rows | PASS (sweep is T-050) |
| 62 four keys | Dev `PayrollRegistrySyncTest`; M5 killed | PASS |
| 63 what each key opens (16 operations) | Dev `PayrollOperationsSweepTest` (enumerates the Features directory, other-key holders refused, planted no-key and wrong-key controls) and each read test; mutants K9a to K9e (wrong key in five handlers) killed | PASS |
| 64, 64.a, 70, 71 | Dev `PayrollRefusalTest`, `PayrollOperationsSweepTest`; QA `QaHostileInputTest`: ten hostile actors incl. a soft-deleted holder of the key (empty context, no field, no statement for a null or malformed one); malformed ids of 14 operations, 14 values each, `validation` naming the field; lower-case ids are the same id | PASS |
| 65 structure tiers | Dev `PayrollOperationsSweepTest` matrix and read tests | PASS |
| 66, 67, 67.a audit | Dev `PayrollAuditSweepTest` (12 actions, closed keys, no figure); QA `QaAuditExactContentTest`: the exact `before` and `after` of all twelve actions, sorted id lists, changed-field lists, no figure or sentinel in any spelling | PASS |
| 68 sensitive values | Dev `PayrollSentinelTest`, `PayrollRefusalTest`; QA `QaRefusalFenceTest`, `QaHostileInputTest` (no refusal echoes a submitted value), `QaWriteFailureAtomicityTest` | PASS |
| 69 sanitized write failures | Dev `PayrollWriteFailureTest` (all 11 writer statements); QA `QaWriteFailureAtomicityTest`: 16 statements of the 12 handlers, each after an earlier success, one attempt, no retry, no previous exception, everything rolled back. M17a and M17b killed | PASS |
| 72, 72.a, 73 replay and conflict | Dev create, structure and clone tests; QA `QaFrozenInUseReplayTest`: replay in the present state after rename, deactivate and delete; lower-case id and code; another actor; key judged before the look-up; a create finding a clone and a clone finding a created structure (both `structure_id`); each of code, kind, calculation and taxable flag alone conflicting; `QaTwoTenantIsolationTest` | PASS |
| 74 atomic | Dev per-slice failing-audit and mid-write tests; QA all twelve writes with a failing audit write (snapshots equal; control writes one row each) | PASS |
| 75, 76, 77 | Dev `PayrollAuditSweepTest`, `PayrollRefusalSweepTest`, `PayrollQueryLogTest`, read tests; QA snapshot comparison in every refusal row | PASS |
| 78 (core half) | Dev two zones and two locales; QA `QaLocaleAndCreatorTest`: all 393 vectors under `German_Germany.1252` (comma decimal, took effect) and two zones a day apart | PASS |
| 80 (definition against definition) | Dev lock-order construction tests, `QaPayrollSourceRulesTest` (i)(j); mutants K11 to K15 killed. [ENGINE] effect held | PASS (construction); effect NOT VERIFIED |
| 81 look-up order | Dev three creates (look misses once, twice); QA statement-sequence test (code look-up before the insert for both creates and the clone) | PASS |
| 84 deleted creator | No developer test existed. QA `QaLocaleAndCreatorTest`: component, structure and clone read back with `created_by` after the creator was soft-deleted, and another holder of the key still edits them | PASS |
| 85 isolation | Dev `PayrollTenancyTest`; QA `QaTwoTenantIsolationTest` (same code and id independent in two tenants, no replay or holder carried across, A's actor is nobody in B, writes and audit rows stay in the writing tenant) | PASS |
| 88, 89, 90 | Dev `SalaryCalculationShapeTest`, `PayrollProviderTest`, `QaPayrollSourceRulesTest` (g)(l). AC-89 states a seam and has nothing to execute | PASS |

## Test run summary

Environment: Windows, PHP 8.2.12, no `.env`, `APP_KEY` set in the process only. `composer test` dies on memory without a `.env`, so the suite was run directly with `php -d memory_limit=3G vendor/bin/pest`. The machine was shared with another agent's gates for the whole run (a 2 h 21 min suite).

Closing gate, from `modules/host`, one run on the final PHP:

| Step | Command | Result |
|------|---------|--------|
| lint | `composer lint` | exit 0, `{"result":"passed"}` |
| stan, warm | `composer stan` | exit 0, `[OK] No errors`, 4 min 37 s |
| stan, cache cleared | `rm -rf storage/framework/cache/phpstan`, `composer stan` | exit 0, `[OK] No errors`, 8 min 11 s |
| deptrac | `composer deptrac` | exit 0, Violations 0, Skipped 0, Warnings 0, Errors 0 (Allowed 5055) |
| whole suite | `php -d memory_limit=3G vendor/bin/pest` | **12 failed, 12165 warnings, 1 skipped, 3543 passed (111,344 assertions)**, 8,463 s |

The warnings are the missing-`.env` read. The one skipped test is the POSIX file-mode case ("not meaningful on Windows"), not a payroll test.

Failing tests, named, against the expectation of 10:

| # | Test | Verdict |
|---|------|---------|
| 1 | `HostTestSuiteCollectionTest` "collects a host test directory that is neither Unit nor Feature" | expected, env-only child process |
| 2 | `ModuleMakeAtomicGenerationTest` "removes the partial package when generation fails part way through" | expected |
| 3 | `QaGeneratedModuleTestDiscoveryTest` "runs a freshly generated module own test with no further edits" | expected |
| 4, 5 | `QaHostSuiteCollectionProofTest` "collects a new host test directory only because the Host suite is recursive"; "keeps collecting the two original host directories under the single suite" | expected |
| 6 | `QaModuleConnectionRemovalTest` "runs every test a freshly generated module ships, with no further edits" | expected |
| 7, 8 | `QaRegenerationGuardTest` "survives a modules/demo working tree checked out with CRLF line endings"; "turns red and names the file when a stub drifts from the committed demo package" | expected |
| 9 | `QaTestSuiteIsolationTest` "ignores an ambient MODULES environment variable" | expected |
| 10 | `QaVocabularyRenameSweepTest` | expected; the hit LIST is exactly `.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`, and nothing else (checked by name, not by count) |
| 11 | `QaPricingSourceRulesTest` "AC-25 (b) ..." | **BUG-1, from T-048** |
| 12 | `QaDocumentationAccuracyTest` "asserts no MIT licence anywhere in first-party code or documentation" | **caused by a QA file, fixed after the run.** My oracle fixture `core-vectors.json` held a randomly generated component code `MIT`, and that test scans every file under `packages/` for the word. The generator now cannot spell it (checked: no standalone `MIT` in the file) |

Nothing else fails: every test that shells out to PHPStan (including `HostTestAnalysisEnforcementTest` and the probe cases) passed. No failure came from main; the two extra failures are T-048's (BUG-1) and QA's (the fixture).

After the run the only edit was the fixture JSON (row 12). Because lint, stan and deptrac read PHP only, they were not repeated; a targeted re-run on the final tree (`packages/payroll/tests` whole, plus `QaDocumentationAccuracyTest`, `QaPricingSourceRulesTest`, `QaPayrollSourceRulesTest`, `PayrollMigrationsTest`, `QaAssertionShapeGuardTest`) gave 170 tests, 169 passed, 1 failed (BUG-1 only), 5,723 assertions. The whole suite has not been re-run on the final tree; the lead's gate after BUG-1 is the run that does that.

Counts for the payroll package: developer tests 316 (3,018 assertions) all green; QA tests 50 in 11 files plus one support class and one fixture (2,123 assertions).

## Mutation sweep (item 3)

Method: in-place edits of the production files with a driver that restores each file and checks its SHA-256 afterwards (tree verified clean with `git status` at the end), a control run before each batch (it survives, as it must), and two phases so attribution is honest: the developer suite alone first, then the QA tests alone on whatever survived.

- **229 distinct mutants** over `packages/payroll/src`, two migrations, one test oracle.
- Developer suite (all payroll tests, the construction rules and the migration tests) **killed 196**.
- **33 survived it**: 15 are equivalent or unreachable (below) and **18 were real gaps**, each now killed by a new QA test (verified by running the QA tests alone against the mutant).

The plan items the developer did not run:

| Item | Mutation | Result |
|------|----------|--------|
| M1 | drop `unique(code)` | killed (first red: `CreatePayComponentTest`, through the code-in-use path) |
| M2 | percent column as `decimal(18,4)` | killed (first red: the catalogue checksum test, because the migration file changed; the run stops at the first failure, so whether `PayrollWidthsTest` also goes red was not separately observed) |
| M3 | a 34th refusal case | killed (`PayrollRefusalTest`) |
| M4 | fence accepts any string | killed (`PayrollRefusalTest`) |
| M5 | `payroll.salaries.view` branch-scoped | killed (`PayrollRegistrySyncTest`) |
| M6 | `^...$` for `\A...\z` in the id pattern | **survived the developer suite**: the id check has two patterns that guard each other, so each alone is equivalent, but both together survive because the "a trailing newline" row in `PayrollInputTest` is 25 characters plus a newline and is refused for its length. Killed by QA (`QaHostileInputTest`, an id of 26 valid characters plus a newline) |
| M7 | trim the code | trim before the pattern: killed (`PayrollInputTest`); trim after the pattern: equivalent |
| M15 | oracle truncates instead of rounding | killed (`SalaryCalculatorOracleTest`) |
| M16 | break the taxable sum (two forms) | both killed |
| M17 | chain the previous exception (two forms) | both killed (`PayrollWriteFailureTest`) |
| M18 | census counts lines of deleted structures | killed (`DeleteSalaryStructureTest`, `UpdatePayComponentTest`) |
| M19 | `setActive` ignores the opposite flag | killed (`PayrollRowsTest`) |
| M27 | update a changed line in place | killed (rule (b) and the behavioural tests) |

The 18 real gaps, each killed by QA: C29 (two lines sharing a code are ordered by id: `QaCoreVectorsTest`); C33 and AN7/AN8 (the core accepts a 15-digit amount, or a value followed by a newline: `QaCoreVectorsTest`); I7 (invalid UTF-8 in an optional text silently becomes null: `QaHostileInputTest`); R10 (the audit `line_count` counted added lines, not supplied lines: `QaAuditExactContentTest`); D2 (a mode change at an equal number was not a change: `QaFrozenInUseReplayTest`); CR2 (a replay differing in `kind` alone was a replay: same file); CS8 (a clone of an inactive source came out inactive: same file); SL5 (the structure list did not escape `%` and `_` in a search: `QaListPagingTest`); M6 and AN3/AN4 (newline after an id, a code or a cursor: `QaHostileInputTest`, `QaListPagingTest`); K16 and K17 (a component or structure update that no longer stamps `updated_at`), K21 (a clone that takes the source's description), K25 (a line view that always says not taxable): `QaTimestampsAndCloneFieldsTest`, because the fixture clock never moved off the seed instant; AN9 (the refusal-context id pattern accepts an id plus a newline): `QaRefusalFenceTest`.

The 15 survivors that are equivalent or unreachable, so no test can or should kill them: M6a and M6b (each id pattern alone), M7b, C7 (`abs()` on figures that are never negative below the limit), C9 (`taxable_gross` never exceeds `gross`), C10b (`net` cannot reach the limit), F2 (loose `in_array` against non-numeric names), R9 (my mutant was a no-op), CS1 (the source compare already refuses a null source), CS7 (the unique key is the backstop for the clone's code look-up; the statement order is pinned by QA's sequence test), LS2 and SL2 (the id tie-break of a list ordered by a unique code), AD3 (the diff already sorts), K22 (a no-op), AN10 (the trim pattern consumes the newline itself).

## Diff review of pre-existing test files (item 4)

`git diff f9af728..HEAD` over every existing test file: additions and renumbering only. Nothing removed, loosened or skipped.

- Renumbered: `IdempotencyKeysSchemaTest` (top 122 to 127 and the file name), `JournalMigrationsTest` (`+ 37` to `+ 42`), `MigrationTreeDisciplineTest` (103 to 108), and the four HR catalogue tests (122 to 127, the top file name).
- Rows added: `Helpers.php` `tenantTreeTables()` (five tables), `TenantBaselineBuildsTest` (eleven foreign keys), `TenantDecimalPrecisionTest` (three files), `QaToolchainRegistryCoverageTest` (`payroll`), `AuditCatalogueTest` (`payroll` in two module lists; one test title gained the word).
- `QaAccessCloseOutSweepsTest` and `QaAccessSchemaShapeTest` each gain a `$t048` list of the five payroll tables in the same `array_diff` that earlier tasks use to leave their own tables out of those two sweeps. That is an additive row, in line with the T-046 precedent, but it does narrow what those sweeps examine; payroll's own `PayrollTenantSchemaTest` carries the forbidden-column check instead.
- Catalogue fixture `tenant_schema_versions.json`: additions only (rows 123 to 127); `composer.lock`: one new path package row and the content hash.

## Regression risks / notes

- BUG-1 shows the pricing rule scans every package's source for a multiplication by a "rate" or "percent" token. Any later package that uses `multipliedBy` with such an argument trips it, so choosing option (b) is a wider decision than payroll.
- The developer's `PayrollInputTest` "a trailing newline" row proves nothing about the anchor (25 characters plus a newline). The developer's claim for plan mutation M6 does not hold; QA's tests now cover it.
- `amount_too_large` can never name `net` or `taxable_gross` (gross is below the limit, so neither can reach it), although AC-56.a lists both. The checks are harmless dead code; the spec list is longer than the reachable set.
- The refusal-context fence checks keys at the top level only and cannot tell an integer count from an integer figure; this is the documented limit of a type fence, not a leak today.
- A structure read is two statements without a transaction (AC-77), so a concurrent write between them could show a header and lines from two states. Accepted by the plan; not run on an engine.
- AC-84 (a deleted creator) had no test at all before QA.
- Review item W-1 stays open by design: the sentinel sweep runs under `zend.exception_ignore_args = On`; with it off a refusal's trace carries the submitted value. No route reports a refusal today.
- Environment: another agent's gate ran in a sibling worktree for the whole session. Warm PHPStan runs and the whole suite slowed several-fold, and one warm PHPStan on an earlier tree made no progress for 85 minutes (8 s of CPU) and was stopped by hand. The recorded warm and cold runs above completed normally.
- During the work a first whole gate found 13 PHPStan errors in three of QA's own new files (a docblock generic, a template covariance, constant-folded comparisons); they were fixed and the gate re-run, which is the run recorded above.

## NOT VERIFIED (ENGINE_HOLD, or not reachable on the stand-in)

1. The live listing of the five tables on MySQL 8.4 and MariaDB 10.4: column types, `ascii_bin` identifiers, DECIMAL widths, the named indexes (AC-1, AC-2, AC-2.b).
2. That the three previously over-long index names, now explicit and at most 64 characters (checked statically over all 21 names), create and re-run cleanly on an engine (R-1 itself).
3. The two-engine comparison of foreign-key and unique refusals (AC-3), and the engine's collation for `code`: case and accent folding of the unique key, and the ordering of `-` and `.` in the list order and the keyset cursor (the stand-in orders bytewise); `lower()` of non-ASCII text in the list search.
4. The stored edge of AC-56: `99999999999999.9999` through every money column and `999.9999` through every percentage column (the stand-in keeps 15 significant digits; `PayrollStandInRoundTripTest` shows a 17-digit value is lost there).
5. AC-80 and AC-81 effect: the order of locks is proved at statement level, but the stand-in compiles locks to nothing, so no race was run (`PayrollEngineTest` is written and held).
6. MySQL's changed-row count for a structure touch with an equal timestamp (W-2): the writer accepts none or one, the engine behaviour itself was not run.
7. The index plans of the census and the pages on an engine.
8. The locale half of AC-78 was proved with a Windows comma-decimal locale only; a Linux locale was not run.

## QA files added

- `packages/payroll/tests/Qa/QaCoreVectorsTest.php`, `QaHostileInputTest.php`, `QaOrderOfChecksTest.php`, `QaListPagingTest.php`, `QaFrozenInUseReplayTest.php`, `QaAuditExactContentTest.php`, `QaWriteFailureAtomicityTest.php`, `QaTwoTenantIsolationTest.php`, `QaTimestampsAndCloneFieldsTest.php`, `QaLocaleAndCreatorTest.php`, `QaRefusalFenceTest.php` (50 cases)
- `packages/payroll/tests/Qa/Support/QaVectors.php`, `packages/payroll/tests/Qa/fixtures/core-vectors.json` (393 vectors from an independent Python oracle)
- `docs/qa/T-048-salary-structures.md` (this report) and the QA agent memory note.

History: Run 1: FAIL (BUG-1).


## Round 2 - recorded by the lead

The round 2 QA agent stalled after starting its gate script, so the lead ran the remaining step and records the results here; no QA agent judged this round.

- BUG-1: fixed in `a1942cd` (test file only: the pricing percent rule allows payroll's calculation directory as a second home, with a control over six other places and a lookalike directory). The rule file ran 16 passed, 0 failed (developer run).
- Gate on the final tree `a1942cd`: lint exit 0, static analysis no errors, boundary check 0 violations (the stalled agent's script). Whole suite (lead run, 8,180 s on a machine shared with another gate): 11 failed, 1 skipped, 3,543 passed, 111,344 assertions. Ten are the failures expected without a `.env`, the vocabulary sweep with exactly its two known hits. The eleventh is `HostTestAnalysisEnforcementTest`, one case, a 60-second process timeout on the boundary check under load: the known gate issue T-047 exists to fix. Run alone on the same tree the file passed all 4 cases.
- BUG-1 no longer fails and the documentation test that QA's own fixture broke in round 1 no longer fails.

Verdict: PASS, with the timeout recorded as an environment failure owned by T-047, not by this branch.

NOT VERIFIED in round 2: nobody independent re-read `a1942cd`; everything in the round 1 list still stands.
