# Code review: T-038 (FP-270) HR: employees, departments, designations, documents

Branch `ai/T-038-hr-employees`. Reviewer: `reviewer38`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - tip `babe245` (diff from `81a9169`, 245 files) - APPROVE, no Critical, five Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | `employee_documents.is_confidential` column default is false; the safe default (D-33, AC-75) is confidential | not changed (D-64): committed migrations are never edited, the migration source rules reject a default change in an expand file, and the SQLite stand-in has no statement for it. Mitigation pinned by `HrQaDocumentWriterRuleTest` (one writer, always names the column). Engine-side change: FP-467 |
| W-2 | the staged-file reader opened any absolute path; the document root is shared by all tenants | fixed `6d77b2d` (D-63): refuses paths under the document root or outside the staging directory |
| W-3 | `put` streamed whatever was on disk with no cap; a swapped or grown staged file was stored | fixed `6d77b2d` (D-62): the store returns size and checksum of the bytes written; the add refuses and compensates on mismatch |
| W-4 | with zero existing rows the locking reads take only gap locks, so the document limit and the reports-to race resolve by deadlock plus one retry | documented in `DocumentRows`, `ReportsToChain` and the held engine test (D-65); NOT VERIFIED; FP-468. The plan's lock table still needs the sentence (architect) |
| W-5 | the web-root guard missed a document root that contains a web root, and symlinks | fixed `6d77b2d`: both directions, real-path forms |

Suggestions applied in `6d77b2d`: S-1 (no key in the compensation log), S-2 (modes 0750 and 0640, D-68), S-7 (test title), S-8 (escape character docblock). Filed: S-3, S-4, S-5, S-6 (FP-469), S-9 (FP-470).

Done well (reviewer): authorization is the first statement of all 28 handlers; server-minted document keys with the tenant segment checked before the store is asked; storage columns reachable through one read only; redaction in the one audit writer; the access delete guard stays inside the module boundary; add-document compensation; four expand-only migrations (77-80); tests assert behaviour and the edited lists were widened, none relaxed.

## QA - docs/qa/T-038-hr-employees.md

Round 1 (`ca365ea`): FAIL on BUG-1 (a PDF name longer than 255 characters lost its extension before the type check); fixed `6229750`. 41 mutants, 38 killed; survivors are a lock that is a no-op on SQLite, the unreachable declassify guard (D-66) and a redundant cursor check. Every AC maps to a passing test except AC-63 (stated non-defect).

Round 2 (`6d77b2d`): BUG-1 and the review fixes pass; 11 mutants of the fixes, 10 killed, 1 equivalent. FAIL on BUG-2 (two test files spawning a child process were not in the toolchain registry); fixed `99e8f9e` by moving the junction cases into two registered files.

Closing full gate at `6d77b2d`: pint, phpstan, deptrac clean; pest 13 failed, 1223 passed, 2667 s. Nine failures are env-only (no `.env` in the worktree), one is the baseline vocabulary sweep, one is a load flake (`config:cache` child process over its 60 s timeout, passes alone), two were BUG-2.

## NOT VERIFIED

- The BUG-2 fix (`99e8f9e`) was verified by targeted runs only (registry tests, hr Documents, kernel Files: 0 failed; lint, stan, deptrac clean), not by a further full gate or a QA re-run. The reviewer did not re-read the fix commits.
- Every `[ENGINE]` clause under ENGINE_HOLD: live schema checks (AC-1, AC-4, AC-6, AC-7), CHECK constraints and engine plans, the races AC-18, AC-29, AC-45, AC-57, AC-80, AC-85, all row-lock behaviour, and the W-4 gap-lock reliance.
- File modes 0750 and 0640 (the test skips on Windows).
- No clean full gate with a `.env` has run on this branch.
