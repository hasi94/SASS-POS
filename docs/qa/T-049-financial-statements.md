# QA Report: T-049 Finance: financial statements, read side

Branch `ai/T-049-financial-statements`, tip `15fbff4` (plus the QA files listed below, uncommitted). Written by the second QA agent after the first (`qa49`) stalled before writing its report. Environment as briefed: no `.env` (a throwaway `APP_KEY` in the process only; no `.env` was created or read), `php -d memory_limit=3G vendor/bin/pest`, ENGINE_HOLD (nothing was connected to a real MySQL or MariaDB).

## Verdict: PASS

No defect was found. Every acceptance criterion that can be proven on the SQLite stand-in is covered by at least one passing automated test; every `[ENGINE]` clause is written, held, and reported NOT VERIFIED (section at the end). The whole-suite run shows exactly ten failures, all of them outside T-049 and all environmental or pre-existing (explained below). Six gaps in the developer's own suite were found by mutation and closed by QA tests (section "Mutation sweep").

Where a result below is **read** it comes from the previous agent's recorded output in the scratchpad; where it is **ran** I executed it in this session. Both are marked.

## Provenance of the results

| Result | Source |
|---|---|
| Whole suite (`pest` with `modules/host/phpunit.xml`, 15776 test cases) | **read** from `t049qa-full.txt`, `.clean`, `.xml` (the run was started at 10:40:05 and ended 15:36:59 on 2026-12-03, 17812 s) |
| Tree unchanged since that run started | **ran** (this session): `git status` shows no tracked file changed and only the seven untracked QA files below; the QA test and fixture files were last written 09:16 to 09:58, before the run began; `docs/qa/T-049-financial-statements.md` (the stub) is the only file written during the run and is not read by any test. Files under `modules/demo` and `modules/host/storage` were rewritten during the run by the generator, regeneration and plugin tests (mtime only, content identical: git reports no change) |
| No mutant left in production code | **ran**: `git diff HEAD` is empty. The mutation harness never writes production code (a prepended autoloader serves a mutated copy kept in the scratchpad); `modules/host/phpunit.qamut.xml` the first agent used is not in the tree |
| `composer lint` (Pint `--test` over `modules/host`, `packages`) | **ran**: `{"tool":"pint","result":"passed"}`, exit 0, 85 s. There was **no** recorded lint result for this tree |
| `composer stan` (PHPStan) | **ran**: `[OK] No errors`, exit 0, 52 s. The only recorded stan results were `t049qa-stan1.txt` (clean, 09:09, before most QA files existed) and `t049qa-stan2.txt` (09:31, **errors** in four QA files); QA files were edited again afterwards (09:58), so the stan was re-run on the final tree |
| `composer deptrac` | **ran**: 0 violations, 0 skipped, 0 errors, 0 warnings, 2078 uncovered, 4945 allowed, exit 0, 55 s. There was **no** recorded deptrac result for this tree |
| The five QA test files, one at a time | **ran**: all pass (counts below) |
| Mutation sweep m01 to m46 | **read** from `t049qa-mutsummary.txt`, `-mutsummary2.txt`, `-mutsummary3.txt`, `t049qa-mut-m*.txt`, `t049qa-mutqa-m*.txt` |
| Twelve further mutants x00 to x11 | **ran** (this session), see "Mutation sweep" |
| F4 timing | **read** from `t049qa-timing.jsonl`, `t049qa-timing-run.txt` (run 09:21 to 09:26) |
| Acceptance-criterion to test mapping | built this session from the test titles (`AC-n` references), the plan's coverage table, and per-file pass counts parsed from the recorded JUnit file `t049qa-full.xml` |

## Test run summary

Commands (all from `modules/host`, `APP_KEY` set in the process environment):

- `composer lint` (ran): passed.
- `composer stan` (ran): no errors.
- `composer deptrac` (ran): 0 violations.
- Whole suite (read): `pest` over the Host suite (it includes `packages/*/tests`), JUnit written to `t049qa-full.xml`.
- QA files (ran): `php -d memory_limit=3G vendor/bin/pest --colors=never packages/finance/tests/Statements/QaStatement<X>Test.php`.

