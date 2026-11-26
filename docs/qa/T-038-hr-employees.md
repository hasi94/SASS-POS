# QA Report: T-038 (HR employees: departments, designations, profiles, org chart, documents)

## Verdict: FAIL

One defect (BUG-1, minor) with a failing test that qa added. Everything else passes; no new failure in the gate. Base used for the diff: `f569008` (T-032 tip), a proper ancestor of `ca365ea`; `main` (`4ece505`) is behind it, so `git diff f569008...HEAD` is the task diff (242 files).

## Test run summary
- Commands (from `modules/host`, one PHP tool at a time, throwaway `APP_KEY`, no `.env`): `composer lint`, `phpstan clear-result-cache` + `composer stan`, `composer deptrac`, `composer test`.
- Lint rc 0, PHPStan rc 0 (No errors, also with the QA files), Deptrac rc 0, in both gate runs.
- Pest, final run: **11 failed, 5280 warnings, 1218 passed (40888 assertions)**, 6817 s (the machine stalled for part of it; the first run took 1450 s).
- Classification of the 11 failures:
  - 9 env-only (needs a `.env`, known): HostTestSuiteCollectionTest, ModuleMakeAtomicGenerationTest, QaGeneratedModuleTestDiscoveryTest, QaHostSuiteCollectionProofTest (2), QaModuleConnectionRemovalTest, QaRegenerationGuardTest (2), QaTestSuiteIsolationTest.
  - 1 baseline: QaVocabularyRenameSweepTest, exactly 2 hits (the T-026 developer note line 43 and `frontend/package-lock.json:2371`). Nothing new.
  - 1 qa-owned: `packages/hr/tests/Qa/HrQaHostileDocumentsTest.php` "accepts a real PDF whose name is longer than 255 characters" = BUG-1.
  - NEW failures against the product: none.
- History of the first gate (1450 s, 14 failed): the extra 5 were self-inflicted and are not product failures. My exported key was corrupted by a PHP warning captured into the variable (PluginSettingsStoreTest, QaHealthProbeResilienceTest failed on cipher/key), and my first draft of a QA file had two PHPStan errors (HostTestAnalysisEnforcementTest, QaTestCodeAnalysisCoverageTest). Both fixed; the second gate shows them passing.
- Not a gate step I could run: Pest reports "warnings" instead of "passed" for DB-backed cases without `.env`; assertions still ran (mutation kills below prove the tests execute).

## Acceptance criteria coverage
Tests are under `packages/hr/tests/` unless a path is given. "diff" = verified from `git diff f569008...HEAD`.