Whole suite, as recorded. The Pest summary line reads `Tests: 10 failed, 12256 warnings, 1 skipped, 3509 passed (111149 assertions)`, `Duration: 17812.15s`. The JUnit file for the same run gives 15776 test cases, 10 failures, 0 errors, 164 skipped, so **15602 passed**, 111149 assertions. The two views differ because every test in this environment ends with one PHP warning from the missing `.env` (`file_get_contents(...\modules\host\.env): Failed to open stream`, thrown by `vlucas/phpdotenv`; confirmed by running one test with `--display-warnings`); Pest counts such a test under "warnings" and not under "passed", and the held `[ENGINE]` tests are the 164 skipped in the JUnit view. Nothing else is behind the 12256 warnings.

The ten failures (read, each confirmed in the clean output):

| Failing test | Cause |
|---|---|
| `HostTestSuiteCollectionTest` (1), `ModuleMakeAtomicGenerationTest` (1), `QaGeneratedModuleTestDiscoveryTest` (1), `QaHostSuiteCollectionProofTest` (2), `QaModuleConnectionRemovalTest` (1), `QaRegenerationGuardTest` (2), `QaTestSuiteIsolationTest` (1): nine tests | Each starts a child `pest` and asserts its output matches `Tests: N passed`; with no `.env` the child prints `Tests: N warning(s)` instead (all nine outputs read: `Tests: 1 warning` or `3 warnings`, never a failure). Environment only |
| `QaVocabularyRenameSweepTest > it has no file whose name or contents carries the old vocabulary` | Two hits: `.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`. **Ran** `git diff --stat main...HEAD` on both files: empty, so neither is touched by this branch; both pre-existing (the known baseline). **Ran** the sweep test alone after this report was written: still exactly these two hits, so the report adds none |

No test of T-049 failed. Per file, from the recorded JUnit (all 100 percent passed, none failed):

| File | Tests |
|---|---|
| `packages/finance/tests/Statements/SampleLedgerTest.php` | 6 |
| `.../StatementAssemblyTest.php` | 60 |
| `.../StatementCodesTest.php` | 5 |
| `.../StatementInputTest.php` | 70 |
| `.../StatementInvariantsTest.php` | 8 |
| `.../StatementReadsTest.php` | 38 |
| `packages/finance/tests/Features/GetTrialBalance/GetTrialBalanceTest.php` | 36 |
| `.../GetGeneralLedger/GetGeneralLedgerTest.php` | 30 |
| `.../GetProfitAndLoss/GetProfitAndLossTest.php` | 25 |
| `.../GetBalanceSheet/GetBalanceSheetTest.php` | 26 |
| `.../Features/StatementAuthorizationMatrixTest.php` | 48 |
| `modules/host/tests/Feature/QaStatementSourceRulesTest.php` (developer's source rules (a) to (h) with a planted control each) | 21 |
| `modules/host/tests/Feature/QaFinanceSourceRulesTest.php` (existing, edited: rows added) | 17 |
| QA: `QaStatementBoundariesTest.php` | 36 (ran again: 36 passed, 647 assertions, 55.7 s) |
| QA: `QaStatementEventsTest.php` | 9 (ran again: 9, 129 assertions, 32.4 s) |
| QA: `QaStatementHierarchyTest.php` | 7 (ran again: 7, 143 assertions, 52.3 s) |
| QA: `QaStatementLedgerPagingTest.php` | 17 (ran again: 17, 170 assertions, 21.7 s) |
| QA: `QaStatementTimingTest.php` | 1, a measurement with no assertion, skipped unless `QA_STATEMENT_TIMING_STAGES` is set (ran without it: 0 assertions) |
| `modules/host/tests/Engine/FinanceSchemaEngineTest.php` | 16, of which the six T-049 cases E-1 to E-6 and nine older cases are held (skipped), 1 runs |

("Ran again" tests show as warnings in Pest for the `.env` reason above; exit code 0, none failed.)

Edits to existing tests (AC-61), ran `git diff main...HEAD --numstat`: only `packages/finance/tests/Support/FinanceAuthorizeTest.php` (23 added, 1 removed: the title `declares exactly the twenty-three keys` became `twenty-four` and the new key `finance.reports.view` was added to the exact list), `modules/host/tests/Feature/QaFinanceSourceRulesTest.php` (8 lines added), `modules/host/tests/Engine/FinanceSchemaEngineTest.php` (additions only, no line removed). No test deleted or skipped by this branch. No migration, no file under `modules/host/database` and no `.env.example` change (`git diff --stat main...HEAD -- modules/host/database modules/host/.env.example` is empty), AC-57.

## Acceptance criteria coverage

Short names, all under `packages/finance/tests` unless a path is given: ASM `Statements/StatementAssemblyTest`, INP `StatementInputTest`, RD `StatementReadsTest`, INV `StatementInvariantsTest`, SL `SampleLedgerTest`, COD `StatementCodesTest`, TB / GL / PL / BS `Features/Get{TrialBalance,GeneralLedger,ProfitAndLoss,BalanceSheet}/Get*Test`, AUTH `Features/StatementAuthorizationMatrixTest`, SR `modules/host/tests/Feature/QaStatementSourceRulesTest`, ENG `modules/host/tests/Engine/FinanceSchemaEngineTest`; QA files: QB Boundaries, QE Events, QH Hierarchy, QP LedgerPaging, QT Timing (all `Statements/Qa...Test`). "Stand-in" means the SQLite stand-in; "PASS" means every test named passed in the recorded whole-suite run (read) and, for the QA files, again in this session (ran). The mapping was made from the `AC-n` references in test titles and the plan's coverage table; I did not read every developer test body, but the QA files and the mutation results (a deleted or loosened clause in production code turned a named test red, see below) support the mapping for the rows that carry them.

| AC | Test(s) | Result |
|----|---------|--------|
| 1 counted entries (drafts, reversals) | SL (draft fixture), RD (draft excluded, mutants m10), TB, QE (year-end entry and reversal in each report) | PASS |
| 2 the date, inclusive ends, future-dated | RD, TB, QB (first weeks day by day, both ends of the allowed range, one-day periods, GL both ends inclusive) | PASS |
| 3 `provisional` | ASM, TB, QB (range and comparison range, every period between `from` and `to`, outside the calendar, GL), mutants m17, m31, m42, m45, m46 | PASS |
| 4 amounts: exactness, `0.0000`, no negative zero | ASM, QB (three lines of 99999999999999.0000, stored limit) | PASS on the stand-in; the wide-number clause is `[ENGINE]` E-4: NOT VERIFIED |
| 5 no stored figure, same bytes twice | TB, GL, PL, BS (byte-identical twice, nothing written), RD | PASS |
| 6 permission first, key kept apart | AUTH (48), TB, GL, PL, BS, SR (h), `Support/FinanceAuthorizeTest`, mutants x02, x09, x10, x11 | PASS |
| 7 order of checks | TB, GL, PL, QE (unknown key before date, mode, branch, cursor) | PASS |
| 8 unknown keys | TB, INP, QE (safe name echoed, unsafe counted, four handlers) | PASS |
| 9 dates and bounds, range limit | TB, GL, INP, QB (3660 accepted, 3661 refused naming `to`, every slice), mutants m11, m12, m14 | PASS |
| 10 branch filter | TB, GL, PL, RD, QP (line branch before entry branch), mutants x05 to x07 | PASS |
| 11 filter breaks the equation | TB, BS (`branch_filter_not_supported`), ASM | PASS |
| 12 sign conventions | ASM, QH (contra account), BS | PASS |
| 13 chart as it stands now, depth-first order | ASM, BS | PASS |
| 14 inactive and deleted accounts | ASM, TB, GL, PL, BS, QH, mutant m24 | PASS |
| 15 `include_zero` | ASM, QH, QB | PASS |
| 16 one consistent answer, at most 6 statements | RD (one statement each), TB, GL, PL, BS (counter: 3 or 4, constant), QT (counts 3 and 4 at every size) | PASS on the stand-in; isolation is `[ENGINE]` E-3: NOT VERIFIED |
| 17 two modes | TB | PASS |
| 18 trial balance as at | TB, ASM, QH | PASS |
| 19 the row that counts, as at | TB | PASS |
| 20 period mode | TB, ASM, QB (one-day period), mutants m22, m32 | PASS |
| 21 the row that counts, period | ASM | PASS |
| 22 reversals in the trial balance | TB | PASS |
| 23 not paged | TB | PASS |
| 24 inputs | GL | PASS |
| 25 the account (not found, header, inactive) | GL | PASS |
| 26 header of the answer | GL, ASM, QB | PASS |
| 27 rows, reversal `source_id` and `line_no` | RD, ASM, QE | PASS |
| 28 order and running balance | GL, ASM, RD, QB, QP (posted out of order), mutants m01, m19 | PASS; the collation clause is `[ENGINE]` E-6: NOT VERIFIED |
| 29 paging | GL, RD, ASM, QP (sizes 1 to 7 and 200, exact multiple, cursor inside an entry, cursor naming no row, cursor before, at, after the range, malformed cursors, lower-case ids), mutants m02, m16, m18, m28, m33 | PASS |
| 30 empty range | GL, ASM, RD | PASS |
| 31 opening balance as one aggregate | GL, RD | PASS on the stand-in; plan is `[ENGINE]` E-2: NOT VERIFIED |
| 32 ledger agrees with trial balance | INV, GL, QP (branch-filtered, every account), mutant m28 | PASS |
| 33 inputs (profit and loss) | PL | PASS |
| 34 sections | PL, ASM | PASS |
| 35 the row that counts, profit and loss | PL, ASM | PASS |
| 36 hierarchy and subtotals | PL, ASM, QH (mixed header split by section, to any depth), mutants m25, m27 | PASS |
| 37 year-end entries | PL, RD, QE, mutants m08, m09 | PASS |
| 38 comparison | PL, ASM, QH (both directions, negative change), mutant m26 | PASS |
| 39 reversals in profit and loss | PL, QB, QE | PASS |
| 40 branch (profit and loss) | PL | PASS |
| 41 inputs (balance sheet) | BS | PASS |
| 42 sections | BS, ASM, QH | PASS |
| 43 equation reported, never forced | BS, ASM | PASS |
| 44 result carried into equity | BS, ASM, QB (first and last day of the year), QE (two fiscal years), QH, mutants m20, m21, m39 | PASS |
| 45 the row that counts, balance sheet | BS, ASM | PASS |
| 46 retained earnings and the year-end entry | BS, QE, INV | PASS |
| 47 reversed and reposted entry, four dates | BS | PASS |
| 48 debits equal credits | INV, QB (day by day across the year start) | PASS |
| 49 the accounting equation | INV, BS, QB | PASS |
| 50 profit equals the change in equity | INV, QB, QE (with a year-end entry and its reversal in the window) | PASS |
| 51 the three reports agree | INV | PASS |
| 52 every posting source | INV | PASS |
| 53 no audit, no lock, no write | AUTH, TB, GL, PL, BS, RD, SR (a) | PASS |
| 54 the registered key | `Support/FinanceAuthorizeTest` (exactly twenty-four keys, `finance.reports.view` present, not branch-scoped), AUTH | PASS |
| 55 no disclosure beyond the figures | GL, ASM, RD, INP, QE (unknown-key refusal carries no unsafe name, no value) | PASS |
| 56 stable response shape | TB, GL, PL, BS, ASM (whole `toArray()` compared, key lists exact) | PASS |
| 57 no migration | `git diff --stat main...HEAD -- modules/host/database modules/host/.env.example` empty (ran), SR (a) | PASS |
| 58 no projection; timing recorded | SR (b), no `account_balances` anywhere in `packages/finance/src` or `modules/host/app` (grep, ran), QT measurement (section "F4 timing"), ENG E-5 | PASS on the stand-in; E-5 `[ENGINE]`: NOT VERIFIED |
| 59 source rules | SR (a) to (h): 21 tests, each rule with a planted-violation control and an anti-vacuity check (the scan set is shown to hold the named files, over 300 files for the package-wide rules) | PASS |
| 60 tenancy | AUTH (two tenants), SR (g) | PASS |
| 61 existing tests only gain rows | `git diff main...HEAD --numstat` (ran), see "Test run summary" | PASS |
| 62 four new refusal codes | COD (3 tests; 5 in the file) | PASS |
| 63 engine clauses held and reported | ENG E-1 to E-6 (six cases, all skipped) | NOT VERIFIED (by design; see below) |

Counting: 63 criteria. 62 PASS on the stand-in; five of those (4, 16, 28, 31, 58) also name an engine clause whose engine part is NOT VERIFIED, listed in the last section. AC-63 is the held list itself and is NOT VERIFIED by design. 0 FAIL.

## Mutation sweep

Method (read, from the previous agent's scratchpad files): a prepended autoloader serves a mutated copy of one production class from the scratchpad for the duration of one `pest` process, so the working tree is never written. A control `m00` serves an unchanged copy (`differs=no`, exit 0). Each mutant was run against the developer files first, then the QA files, with `--stop-on-failure`; the recorded `served=yes differs=yes` line proves the mutant was loaded. Mutants m01 to m33 except m07 (32), m34, m35, m36, m39, m42, m45, m46 (7): **39 mutants**, covering the window boundaries of the SQL (`<`, `<=`, `>`, `>=` at each split), the range, page-size and cursor bounds, the `year_close` exclusion and its reversal, the draft filter, the provisional rules, the sign of the comparison, the running balance carry, the equity carry (the three terms of `prior_years_result`), the zero-row rules, the deleted-account rule, `is_balanced`, and the page look-ahead.

| Outcome | Count | Mutants |
|---|---|---|
| Killed by the developer's own tests | 33 | m01 to m05, m08 to m17, m19 to m30, m32, m33, m35, m39, m42, m46 |
| Survived the developer's tests, killed by a QA test (gap closed by QA) | 6 | m06, m18, m31, m34, m36, m45 |
| Survived everything | 0 | |
| Equivalent mutants | 0 identified | |

The six gaps, each now pinned by a QA test (confirmed on the final QA files: `t049qa-mutqa-m06/18/31/34/36/45.txt`, each a red run, exit 1, `served=yes differs=yes`):

| Mutant | What it changed | Developer suite | Killed by |
|---|---|---|---|
| m06 | the general ledger's range upper bound `<= to` made `< to` | green | `QaStatementBoundariesTest` (GL inclusive at both ends), `QaStatementLedgerPagingTest` (order, paging) |
| m18 | `hasMore = count > size` made `>=` (a page that exactly fills the size claims a next page) | green | `QaStatementLedgerPagingTest` (every size 1 to 7 and 200, exact multiple of the page size) |
| m31 | the period trial balance's `provisional` window `[from,to]` made `[to,to]` | green (exit 0 on the whole developer and first-QA set) | `QaStatementBoundariesTest` (provisional from every period between `from` and `to`, three data rows red) |
| m34 | the range's debit sum `>= from` made `> from` (a line dated on `from` lost from the ledger totals) | green | `QaStatementBoundariesTest` (three lines of 99999999999999.0000 and GL both ends), `QaStatementLedgerPagingTest` |
| m36 | the period opening split `< from` made `<= from` (a line dated on `from` counted as opening) | green | `QaStatementBoundariesTest` (same two tests plus the line-branch test) |
| m45 | the profit and loss provisional ignoring the comparison range | green | `QaStatementBoundariesTest` (provisional from the comparison range) |

Note on timing of the records: m01 to m33 ran at 09:30 to 09:57, before the last edit of `QaStatementBoundariesTest.php`, `QaStatementLedgerPagingTest.php` and the fixture at 09:58; that is why m31 shows exit 0 in `t049qa-mutsummary.txt` and is shown killed only in `t049qa-mutsummary3.txt` (10:32, final QA files). The six rows above rest on the later re-runs.

### Eleven further mutants run by this agent (ran)

Chosen to cover what the first sweep did not touch: the sign rule, the permission key of each handler, the balance sheet's branch refusal, the trial balance column placement, the line-or-entry branch rule in all three journal reads, and the cursor's upper-case fold. Same method (prepended autoloader, scratchpad copy, nothing written to the tree), a control `x00` first. The first pass (`t049qab-mutsummary.txt`) went through `auto_prepend_file` and printed no test output, only exit codes; so each was re-run through a temporary copy of `phpunit.xml` whose bootstrap is the mutant loader (the copy `modules/host/phpunit.qabmut.xml` was removed by the script; checked afterwards) to name the test that goes red. Exit codes of both passes agree.

| Mutant | Change | Result | First red test (file) |
|---|---|---|---|
| x00 | control, unchanged class | exit 0, `differs=no` | none |
| x01 | `NaturalSign`: credit-normal accounts `debit - credit` | killed | `StatementAssemblyTest` "takes debit minus credit for an asset and an expense, credit minus debit for the other three" |
| x02 | balance sheet checks `finance.journal.view` instead of the reports key | killed | `StatementAuthorizationMatrixTest` "refuses a caller without the key before any chart, calendar or journal statement runs..." |
| x03 | balance sheet no longer refuses `branch_id` | killed | `GetBalanceSheetTest` "refuses branch_id with any value as branch_filter_not_supported, after unknown keys and before the date" |
| x04 | `Figures::columns`: a negative net not negated into the credit column | killed | `GetTrialBalanceTest` "answers the position as at 2026-02-28 exactly as AC-18 lists it, compared whole" |
| x05 | position sums: branch rule `coalesce(l.branch_id, e.branch_id)` made `l.branch_id` | killed | `StatementReadsTest` "counts a line by its own branch, else its entry's, and a line with neither in no branch" |
| x06 | profit sums: same change | killed | `StatementReadsTest` "counts a profit line by its own branch, else its entry's" |
| x07 | ledger page sums: same change | killed | `StatementReadsTest` "reads a line's effective branch and filters the page and the sums by it" (also `QaStatementLedgerPagingTest`, which went red first when ordered ahead of it) |
| x08 | cursor `after_number` no longer folded to upper case | killed | `StatementInputTest` "reads a whole cursor and folds the number to upper case" |
| x09 | profit and loss handler: permission check removed | killed | `StatementAuthorizationMatrixTest` (same test as x02) |
| x10 | trial balance handler checks `finance.accounts.view` | killed | `StatementAuthorizationMatrixTest` (same) |
| x11 | general ledger handler: permission check removed | killed | `StatementAuthorizationMatrixTest` (same) |

Together: 50 mutants (39 + 11) plus two unchanged-class controls; 0 survived the developer's and the QA tests together; the developer's suite alone missed 6 (all closed by QA tests).

## F4 timing (plan step F4, AC-58): a measurement, not an assertion

Read from `t049qa-timing.jsonl` (one run of `QaStatementTimingTest`, 295 s, 09:21 to 09:26, `QA_STATEMENT_TIMING_STAGES=10000,50000,100000,250000`). **Stand-in only**: SQLite, no `ANALYZE`, the ledger written straight into the tables (two lines an entry, balanced, 265 accounts on a three-level chart, a fifth of the entries on one busy cash account), one process, three runs per report (median shown; the spread between the three runs of one report reaches 30 to 85 percent in the file, for example 301, 552 and 564 ms for the busy-account deep page at 500,000 lines, so read the figures as orders of magnitude). It says nothing about MySQL 8.4 or MariaDB 10.4. E-5 stays held and NOT VERIFIED.

Largest ledger built: 250,000 entries, 500,000 lines, 51,980 lines on the busiest account. Median milliseconds:

| Report | 20,000 lines | 100,000 | 200,000 | 500,000 | journal statements |
|---|---|---|---|---|---|
| trial balance as at | 113 | 1093 | 1955 | 4727 | 3 |
| trial balance, period month | 93 | 1000 | 1590 | 4357 | 3 |
| trial balance, period year | 204 | 1487 | 2028 | 5390 | 3 |
| profit and loss, year | 161 | 1024 | 1662 | 3807 | 3 |
| profit and loss, year with comparison | 133 | 936 | 2081 | 5610 | 3 |
| balance sheet | 222 | 909 | 1718 | 5434 | 4 |
| general ledger, busy account, first page | 33 | 72 | 153 | 368 | 3 |
| general ledger, busy account, deep page | 26 | 59 | 137 | 552 | 3 |
| general ledger, ordinary account, a year | 7 | 9 | 23 | 34 | 3 |

What the numbers show: the statement count is constant (3, and 4 for the balance sheet) at every size, inside AC-16's ceiling of 6; the three statement reports grow roughly linearly with the line count (about 8 to 11 ms per 1000 lines from 100,000 lines upward, on the stand-in), so at 500,000 lines they are already at or just above 5 s here; the general ledger page is bounded by the page size and stays under 0.6 s at 500,000 lines (the busy-account deep page is the slowest, 552 ms median). I make no claim on the 3,000,000-line E-5 target: that is the production engine's, not measured here. Whether a statements projection or FP-502 is owed rests on the engine measurement, as the spec says; the stand-in numbers are only an early indication that the as-at reports read the journal from its start.

## Defects

None. BUG count: 0 critical, 0 major, 0 minor.

## Regression risks / notes

- **The warning that hides every pass.** In this environment (no `.env`, by design) every test, old and new, finishes with a `phpdotenv` warning, so the Pest summary shows 3509 passed and 12256 warnings; the JUnit file, which counts each as passed, is the usable total (15602 passed, 164 skipped, 10 failed). The nine child-process failures are produced by the same cause. On a machine with a real `.env` those nine are expected to pass; that was not tried here (it needs a `.env`).
- The tenancy fixture printed repeated `unlink(...tenant-a.sqlite): Resource temporarily unavailable` and `rmdir ... Directory not empty` warnings during the whole run (Windows file locking while another process held the SQLite file); no test failed on it.
- The whole suite took 17812 s (about 4.9 h) because another suite was running on the machine; compare with the 82 s warm figure in `CLAUDE.md` only as a statement about the load, not about the code.
- The developer's source rule (c) (no machine arithmetic on a figure) is a name pattern: an operator on a variable not named like a figure would not be reported. I grepped `Statements/`, the four slice directories and `Journal/StatementReads.php` for `round`, `floor`, `ceil`, `(float)`, `array_sum`, `floatval`, `number_format`, `intdiv`, `bcadd`, `bcsub` and `float`: only two comments match. The arithmetic of every figure goes through `Figures` and `BigDecimal`.
- On the SQLite stand-in a stored sum can come back as a double, exact only to about 15 significant digits; the code reads it through `Amounts::fromStored`, and the exact wide-number behaviour is E-4, not proven here.
- The review (reviewer49) records that the plan's as-built section and two documents may still say that the statements key check delegates to the shared helper (changed by W-1). Not re-checked by QA.
- `QaStatementTimingTest` appears as one skipped test in a normal gate run (it needs `QA_STATEMENT_TIMING_STAGES`); it asserts nothing and builds up to half a million lines when asked, in about five minutes.
- Mutation harness files are in the scratchpad only (`t049qa-mut*.php`, `t049qab-mut*.php`); nothing of it is in the tree.

## NOT VERIFIED

Under ENGINE_HOLD nothing here ran against MySQL or MariaDB. The six held cases of `modules/host/tests/Engine/FinanceSchemaEngineTest.php` (all skipped in the recorded run) are the whole of AC-63:

- E-1: each of the three reports is one grouped statement that reads the entry date index for a bounded range and sorts no line table (`EXPLAIN` on MySQL 8.4 and MariaDB 10.4; also the derived-table join syntax on both engines).
- E-2: the general ledger reads through `(account_id, entry_id)`, the page bounded by its limit, the opening balance one aggregate (also AC-31).
- E-3: isolation: an uncommitted posting is in no figure, and a committed one in every figure; a ledger page and its prior balance in one snapshot (AC-16). The reviewer's R-1 fix to this case (page two running balance 110.0000) was checked by reading only, never run.
- E-4: sums above 15 significant digits exact and in full (AC-4).
- E-5: the three-million-line timing harness against 5 s and 1 s (AC-58). Only the stand-in timing above exists.
- E-6: the number-order assumption of AC-28 on the engine's collation, and the folded lower-case cursor number.
- Also not verified: any behaviour that depends on the engine's decimal handling of `sum()` over very wide columns, the engine's real plans, lock behaviour of a concurrent poster, and a clean pass of the nine child-process tests in an environment with a `.env`.
- Not re-run by QA in this session: the whole suite (the tree did not change after it started, see "Provenance"), and the mutation sweep m01 to m46 (read from the recorded output).

Files created by QA (uncommitted): `packages/finance/tests/Statements/QaStatementBoundariesTest.php`, `QaStatementEventsTest.php`, `QaStatementHierarchyTest.php`, `QaStatementLedgerPagingTest.php`, `QaStatementTimingTest.php`, `packages/finance/tests/Support/qa-statement-fixture.php`, and this report. No production file was changed.

History: Run 1 (`qa49`): stalled before reporting. Run 2 (this report): PASS.