| AC | Test(s) | Result |
|----|---------|--------|
| 1, 2, 3, 4, 6, 7 | Schema/HrTenantSchemaTest, HrWidthsTest | PASS (stand-in). Live listing, information_schema, collation: NOT VERIFIED (ENGINE) |
| 1 (master untouched, diff) | diff: no master migration; only `migrations-tenant/` + catalogue | PASS |
| 5 | Schema/HrMigrationCatalogueTest | PASS |
| 8 | host QaHrSourceRulesTest; deptrac rc 0 | PASS |
| 9 | diff: nine existing tests edited, all rows added, none loosened (IdempotencyKeysSchema, MigrationTreeDiscipline, QaAccessCloseOutSweeps, QaAccessSchemaShape, QaToolchainRegistryCoverage, TenantBaselineBuilds, RefusalReasonTest, AuditCatalogueTest, plus `tests/Helpers.php` `tenantTreeTables` list). Whole-tree, widened: all of them. Note: Helpers.php is not named in D-40's closed list (additive, required) | PASS, noted |
| 10 | composer check pieces: lint, stan, deptrac pass; Pest has only the classified failures | PASS (with BUG-1 test red) |
| 11, 12 | Features/HrRegistrySyncTest | PASS |
| 13 | Features/HrOperationsSweepTest | PASS |
| 14 | Features/HrAuthorizationMatrixTest + each slice test; Qa: HrQaHostileDocumentsTest (stranger/blank/malformed actor over all slices) | PASS |
| 15-30 | Features/{Create,Update,Move,Deactivate,Reactivate,Delete,List,Get}Department*, GetDepartmentTree, Departments/*, HrDepartmentAtomicityTest | PASS. AC-18/29 races: NOT VERIFIED |
| 31-38 | Features/*Designation* | PASS |
| 39-49 | Features/{Create,Update}EmployeeProfile, Profiles/*; Qa: HrQaBoundariesTest (key-order no-op) | PASS. AC-45 race, AC-57: NOT VERIFIED |
| 50-56 | ListEmployeeProfiles, GetEmployeeProfile, ListDirectReports, HrProfileColumnSweepTest, HrProfileFieldsTest | PASS |
| 58 | HrAuthorizationMatrixTest, GetEmployeeProfileTest | PASS |
| 59, 61 | Features/HrSentinelTest, HrScenarioTest | PASS |
| 60 | access AuditWriterRedactionTest, AuditWriterCharacterisationTest, profile tests | PASS |
| 62 | GetEmployeeProfileTest | PASS |
| 63 | stated non-defect (plain storage) | N/A |
| 64 | HrAuthorizationMatrixTest (null, soft-deleted); Qa: stranger id over every slice | PASS |
| 65-69 | AddEmployeeDocumentTest, HrFileRulesTest, kernel Files tests; Qa: hostile names, hostile bodies, exact size bound | PASS except BUG-1 |
| 70 | AddEmployeeDocumentTest, DownloadEmployeeDocumentTest, kernel DocumentKeyTest; Qa: 12 forged `file_path` shapes | PASS |
| 71-79 | Download/Get/List/Update/Delete/ListExpiring tests | PASS. AC-80 race: NOT VERIFIED |
| 81 | QaHrSourceRulesTest | PASS (no scan claimed) |
| 82, 84 | Org/HrOrgChartTest, Contracts/NoOrgChartTest | PASS |
| 83 | Qa: HrQaBoundariesTest (resolvable approver list text, workflow source free of HR); diff: zero workflow files changed | PASS |
| 85 | Org/HrEmployeeDependentsTest, access DeleteEmployeeDependentsTest, host HrEmployeeDeleteHttpTest | PASS (T-010 AC-28, narrowed by a guard). Race: NOT VERIFIED |
| 86, 87 | DeleteDepartment/DeleteDesignation tests | PASS |
| 88-91 | Features/HrAuditSweepTest, slice tests | PASS |
| 98, 99, 101 | Features/HrScenarioTest, HrQueryLogTest, QaHrSourceRulesTest | PASS |
| 100, 102, 103, 104 | ListExpiringDocumentsTest, HrTenantSchemaTest, HrAuditSweepTest + list tests | PASS |

**NOT VERIFIED (ENGINE_HOLD):** AC-1 live listing and AC-4 information_schema half; AC-6 two-engine comparison; AC-7 unique-key collation; AC-18 simultaneous creation; AC-29 re-parent cycle race; AC-45 reports-to race (row locks only constructed, not exercised: `lockForUpdate` compiles to nothing on SQLite, mutant M28 survived for that reason); AC-57 concurrent profile create; AC-80 100-document race; AC-85 head-assignment vs delete race; engine plans, CHECK constraints.

## Mutation testing (41 mutants, production restored by copy + md5 compare each time; `git status` clean of scratch)
Killed 38, survived 3. Targets: authorization first (M01, M02), tenant in the document key (M03, M04, M05), audit redaction (M06 writer, M07 profile list, M08 document notes, M39 null stays null), delete guards (M09 access guard off, M10 head count, M11 reporter liveness, M34 census liveness), reports-to (M12 cycle, M13 self, M14 50-step bound), checksum (M15, M30 key check before store), page size and cursor (M16, M17, M18), expiry window (M19 end, M20 start), department depth and cycle (M21, M37), document limit and size (M22, M23), visibility (M24, M25), name stripping (M26), sensitive-without-key (M27), compensation (M31), date order and dob (M32, M33), medical rule (M35), employee live on add (M38), direct reports cap (M40, M41).

| Mutant | Result | Why |
|---|---|---|
| M28 department lock removed in the department snapshot read | SURVIVED, equivalent | locks are no-ops on SQLite; ENGINE, NOT VERIFIED |
| M29 declassify guard (`mayChangeConfidentiality`) switched off in the update handler | SURVIVED, dead code | to reach the check the actor must already see the document, which for a confidential one requires `view_confidential`, so the guard can never refuse. Only the class-level unit test covers it. Known item (d): reported, not a defect (defence in depth) |
| M36 cursor list-name check removed | SURVIVED, equivalent | the canonical re-encode compare on the next lines rejects a foreign-list cursor anyway |

Known items: (a) dependents-guard ordering is a lock-order matter, equivalent on SQLite (not re-run). (b) Identity page merge: `DatabaseEmployeeIdentities::pageAmong` is a chunked database tournament (limit 1..chunk/2 = 250, HR asks for at most 201); the developers' test compares 1,200 candidates in chunks of 500 against an unchunked reference. Note: raising `hr.max_page_size` above 249 would make the access contract throw `InvalidArgumentException`, not a refusal. (c) Add-document reads size, type and checksum from the staged file, then streams it into the store: a swap in between records a checksum of the old bytes; qa test (swapped reader) shows the add succeeds and the later download is refused `document_corrupt`, so tampered bytes are never served (minor, documented, no fix demanded). (d) as M29.

## Defects
### BUG-1 (minor)
- BUG-1 | AC-67 | failing test: `packages/hr/tests/Qa/HrQaHostileDocumentsTest.php` ("accepts a real PDF whose name is longer than 255 characters ...")
- Expected: a genuine PDF named `<400 characters>.pdf` is accepted, `original_name` stored truncated to 255 (AC-67: "stored ... truncated to 255").
- Actual: refused `file_type_not_allowed` ("The file name does not match the type of the file").
- Suspected location: `packages/hr/src/Documents/FileRules.php` `check()`: the extension is taken from `originalName()`, which has already truncated to 255 characters, so the extension is cut off. Judge the extension on the cleaned but untruncated name.

## Regression risks / notes
- Hostile inputs tested and handled: path traversal and absolute/drive/NUL/URL-encoded names (never reach the key or a path), control characters, Unicode, wrong-type bodies (script, HTML, SVG, executable, text, PNG as PDF), no/double/trailing-dot extensions, NUL-smuggled extension, empty and missing staged file, exact max and max+1 (no byte read), forged `file_path` in 12 shapes (store never asked, no audit row), hostile ids (validation or not_found, never echoed), non-employee actors. No idempotency keys exist in this spec.
- Observation (not a defect): `original_name` removes control characters (category Cc) but keeps bidirectional override characters (category Cf), so display-spoofing text is stored as is. Display only.
- Observation: a failure inside `finfo` on a staged file that disappears between `is_file` and `detect` surfaces as a raw `ErrorException`, not a refusal. Hard to reach; staged files are server-owned.
- AC-9: `modules/host/tests/Helpers.php` changed but is not in D-40's closed list.
- The vocabulary sweep reads untracked notes; this report describes the two baseline hits without quoting them.
- Files qa created: `packages/hr/tests/Qa/HrQaHostileDocumentsTest.php`, `packages/hr/tests/Qa/HrQaBoundariesTest.php`. No production file, `.env`, spec, plan or migration touched.

Run 1: FAIL (BUG-1).

---

# Round 2 (tip `6d77b2d`: BUG-1 fix `6229750`, review round 1 fixes)

## Verdict: FAIL

BUG-1 is fixed. One new defect (BUG-2, a test registry row missing) turns the closing gate red.

## What was re-tested
- BUG-1: the long-name test passes; mutant R08 (truncate before the extension check) is killed by it and by the developers' file-rules test.
- Item (c) swap test updated to the W-3 contract: the add is refused `validation` on `file`, no document row, no audit row, empty store. Passes. All other QA cases still stage in the system temp directory, which is the default staging directory, and pass.
- W-1 mitigation pinned in a new file, `packages/hr/tests/Qa/HrQaDocumentWriterRuleTest.php`: a scan of 1378 production files (packages/*/src, modules/*/src, modules/host/app, comments stripped) finds no document-table write outside `DocumentRows` and no call of its insert outside the add handler, and the add handler's insert names `is_confidential`. Planted controls: a second writer, a raw table write and an insert missing the column are each caught. The first draft of the writer-call regex missed `$this->documents->insert(`; the planted control caught that, and the pattern was fixed.

## Mutation of the fixes (11 mutants, restored by copy + md5 compare; production tree clean)
| Mutant | Result |
|---|---|
| R01 document-root refusal removed | KILLED |
| R02 staging-directory refusal removed | KILLED |
| R03 written-bytes comparison skipped | KILLED |
| R04 size-only comparison | KILLED |
| R05 checksum-only comparison | SURVIVED, equivalent (a size change always changes the SHA-256) |
| R06 contains-web-root clause dropped (root around a web root) | KILLED |
| R07 real-path comparison dropped | KILLED |
| R08 extension judged after truncation | KILLED |
| R09 key back in the compensation log (S-1) | KILLED |
| R10 store returns a wrong checksum | KILLED |
| R11 in-memory store returns a wrong size | KILLED |

## Runs
- Targeted Pest (hr tests, kernel Files tests, all access tests, QaHrSourceRulesTest, HrEmployeeDeleteHttpTest, HrSchemaEngineTest, QaVocabularyRenameSweepTest, TenantBaselineBuildsTest): 1 failed, 1060 warnings, 1 skipped, 249 passed (6760 assertions). The one failure is the baseline sweep with exactly 2 hits.
- Lint rc 0, PHPStan (after clear-result-cache) rc 0, Deptrac rc 0.
- Closing full gate (`composer test`, 2667 s): **13 failed, 5293 warnings, 1 skipped, 1223 passed (40975 assertions)**.
  - 9 env-only (known list; QaGeneratedModuleTestDiscoveryTest this time by a 60 s timeout, same cause).
  - 1 baseline: QaVocabularyRenameSweepTest, exactly 2 hits.
  - 1 load flake: QaCacheGuardBranchesTest (`artisan config:cache` exceeded its 60 s process timeout); passes when run alone.
  - 2 NEW: ToolchainGroupCoverageTest (both cases), see BUG-2.

## Defects
### BUG-2 (major for the gate, trivial to fix)
- BUG-2 | AC-10 | failing test: `modules/host/tests/Feature/ToolchainGroupCoverageTest.php` ("keeps the registry equal to the set of test files that really spawn a child process", and "reports a file that spawns a child process and is in no list")
- Expected: every test file that spawns a child process is listed in `toolchainGroupFiles()`.
- Actual: `packages/hr/tests/Documents/HrStagedFileReaderLocationTest.php` and `packages/kernel/tests/Files/LocalDocumentStoreTest.php` (added in `6d77b2d`) call `exec('cmd /c mklink /J ...')` and are in no list, so `composer test:fast` pays for them and `composer check` is red.
- Suspected location: the toolchain group registry used by that test; add the two files (rows only, never loosen). I did not edit it; the lead routes it to dev.

## NOT VERIFIED (additions to Run 1's list)
- S-2 file modes 0750/0640: the tests skip on Windows and never ran on this machine.
- W-4: reliance on gap locks and deadlock retry for the document-limit and name-uniqueness checks; engine-only, not exercisable on the stand-in.
- Everything in Run 1's engine list still stands.

Run 2: FAIL (BUG-1 fixed; BUG-2 new, registry rows missing).
