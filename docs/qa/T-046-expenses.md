# QA Report: T-046 (Expenses: categories, approval, payment from a financial account, payment reversal)

Branch `ai/T-046-expenses`, diff `fbba4db` (T-043, already QA'd) to HEAD `009fbb7` (chunks A to J, the documents and review round 1), plus twelve new untracked QA files (eleven tests and one fixture, all mine). No `.env` exists in the worktree (harness rule), so every DB-backed test prints one `file_get_contents(.env)` PHP warning; Pest reports those as "warnings", which are passes. ENGINE_HOLD applies: nothing connected to a real MySQL or MariaDB; everything ran on the SQLite stand-in and the held engine cases never ran.

## Verdict: PASS

No defect found. Every AC from 1 to 74 is covered by at least one passing automated test, except the `[ENGINE]` clauses, which are NOT VERIFIED (list at the end). 140 production mutants were run over the areas the reviewer did not read; the shipped suite killed 139, the one survivor (C7) is killed by a new QA test, and a byte-different control stayed green. My own files were then mutation-tested alone (75 mutants): 71 killed, 4 are only reachable by pure unit tests (equivalent at handler level); every gap that sweep showed in my tests was closed and re-verified. Eight notes (N-1 to N-8) are reported, none is a defect against the spec as written.

## Acceptance criteria coverage

"dev" names the shipped test file (a name in one column may cover one clause of the AC; several files are listed where several exist); "QA" names my files under `packages/finance/tests/Qa/`: `QaExpenseCategoryHostileTest` (categories), `QaExpenseRecordHostileTest` (recording), `QaExpenseDecisionHostileTest` (approve, reject, cancel), `QaExpensePayHostileTest`, `QaExpenseReverseHostileTest`, `QaExpenseClosedCodeTest` (the six closed files), `QaExpenseReadsHostileTest`, `QaExpensePermissionsTest`, `QaExpenseSecretOnFailureTest`, `QaExpenseCorruptDataTest`, `QaExpenseSeamTest`; the shared fixture is `Support/qa-expense-fixture.php`. The AC-to-file map was built by searching the test titles for each AC number, then read; it was not taken from the developer's report.

| AC | Test(s) | Result |
|----|---------|--------|
| AC-1 | dev: CategoryInputTest, CreateExpenseCategoryTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-2 | dev: CategoryInputTest, CreateExpenseCategoryTest, DeleteExpenseCategoryTest, ExpenseRowsTest, ExpenseTenantSchemaTest, ExpenseWidthsTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-3 | dev: CategoryInputTest, ExpenseWidthsTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-4 | dev: CategoryInputTest, CreateExpenseCategoryTest, ExpenseAccountRuleTest, ExpenseCategoryReferrersTest, UpdateExpenseCategoryTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-5 | dev: CategoryInputTest, CreateExpenseCategoryTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-6 | dev: CategoryInputTest, ExpenseRowsTest, UpdateExpenseCategoryTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-7 | dev: DeactivateExpenseCategoryTest, ExpenseRowsTest, ReactivateExpenseCategoryTest, UpdateExpenseCategoryTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-8 | dev: DeleteExpenseCategoryTest, ExpenseRowsTest; QA: QaExpenseCategoryHostileTest | PASS |
| AC-9 | dev: ExpenseCategoryReferrersTest; the chart's own T-032, T-033, T-042 tests; QA: QaExpenseCategoryHostileTest (header, subtype, type via reactivation re-judge) | PASS |
| AC-10 | dev: ExpenseRecordTest, ExpenseRowsTest, GetExpenseCategoryTest, ListExpenseCategoriesTest; QA: QaExpenseCategoryHostileTest, QaExpenseReadsHostileTest | PASS |
| AC-11 | dev: ExpenseInputTest, ExpenseRowsTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-12 | dev: ApproveExpenseTest, ExpenseInputTest, GetExpenseTest, RejectExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-13 | dev: ExpenseInputTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-14 | dev: ExpenseInputTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-15 | dev: ExpenseInputTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-16 | dev: ExpenseInputTest, ExpenseWidthsTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-17 | dev: ExpenseInputTest, ExpenseWidthsTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-18 | dev: ExpenseInputTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-19 | dev: ExpenseInputTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-20 | dev: ExpenseRecordTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest, QaExpenseSeamTest | PASS |
| AC-21 | dev: ExpenseRecordTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest | PASS |
| AC-22 | dev: ExpenseCategoryReferrersTest, ExpenseEngineTest, RecordExpenseTest; QA: QaExpenseRecordHostileTest, QaExpenseSeamTest | stand-in PASS (single-connection replay, lost-race answer by seam); two-connection race NOT VERIFIED [ENGINE] |
| AC-23 | dev: ApproveExpenseTest, ExpenseInputTest, ExpenseRowsTest, ExpenseStatusTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-24 | dev: ApproveExpenseTest, DecisionJudgeTest, RejectExpenseTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-25 | dev: ApproveExpenseTest, DecisionJudgeTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-26 | dev: DecisionJudgeTest, ExpenseInputTest, ExpenseRowsTest, ExpenseWidthsTest, RejectExpenseTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-27 | dev: CancelExpenseTest, DecisionJudgeTest, ExpenseInputTest, ExpenseRowsTest, ExpenseWidthsTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-28 | dev: ApproveExpenseTest, CancelExpenseTest, ExpenseInputTest, RejectExpenseTest; QA: QaExpenseDecisionHostileTest | PASS |
| AC-29 | dev: ApproveExpenseTest, CancelExpenseTest, DeactivateExpenseCategoryTest, DeleteExpenseCategoryTest, ExpenseEngineTest, ExpenseStatusTest, RejectExpenseTest; QA: QaExpenseDecisionHostileTest, QaExpenseSeamTest | stand-in PASS (state refusals, locked-row re-judgement by seam, zero-row flip); races NOT VERIFIED [ENGINE] |
| AC-30 | dev: ApproveExpenseTest, ExpenseReadsTest, RecordExpenseTest; QA: QaExpenseDecisionHostileTest, QaExpenseReadsHostileTest, QaExpenseRecordHostileTest | PASS |
| AC-31 | dev: ApproveExpenseTest, CancelExpenseTest, DecisionJudgeTest, ExpenseInputTest, RejectExpenseTest; QA: QaExpenseDecisionHostileTest, QaExpenseSeamTest | PASS |
| AC-32 | dev: ExpenseInputTest, PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-33 | dev: ExpenseInputTest, PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-34 | dev: PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-35 | dev: PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-36 | dev: ExpenseTextTest, PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-37 | dev: BankTransactionTypeTest, CreateExpenseCategoryTest, ExpenseEngineTest, ExpenseRowsTest, ExpenseTenantSchemaTest, PayExpenseTest; QA: QaExpensePayHostileTest | PASS (rows, atomicity under forced failures, unique key by raw double insert); unique-key race NOT VERIFIED [ENGINE] |
| AC-38 | dev: PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-39 | dev: ExpenseRecordTest, ExpenseRowsTest, PayExpenseTest; QA: QaExpensePayHostileTest, QaExpenseSeamTest | PASS |
| AC-40 | dev: ExpenseRecordTest, PayExpenseTest; QA: QaExpensePayHostileTest | PASS |
| AC-41 | dev: ExpenseEngineTest, PayExpenseTest; QA: QaExpenseSeamTest | stand-in PASS (second look by seam, statement order); two-connection proof NOT VERIFIED [ENGINE] |
| AC-42 | dev: BankTransactionRecordTest, ExpenseReadsTest, ExpenseRecordTest, GetExpenseTest, PayExpenseTest, ReverseExpensePaymentTest; QA: QaExpenseCorruptDataTest | PASS |
| AC-43 | dev: PayExpenseTest; QA: QaExpensePayHostileTest, QaExpenseSeamTest | PASS |
| AC-44 | dev: ExpenseEngineTest, ExpenseRowsTest, PayExpenseTest | construction PASS (order of statements, both id orders, source scan h); two-connection proof NOT VERIFIED [ENGINE] |
| AC-45 | dev: ExpenseEngineTest, PayExpenseTest | NOT VERIFIED [ENGINE]; the lock-taking writers are proven by construction only |
| AC-46 | dev: BankTransactionRecordTest, GetBankTransactionTest, ListBankTransactionsTest, PayExpenseTest; QA: QaExpenseClosedCodeTest, QaExpensePayHostileTest | PASS |
| AC-47 | dev: ExpenseReadsTest, ExpenseRecordTest, GetExpenseTest, PayExpenseTest; QA: QaExpensePayHostileTest, QaExpenseReadsHostileTest | PASS |
| AC-48 | dev: ExpenseInputTest, ExpenseWidthsTest, ReverseExpensePaymentTest; QA: QaExpenseCorruptDataTest, QaExpenseReverseHostileTest, QaExpenseSeamTest | PASS |
| AC-49 | dev: BankTransactionMovementRowsTest, ExpenseRowsTest, ExpenseStatusTest, ExpenseTextTest, ReverseExpensePaymentTest; QA: QaExpensePayHostileTest, QaExpenseReverseHostileTest | PASS |
| AC-50 | dev: ReverseExpensePaymentTest; QA: QaExpenseClosedCodeTest, QaExpenseReverseHostileTest, QaExpenseSeamTest | PASS |
| AC-51 | dev: ReverseExpensePaymentTest; QA: QaExpenseReverseHostileTest | PASS |
| AC-52 | dev: ReverseExpensePaymentTest; QA: QaExpenseReverseHostileTest | PASS |
| AC-53 | dev: ExpenseEngineTest, ReverseExpensePaymentTest; QA: QaExpenseReverseHostileTest, QaExpenseSeamTest | PASS; race NOT VERIFIED [ENGINE] |
| AC-54 | dev: ExpenseReadsTest, GetExpenseTest; QA: QaExpenseReadsHostileTest | PASS |
| AC-55 | dev: ExpenseEngineTest, ExpenseInputTest, ExpenseRecordTest, ExpenseRowsTest, ListExpensesTest; QA: QaExpenseReadsHostileTest | PASS (one statement per page, order, filters, cursors); engine plan NOT VERIFIED [ENGINE] |
| AC-56 | dev: ExpenseReadsTest, ExpenseRowsTest, GetExpenseCategoryTest, GetExpenseTest, ListExpenseCategoriesTest, ListExpensesTest, QaFinanceSourceRulesTest; QA: QaExpenseReadsHostileTest | PASS |
| AC-57 | dev: ExpenseCategoryReferrersTest, ExpenseReadsTest, ExpenseRecordTest, ExpenseRowsTest, GetExpenseTest; QA: QaExpenseDecisionHostileTest, QaExpenseReadsHostileTest | PASS |
| AC-58 | dev: ExpenseRecordTest, ExpenseTenantSchemaTest (every fact is a stored column); QA: QaExpenseDecisionHostileTest, QaExpenseReverseHostileTest (every fact read back from the view) | PASS |
| AC-59 | dev: ExpenseAuthorizationMatrixTest, FinanceAuthorizeTest, PayExpenseTest, ReverseExpensePaymentTest; QA: QaExpensePermissionsTest | PASS |
| AC-60 | dev: CancelExpenseTest, ExpenseAuthorizationMatrixTest, GetExpenseCategoryTest, GetExpenseTest, PayExpenseTest, ReverseExpensePaymentTest; QA: QaExpensePermissionsTest | PASS |
| AC-61 | dev: ApproveExpenseTest, CancelExpenseTest, CreateExpenseCategoryTest, DeactivateExpenseCategoryTest, DeleteExpenseCategoryTest, ExpenseAuthorizationMatrixTest, GetExpenseCategoryTest, ...; QA: QaExpenseCategoryHostileTest, QaExpensePermissionsTest | PASS |
| AC-62 | dev: ApproveExpenseTest, CancelExpenseTest, CreateExpenseCategoryTest, DeactivateExpenseCategoryTest, DeleteExpenseCategoryTest, PayExpenseTest, ReactivateExpenseCategoryTest, ...; QA: QaExpenseCategoryHostileTest, QaExpenseRecordHostileTest, QaExpenseSecretOnFailureTest | PASS |
| AC-63 | dev: ApproveExpenseTest, CancelExpenseTest, CreateExpenseCategoryTest, DeactivateExpenseCategoryTest, DeleteExpenseCategoryTest, ExpenseAuthorizationMatrixTest, ReactivateExpenseCategoryTest, ...; QA: QaExpenseCategoryHostileTest, QaExpensePermissionsTest | PASS |
| AC-64 | dev: CreateExpenseCategoryTest, ExpenseRowsTest, ExpenseWriterFailureTest, PayExpenseTest, QaExpenseSourceRulesTest, ReverseExpensePaymentTest; QA: QaExpenseSecretOnFailureTest | PASS |
| AC-65 | dev: QaExpenseSourceRulesTest rules (a) to (k) with planted controls; QA: planted-file runs P1 to P7 (below) | PASS |
| AC-66 | dev: QaExpenseSourceRulesTest rules (a) to (k) with planted controls; QA: planted-file runs P1 to P7 (below) | PASS |
| AC-67 | dev: ExpenseEngineTest, ExpenseMigrationsTest, ExpenseTenantSchemaTest, ExpenseWidthsTest | PASS on the stand-in; unique-key engine proofs NOT VERIFIED [ENGINE] |
| AC-68 | dev: ExpenseStatusTest (the eleven codes, unique, snake case, docblocks), QaFinanceSourceRulesTest; QA: every refusal string asserted across the QA files | PASS |
| AC-69 | dev: BankTransactionInputTest, BankTransactionRecordTest, BankTransactionTypeTest, PostBankTransactionTest, ReverseBankTransactionTest; QA: QaExpenseClosedCodeTest | PASS |
| AC-70 | dev: ReverseJournalEntryTest; QA: QaExpenseClosedCodeTest, QaExpenseReverseHostileTest | PASS |
| AC-71 | dev: ExpenseAuthorizationMatrixTest | PASS |
| AC-72 | git diff of the pre-existing tests | PASS: git diff of every pre-existing test file shows additions only (rows, keys, titles); no assertion removed or loosened, nothing skipped |
| AC-73 | dev: ExpenseEngineTest | PASS as a held set: the one 'refuses to reach the engine' case runs, 11 [ENGINE] cases are skipped and reported NOT VERIFIED |
| AC-74 | dev: QaExpenseSourceRulesTest | PASS by the source scan (g), which fails for each planted route, queue, workflow, document-number, file-store name |

## Test run summary

Everything ran from `modules/host` with a throwaway `APP_KEY` in the process environment, one PHP process at a time, after my last edit.

| Step | Command | Result |
|------|---------|--------|
| Targeted, my files | `pest` on the eleven QA files (`packages/finance/tests/Qa/QaExpense*.php`) | `Tests: 298 warnings (3590 assertions)`, 221 s: 298 passed, 0 failed (the "warnings" are the one `.env` warning of every DB-backed case, which are passes) |
| Lint | `composer lint` | `{"tool":"pint","result":"passed"}` (after `pint` fixed import order and a fully-qualified name in six of my files) |
| Static analysis | `vendor/bin/phpstan clear-result-cache`, then `composer stan` (whole project) | `[OK] No errors`. Two earlier runs flagged my own files (54 errors, then 1: `Throwable::$context`, an unhandled `match`, a void result used); all fixed before the closing run, without `assert()` or ignores |
| Boundaries | `composer deptrac` | Violations 0, Skipped 0, Uncovered 1579, Allowed 2689, Warnings 0, Errors 0 |
| Scans after adding files | `QaFinanceSourceRulesTest`, `QaCashSourceRulesTest`, `QaBankTransactionSourceRulesTest`, `QaExpenseSourceRulesTest`, `ToolchainGroupCoverageTest`, `QaAssertionShapeGuardTest`, `QaJournalSourceRulesTest`, `VerticalSliceLayoutTest`, `ExpenseMigrationsTest`, `ExpenseEngineTest`, `QaVocabularyRenameSweepTest` | `Tests: 1 failed, 133 warnings (887 assertions)`: the one failure is the vocabulary sweep with exactly its two baseline hits (see below); the other ten files pass. None of my files spawns a child process, so none is in `toolchainGroupFiles()`; basenames and function names are unique across the repository (checked) |
| Full suite | `vendor/bin/pest` (whole repository, background, after the last edit to any test) | `Tests: 10 failed, 6670 warnings, 1627 passed (60305 assertions)`, 3204.07 s. No skipped count is printed (the held engine cases skip by their own tag). |

The 10 failures are exactly the expected ones and nothing else failed: the nine env-only child-Pest cases (`HostTestSuiteCollectionTest` 1, `ModuleMakeAtomicGenerationTest` 1, `QaGeneratedModuleTestDiscoveryTest` 1, `QaHostSuiteCollectionProofTest` 2, `QaModuleConnectionRemovalTest` 1, `QaRegenerationGuardTest` 2, `QaTestSuiteIsolationTest` 1) and `QaVocabularyRenameSweepTest` with a hit list of exactly the two baseline entries (`.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`; checked by the list, not the count, and no third entry). No `config:cache` timeout occurred. Every shipped test file the task added (32) or edited (21) passed, and so did my eleven files.

Changes to the tree by QA: twelve new untracked files (`packages/finance/tests/Qa/QaExpense*.php` x11, `packages/finance/tests/Support/qa-expense-fixture.php`) and this report; one memory note under `.claude/agent-memory/qa-engineer/`. `git status` shows no production change, no stray `phpunit` configuration, no `.env`, no planted file.

## Defects

None.

## Notes (not defects)

- N-1 (AC-35, AC-36). An expense whose branch has been soft-deleted since it was recorded cannot be paid: the posting service refuses the line-1 branch dimension (`unknown_reference` naming `lines.0.branch_id`), nothing is written, and the expense stays `approved`; cancelling it is the way out. The spec accepts an inactive branch and says nothing of a deleted one at payment time. Probed once; not pinned in a test (the spec is silent).
- N-2 (AC-3, AC-17). Control characters in free text are judged before the trim, so `"Fuel\n"` is refused as a control character while `"  Fuel  "` and Unicode separators are trimmed. This is the shared `Input::text` behaviour of T-042 and T-043 (their N-2); a reference made only of whitespace, tabs and newlines is "blank" and stored as null, while a tab inside a text is refused. Pinned in my category and record files as the current behaviour.
- N-3 (AC-24). A lower-case actor id cannot be driven through a handler: the permission resolver refuses it `not_permitted` before the self-approval rule is reached (SQLite compares ids case-sensitively; an engine collation may not). The upper-casing in the self-approval compare is therefore killed only by the pure `DecisionJudgeTest` (mutant B1); no handler-level test can exist.
- N-4. `BankTransactionType::direction()` for the new type is read by nothing on any path this task adds: mutating it to `In` leaves every handler-level test green (I9) and only the shipped pure `BankTransactionTypeTest` notices. Dead data today, harmless.
- N-5 (AC-62). The `after` of the category deactivate, reactivate and delete audit rows carries the code (and the flag), not "code, name, account id" as AC-62's parenthetical lists for a category; the create and update rows carry the full shape. The shipped tests pin the shape that is built and my audit test pins it too; the spec's parenthetical is most naturally read as the create row.
- N-6 (AC-55). An unknown list filter, a null filter value and a mis-cased status all answer `validation`; for an unknown key the refusal carries no field name. The spec says `validation` without a field for these.
- N-7 (AC-73). On the SQLite stand-in a DECIMAL column is a REAL: `99999999999999.9999` read back as `100000000000000.0000` and `10000000000000.0001` as `10000000000000.0000` when I probed it. The spec marks the wide-number clause NOT VERIFIED on the stand-in; nothing here contradicts that, and it shows why the engine case matters.
- N-8 (AC-61). A soft-deleted employee holding every key is refused `not_permitted` on record and on category create (pinned in `QaExpensePermissionsTest`).

## Mutation testing

Mutants were served from scratch copies by a prepended autoloader (a `phpunit` configuration written to `modules/host` for the run and deleted after each batch, bootstrap in the scratchpad). A control that is byte-different but behaviourally identical (CTRL, a comment inside an expression) ran green with `served=yes`; every mutant reported `served=yes` except where a wrong file set meant the class was never loaded (reported as NOT-SERVED, never as survived). Test files were listed shipped first and runs stopped at the first red test (`--stop-on-failure`), so a kill is attributed to the shipped suite when a shipped file fails first. After every batch `git status` showed no production change; the one in-tree experiment (planted scan violations, below) added and removed seven files and was verified clean.

| Guard | Mutants | Killed by the shipped suite | Notes |
|-------|---------|-----------------------------|-------|
| Transition table (`canBecome`), cancel from approved, paid to cancelled, submitted to cancelled | A1 to A3 | 3 of 3 | A2 (paid to cancelled) is unreachable by any handler: only the pure `ExpenseStatusTest` kills it |
| Self-approval (case fold, cancel exemption, handler call removed in approve and reject, after the replay) and the replay rules (same reason needed, reject allowed from approved, cancel flips the status it read) | B1 to B9 | 9 of 9 | B1, B2 only by `DecisionJudgeTest` (N-3) |
| Refusal classes (allowed list, context, field, not-live class, not-live check) | R1 to R5 | 5 of 5 | R4, R5 also killed by my category file |
| Pay: overdraft compare (`>=`, flag ignored, never refused), second look (removed, moved after the status check), status check, lost-race answers (no-payment-row error, posting replay), entry lines (branch dimensions, texts), movement (sign, status), audit and entry leak of the description, account usable check, key after the body, lock set and order, peek retry, movement id | C1 to C22, C2b | 22 of 23 | **C7 survived** (see below); C4 and C3 were killed by the shipped seam only |
| Replay comparison (record: category, branch, date, amount, reference, description; pay: expense, account, date, reference) | D-rm1 to D-rm6, D-pm1 to D-pm4 | 10 of 10 | all by the pure `ExpenseRecordTest` |
| Reverse: reconciled check (absent, also refusing cleared), expense status, account usable, text given to the service, replay compare (date, reason), flips (movement, expense), audit reason, key after the body, cancelled re-judgement, audit amount | E1 to E13 | 13 of 13 | E3 and E12 were not killed by my reversal file alone (see below) |
| Category writes: count boundaries (update, delete), reactivation rule and chart check, no-op update, update rule, create rule, deactivation state, audit before-values, new-account check | K1 to K9, K12 | 10 of 10 | |
| Category input (code immutable, `is_active`, name limit, create keys, empty body) | CI1, CI3 to CI5 | 4 of 4 | |
| Expense account rule (control type, type, other-expense subtype, context) | G1 to G3, G5 | 4 of 4 | |
| Views and summaries (payment date, payer, entry numbers, reversal number, amount format, cancel reason, recorder, approver, reversal actor, `paid_at`, payment status, summary payment id, category flag, deletion mark) | V1 to V2, V4 to V6, V9 to V12, V15, V16 | 11 of 11 | V5, V10 were not killed by my read file at first (see below) |
| Reads (order, cursor, from, recorder filter, page-size ceiling, category cursor, `q` escape, soft-deleted listed, left join) | J1 to J3, J5, J6, J8 to J10, J13 | 9 of 9 | |
| Permission keys (all 15 handlers each given a different key) | KEY01 to KEY15 | 15 of 15 | by the shipped authorization matrix |
| Record (category check, inactive, branch, inactive branch accepted, second look, description in the audit) | L1 to L6 | 6 of 6 | |
| Input (zero accepted, blank reason, pay and approve key sets, blank reference, reason kind) | F1, F3, F4, F7, F9 | 5 of 5 | |
| Closed code (record classification, writer guard, movement reversal refusal and its context, journal guard in three shapes, `isPostable`, `direction`, transfer classification) | I1 to I6, I8 to I10 | 9 of 9 | I9: N-4 |
| Writers and failure class (status guards, previous-exception chain, raw failure returned) | H1, H3 to H5 | 4 of 4 | |

Totals: 140 distinct mutants (63 + 77), 139 killed by the shipped suite, 1 survived (C7), 1 byte-different control green. Full per-mutant table (143 rows incl. the two extra variants C6b, C7b run against my corrupt-data file) is in the appendix.

**The survivor, C7.** Removing `if ($posted->replayed) { return $this->lostRace($draft); }` from `PayExpenseHandler` left the shipped suite green: when the posting service answers a *replay* (the identical request is already posted under the payment's key) the handler would go on, write a movement and a payment row on top of an entry that already exists, and flip the expense. The shipped AC-42 rows use a raw seeded entry, which can only produce the service's *conflict* answer. `QaExpenseCorruptDataTest` posts the identical request through the published contract first (so the service answers a replay) and requires a `RuntimeException` with nothing written; it kills C7 (and C6, the missing-row error turned into a replay).

**What the sweep of my own files alone showed** (each fixed and re-verified by re-running the mutant): C3 and C4 (second look removed or moved after the status) needed a seam with a stale locked read showing the expense `approved` on an empty account: added to `QaExpenseSeamTest`; E3 (the reversal's expense-status check) and E12 (re-judging `cancelled` under the lock): added a raw-status case and a stale-payment seam; K2 (`> 1` for `> 0` on delete): my cases used two expenses, now exactly one; R2 (`expense_not_found` context): asserted now; V5 and V10 (amount format and `paid_at`): asserted now, with the clock rebound between recording and payment so the two instants differ; H5 (raw failure returned): my failing-write cases asserted only "no leak", and a `TypeError` has none, so each case now asserts the writer's own sanitized class; L5 (record second look) was first reported NOT-SERVED because of a PHP parse error in my own seam file (an unescaped apostrophe); fixed and re-run killed. Not killed by my files, and why: A2, B1, B2, I9 (pure-unit only, N-3 and N-4).

### Planted violations for the source scan (AC-65, AC-66, AC-74)

Seven files were created one at a time in the production tree, `QaExpenseSourceRulesTest` run, and the file removed: a builder write to `expenses` (rule a fails), `round(` on a cast (e), a `journal_entries` insert (d), `expense_payments` named under `packages/catalog` (c), a `Route::get` (g), a `delete()` on `expense_payments` (a and b fail), and a harmless file (green). Each violation was reported by the rule that owns it (the `delete()` by both the one-writer rule and the update-shape rule); the control stayed green; the tree was clean afterwards.

## Hostile and edge coverage (written by QA)

- Categories: the account rule over 21 kinds of account (both allowed subtypes, cost of goods, payroll, no subtype, assets, revenue and liability and equity carrying an allowed subtype name, every one of ten control types, alternating the two allowed subtypes because one account may hold each control type), context of every mismatch; unknown, deleted, inactive and header accounts, and the chart refusal coming before the rule; system accounts and accounts with postings accepted; 26 code values (alphabet, length 20 and 21, trailing newline, full-width and Arabic-indic characters, null byte, tab, non-strings) and code holders live and soft-deleted in three letter cases, namespaces of their own; 15 name values (150 and 151 multi-byte characters, control characters, invalid UTF-8); eleven forbidden keys named together; the AC-5 chain; update (10 ordered refusals, name only, account only while unused, a count of 1 and of 3, every status counted, no-op writes nothing, inactive renamable, audit before and after); deactivate and reactivate (state refusals, reactivation re-judging a changed subtype, a deactivated, deleted or header account); delete (every status refused with the count, soft delete keeps the code reserved, second delete refused); malformed ids first on four operations; one audit row per operation, none on refusal; every other expense key refused on all six writes.
- Recording: 37 amount spellings (floats and integers as numbers, signs, exponents, separators, whitespace, a newline, a null byte, five places, 14 and 15 integer digits, non-ASCII digits, three zero spellings, zero before the reference and the description), 20 date spellings (leap day, 2025-02-29, 2099 and 1999 outside every period, date-times, null and absent), branch (null, absent, malformed, trailing newline, unknown, soft-deleted refused, inactive accepted, lower case folded), category (null, malformed, unknown, deleted, inactive with the context), expense ids on four operations, text rules, 21 unknown keys named together, the AC-19 chain with the key and actor first, replay in four spellings, each of seven fields differing, replay after the category was deactivated and deleted and the branch removed, replay at a later status, equal content under two ids.
- Decisions: every operation against every status (18 cells: moves, replays or refuses with the allowed list, nothing written, nothing posted); the recorder approving or rejecting their own expense in six statuses with every key held and a changed reason; cancelling and paying their own; two approvers; reject then approve; reasons (10 shapes, 500 characters, multi-byte); four forbidden keys on all three; the key, actor, keys, id, reason order; the audit rows with before and after.
- Paying: the whole balance and one unit more on the bank, till and petty box with both figures, `0.0001` against an empty account, an account that may go negative, a future-dated payment against the all-dates balance, a payment dated before the expense; every non-approved status; unknown, inactive and deleted accounts with the context, and their order against the status and the balance; a company-wide account paying a branch's expense and a branch account another's (dimensions of both lines); closed, soft-closed with and without the adjustment key, no period; replay after the period closed, the account was deactivated and after reversal (`cancelled`), one-field conflicts for expense, account, date and reference, blank and null references equal; nine forbidden keys; the first-failing-check chain with absent and wrong-typed fields; the category's account or the ledger account made inactive, deleted or a header; the amount in the entry, the movement and the payment for three amounts; balances after payment and reversal.
- Reversal: the whole reversal (entry sides swapped line by line, fixed text, original `reversed`, payment and movement `cancelled` with the caller's reason, no new movement, balance, two audit rows with the exact after, caller text in no entry); replay and the `already_reversed` refusals; 15 malformed bodies in order; `reconciled` refused and `cleared` reversed; inactive and deleted accounts with the context, no balance check; before-original, closed, soft-closed, no period, the adjustment key; the same day; the catch-up and three refusals of it; a reversed expense refusing approve, reject, cancel and pay and the reversal entry not reversible by hand; the expense in five other statuses under a paid payment; a reversal that lost a race.
- Closed code: the post naming the type in three spellings on three account types; an id equal to an expense movement's id for two types and another account; earlier postings and reversals unchanged beside a payment, the overdraft counting the payment; the movement reversal of a pending and a cancelled expense movement with three dates, the order of its refusals; get and list showing the type, sign, reference, status, counter account and the entry id, before and after reversal, the type filter; the journal reversal refusing a payment entry (and a reversed one, and its reversal entry), and reversing manual, opening and sale entries; `has_movements` still refusing deletion.
- Reads: nine expenses over three dates, two branches, two recorders, three categories and six statuses (order, ties, every filter alone and together, inclusive bounds, empty ranges, unknown ids matching nothing, the approval queue before and after payment), 14 invalid filters, a keyset walk at nine page sizes, eight invalid page sizes and five invalid cursors (two more on categories), one statement per page with no transaction, a view with a soft-deleted category and branch, the whole trail of a reversed expense, no bank detail in a view; categories (get with the deletion mark, `is_active` strict, `q` against code and name with `%` and `_` literal, paging, 8 invalid filters).
- Permissions: all fifteen operations against each of the seven keys (exactly the operations the key owns get past it, on malformed input), against each of the other 18 Finance keys (none gets past), the seven expense keys against the cash and journal operations, five caller kinds (null, empty, non-ULID, unknown employee, no key) with zero statements on any table of the task, a soft-deleted holder.
- Secrets: a sentinel description, reference, reason, category name and four bank details through a whole life (record, replay, conflict, self-approval, reject, approve, pay, replay, conflict, cancel, reverse, replay, conflict); 13 injected failures (category insert; expense insert; approve, reject, cancel flips; payment insert; movement insert; the paid flip; the payment entry insert; payment, movement and expense reversal flips; the reversal entry insert) each scanned in the message, string form, trace, previous chain, bindings, log and rendered page with debug on and off, each asserted to be the writer's own sanitized class and to roll the request back; duplicate-key failures of the three writers.
- Corrupt data and seams: nine broken entry shapes and a null movement on every read, replay and reversal; an entry under the payment's key with no payment row for both answers of the service; a lost same-id race for payment, record and a reversal, and for the decisions (including a cancel racing a payment).

## NOT VERIFIED (ENGINE_HOLD)

Written, tagged `[ENGINE]`, skipped or held; none run; none claimed passed:

- AC-22: two simultaneous recordings of one id (the second insert waits and is answered from the winner's row). AC-29: approve against approve, reject, cancel; reject against cancel; cancel against a payment. AC-37: the `unique (expense_id)` race under two payment ids. AC-41: same payment id, whole balance, the second look seeing the winner committed while the account's lock was awaited; two payments of one expense under different ids. AC-44: the two-connection lock order (session 2 waiting at the financial account). AC-45: payment against payment, against a transfer out, against a money-out bank transaction (FP-517 still open for writers that do not take the account's lock). AC-53: two simultaneous reversals. AC-55: the engine plan of the page (`expense_date`, `(category_id, expense_date)`). AC-67: the unique keys (category code with a soft-deleted holder, one payment per expense, one per movement) on an engine. The races between category update or delete and a recording. The wide-number clause (`99999999999999.9999` plus `0.0001`, N-7). All are in `modules/host/tests/Engine/ExpenseEngineTest.php`: one case runs ("refuses to reach the engine"), eleven are skipped.
- Everything that depends on a lock mode: the shared and exclusive modes, gap locks, deadlock freedom against transfers, bank transactions, the financial-account and chart handlers and the period transitions; the snapshot timing of the second look. The stand-in compiles every lock to nothing: what is proven is the order of statements.
- Case-insensitive id and code comparison under an engine collation; the MySQL form of the DATE and DECIMAL columns read back as strings; `REPEATABLE READ` itself.
- Tenancy across two real databases (proven across two stand-in tenant databases by the shipped test).

## Regression risks / notes

- The six closed T-042, T-043 and T-033 files change how every stored movement type is classified (`isTransferRow` now keys on the two transfer types). Every older behaviour I exercised is unchanged (deposit, withdrawal and their reversal with the expense payment on the same account; the T-043 hostile files in the full gate); a future stored type must be classed in `BankTransactionType` first (the record still raises `ValueError` for an unknown one).
- A direct call to the published posting contract that reverses a payment's entry with another text or date leaves the payment `paid` (D-40, FP-516 territory); my tests pin that behaviour, so closing that gap later will correctly turn them red.
- The expense `status` column has an index but the approval queue (status plus date) does not (review S-2, a follow-up): the page is correct, the plan is an engine question.
- A payment is blocked for good by a soft-deleted expense branch (N-1).
- The vocabulary sweep's two baseline hits (an old developer memory note and `frontend/package-lock.json`) are the only hits in the whole tree; none of my files or this report is in the list.

## History

Run 1: PASS (first full run on this tree; no earlier QA run of T-046).

## Appendix: per-mutant results

"Against my QA file(s) alone" is the result of the same mutant run against my most relevant QA file only (not run for every mutant).

| ID | File | Change | Result against the shipped suite (first failing file) | Against my QA file(s) alone |
|---|---|---|---|---|
| A1 | ExpenseStatus | self::Approved => $to === self::Paid // $to === self::Cancelled, -> self::Approved => $to === self::Paid, | KILLED (ExpenseStatusTest) | KILLED (QaExpenseDecisionHostileTest) |
| A2 | ExpenseStatus | self::Paid => $to === self::Reversed, -> self::Paid => $to === self::Reversed //~ | KILLED (ExpenseStatusTest) | SURVIVED |
| A3 | ExpenseStatus | self::Submitted => $to === self::Approved // $to === self::Reje~ -> self::Submitted => $to === self::Approv~ | KILLED (ExpenseStatusTest) | KILLED (QaExpenseDecisionHostileTest) |
| B1 | DecisionJudge | strtoupper($actorId) === strtoupper((string) $row->created_by) -> $actorId === (string) $row->created_by | KILLED (DecisionJudgeTest) | SURVIVED |
| B2 | DecisionJudge | if ($kind === ExpenseInput::CANCEL) { return; } if (strtoupper -> if (strtoupper | KILLED (DecisionJudgeTest) | SURVIVED |
| B3 | ApproveExpenseHandler | removed: DecisionJudge::refuseOwn(ExpenseInput::APPROVE, $stored, $actorId); | KILLED (ApproveExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| B4 | RejectExpenseHandler | removed: DecisionJudge::refuseOwn(ExpenseInput::REJECT, $stored, $actorId); | KILLED (RejectExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| B5 | ApproveExpenseHandler | DecisionJudge::refuseOwn(ExpenseInput::APPROVE, $stored, $actor~ -> if (DecisionJudge::isReplay(ExpenseInpu~ | KILLED (ApproveExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| B6 | DecisionJudge | $status === ExpenseStatus::Rejected && (string) $row->rejected_~ -> $status === ExpenseStatus::Rejected, | KILLED (DecisionJudgeTest) | KILLED (QaExpenseDecisionHostileTest) |
| B7 | DecisionJudge | default => $status === ExpenseStatus::Cancelled && (string) $ro~ -> default => $status === ExpenseStatus::C~ | KILLED (DecisionJudgeTest) | KILLED (QaExpenseDecisionHostileTest) |
| B8 | DecisionJudge | ExpenseInput::APPROVE, ExpenseInput::REJECT => [ExpenseStatus::~ -> ExpenseInput::APPROVE, ExpenseInput::RE~ | KILLED (DecisionJudgeTest) | KILLED (QaExpenseDecisionHostileTest) |
| B9 | CancelExpenseHandler | $this->writer->cancel($draft->expenseId, $from, $actorId, $reas~ -> $this->writer->cancel($draft->expenseId~ | KILLED (CancelExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| R1 | ExpenseRefusals | 'allowed' => array_map(static fn (ExpenseStatus $case): string ~ -> 'allowed' => [], | KILLED (ApproveExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| R2 | ExpenseRefusals | ['expense_id' => $id], -> [], | KILLED (PayExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| R3 | ExpenseRefusals | 'An expense cannot be approved or rejected by the employee who ~ -> 'An expense cannot be approved or rejec~ | KILLED (ApproveExpenseTest) | KILLED (QaExpenseDecisionHostileTest) |
| R4 | ExpenseCategoryRefusals | FinanceRefusal::ExpenseCategoryNotLive, -> FinanceRefusal::ExpenseCategoryNotFound, | KILLED (DeleteExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| R5 | ExpenseCategoryRefusals | if ($row->deleted_at !== null) { -> if (false) { | KILLED (DeleteExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| C1 | PayExpenseHandler | if (BigDecimal::of($amount)->compareTo(BigDecimal::of($balance)~ -> if (BigDecimal::of($amount)->compareTo(~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C2 | PayExpenseHandler | if (! (bool) $account->allow_negative) { -> if (true) { | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C2b | PayExpenseHandler | if (BigDecimal::of($amount)->compareTo(BigDecimal::of($balance)~ -> if (BigDecimal::of($amount)->compareTo(~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C3 | PayExpenseHandler | $winner = $this->payments->byIdUnlocked($draft->paymentId); if ~ -> if ($peek === null) { | KILLED (PayExpenseTest) | KILLED (QaExpenseSeamTest) |
| C4 | PayExpenseHandler | $winner = $this->payments->byIdUnlocked($draft->paymentId); if ~ -> if ($peek === null) { | KILLED (PayExpenseTest) | KILLED (QaExpenseSeamTest) |
| C5 | PayExpenseHandler | if ($status !== ExpenseStatus::Approved) { throw ExpenseRefusal~ -> if (false) { throw ExpenseRefusals::inv~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C6 | PayExpenseHandler | throw new RuntimeException('A journal entry exists under the ex~ -> return $this->reads->viewUnlocked($draf~ | KILLED (PayExpenseTest) | not run |
| C7 | PayExpenseHandler | removed: if ($posted->replayed) { return $this->lostRace($draft); } | SURVIVED | KILLED (QaExpenseCorruptDataTest) |
| C8 | PayExpenseHandler | ['balance' => $balance, 'amount' => $amount], -> ['balance' => $amount, 'amount' => $bal~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C9 | PayExpenseHandler | ['branch_id' => (string) $expense->branch_id]), -> ['branch_id' => (string) ($account->bra~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C10 | PayExpenseHandler | $account->branch_id === null ? [] : ['branch_id' => (string) $a~ -> ['branch_id' => (string) $expense->bran~ | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C11 | PayExpenseHandler | 'amount' => '-'.$amount, -> 'amount' => $amount, | KILLED (PayExpenseTest) | KILLED (QaExpensePayHostileTest) |
| C12 | PayExpenseHandler | 'status' => BankTransactionStatus::Pending->value, -> 'status' => BankTransactionStatus::Clea~ | KILLED (PayExpenseTest) | not run |
| C13 | PayExpenseHandler | 'bank_transaction_id' => $movementId, ], ); -> 'bank_transaction_id' => $movementId, '~ | KILLED (PayExpenseTest) | KILLED (QaExpenseSecretOnFailureTest) |
| C14 | PayExpenseHandler | $draft->paymentDate, ExpenseText::paymentEntry($code), null, -> $draft->paymentDate, (string) $expense-~ | KILLED (PayExpenseTest) | KILLED (QaExpenseSecretOnFailureTest) |
| C15 | PayExpenseHandler | $account = FinancialAccountRefusals::usable($account, $draft->f~ -> $account = $account ?? throw new LogicE~ | KILLED (PayExpenseTest) | not run |
| C16 | PayExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $draft = ExpenseInput::forPay($command-~ | KILLED (PayExpenseTest) | KILLED (QaExpensePermissionsTest) |
| C17 | PayExpenseHandler | array_unique(array_filter([$peekedLedger, $peekedCategoryAccoun~ -> array_unique(array_filter([$peekedLedge~ | KILLED (PayExpenseTest) | not run |
| C18 | PayExpenseHandler | $accountIds = array_values(array_unique(array_filter([$peekedLe~ -> $accountIds = array_values(array_unique~ | KILLED (PayExpenseTest) | not run |
| C19 | PayExpenseHandler | $account = $this->accounts->anyForUpdate($draft->financialAccou~ -> $account = $this->accounts->anyForUpdat~ | KILLED (PayExpenseTest) | not run |
| C20 | PayExpenseHandler | if ($peekedLedger !== (string) $account->account_id) { -> if (false) { | KILLED (PayExpenseTest) | not run |
| C21 | PayExpenseHandler | $changed = $this->expenseWriter->markPaid($draft->expenseId, $n~ -> $changed = $this->expenseWriter->markPa~ | KILLED (PayExpenseTest) | not run |
| C22 | PayExpenseHandler | $this->movementWriter->insertTransaction([ 'id' => $movementId, -> $this->movementWriter->insertTransactio~ | KILLED (PayExpenseTest) | not run |
| D-rm1 | ExpenseRecord | removed: (string) $expense->branch_id === $draft->branchId && | KILLED (ExpenseRecordTest) | not run |
| D-rm2 | ExpenseRecord | removed: && (string) $expense->expense_date === $draft->expenseDate | KILLED (ExpenseRecordTest) | not run |
| D-rm3 | ExpenseRecord | removed: && BigDecimal::of(Money::stored($expense->amount))->compareTo($draft->amount) === 0 | KILLED (ExpenseRecordTest) | not run |
| D-rm4 | ExpenseRecord | removed: && self::nullable($expense->reference) === $draft->reference | KILLED (ExpenseRecordTest) | not run |
| D-rm5 | ExpenseRecord | && (string) $expense->description === $draft->description; -> ; | KILLED (ExpenseRecordTest) | not run |
| D-rm6 | ExpenseRecord | removed: (string) $expense->category_id === $draft->categoryId && | KILLED (ExpenseRecordTest) | not run |
| D-pm1 | ExpenseRecord | removed: (string) $payment->expense_id === $draft->expenseId && | KILLED (ExpenseRecordTest) | not run |
| D-pm2 | ExpenseRecord | removed: && (string) $payment->financial_account_id === $draft->financialAccountId | KILLED (ExpenseRecordTest) | not run |
| D-pm3 | ExpenseRecord | removed: && (string) $payment->payment_date === $draft->paymentDate | KILLED (ExpenseRecordTest) | not run |
| D-pm4 | ExpenseRecord | && self::nullable($payment->reference) === $draft->reference; -> ; | KILLED (ExpenseRecordTest) | not run |
| E1 | ReverseExpensePaymentHandler | if ((string) $movement->status === BankTransactionStatus::Recon~ -> if (false) { | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E2 | ReverseExpensePaymentHandler | if ((string) $movement->status === BankTransactionStatus::Recon~ -> if ((string) $movement->status !== Bank~ | KILLED (ReverseExpensePaymentTest) | not run |
| E3 | ReverseExpensePaymentHandler | if ($status !== ExpenseStatus::Paid) { -> if (false) { | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E4 | ReverseExpensePaymentHandler | $account = FinancialAccountRefusals::usable($account, (string) ~ -> $account = $account ?? throw new Runtim~ | KILLED (ReverseExpensePaymentTest) | not run |
| E5 | ReverseExpensePaymentHandler | ExpenseText::paymentReversal((string) $category->code), -> $draft->reason, | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E6 | ReverseExpensePaymentHandler | if ((string) $payment->reversal_date !== $draft->reversalDate /~ -> if ((string) $payment->reversal_reason ~ | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E7 | ReverseExpensePaymentHandler | if ((string) $payment->reversal_date !== $draft->reversalDate /~ -> if ((string) $payment->reversal_date !=~ | KILLED (ReverseExpensePaymentTest) | not run |
| E8 | ReverseExpensePaymentHandler | removed: $this->flip($this->movementWriter->markTransactionReversed((string) $payment->bank_transa~ | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E9 | ReverseExpensePaymentHandler | removed: $this->flip($this->expenseWriter->markReversed((string) $expense->id, $now), 'expense', $~ | KILLED (ReverseExpensePaymentTest) | not run |
| E10 | ReverseExpensePaymentHandler | 'reason' => $draft->reason, 'journal_entry_id' -> 'reason' => '', 'journal_entry_id' | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseReverseHostileTest) |
| E11 | ReverseExpensePaymentHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $draft = ExpenseInput::forReverse($comm~ | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpensePermissionsTest) |
| E12 | ReverseExpensePaymentHandler | if ((string) $payment->status === ExpensePaymentStatus::Cancell~ -> $status = ExpenseStatus::from | KILLED (ReverseExpensePaymentTest) | KILLED (QaExpenseSeamTest) |
| E13 | ReverseExpensePaymentHandler | 'amount' => Money::stored($payment->amount), -> 'amount' => '0.0000', | KILLED (ReverseExpensePaymentTest) | not run |
| CTRL | ReverseExpensePaymentHandler | $this->categories->byIdUnlocked((string) $expense->category_id) -> $this->categories->byIdUnlocked((string~ | SURVIVED | not run |
| C7b | PayExpenseHandler | removed: if ($posted->replayed) { return $this->lostRace($draft); } | KILLED (QaExpenseCorruptDataTest) | not run |
| C6b | PayExpenseHandler | throw new RuntimeException('A journal entry exists under the ex~ -> return $this->reads->viewUnlocked($draf~ | KILLED (QaExpenseCorruptDataTest) | not run |
| K1 | UpdateExpenseCategoryHandler | if ($count > 0) { -> if ($count > 1) { | KILLED (UpdateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K2 | DeleteExpenseCategoryHandler | if ($count > 0) { -> if ($count > 1) { | KILLED (DeleteExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K3 | ReactivateExpenseCategoryHandler | removed: ExpenseAccountRule::assert($account); | KILLED (ReactivateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K4 | ReactivateExpenseCategoryHandler | removed: $account = LedgerAccountCheck::postable($this->chart, (string) $row->account_id, 'account~ | KILLED (ReactivateExpenseCategoryTest) | not run |
| K5 | UpdateExpenseCategoryHandler | if ($changed === []) { -> if (false) { | KILLED (UpdateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K6 | UpdateExpenseCategoryHandler | removed: ExpenseAccountRule::assert($account); | KILLED (UpdateExpenseCategoryTest) | not run |
| K7 | CreateExpenseCategoryHandler | removed: ExpenseAccountRule::assert($account); | KILLED (CreateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K8 | DeactivateExpenseCategoryHandler | if (! (bool) $row->is_active) { -> if (false) { | KILLED (DeactivateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K9 | UpdateExpenseCategoryHandler | $before[$field] = (string) $row->{$field}; -> $before[$field] = $value; | KILLED (UpdateExpenseCategoryTest) | KILLED (QaExpenseCategoryHostileTest) |
| K12 | UpdateExpenseCategoryHandler | $account = LedgerAccountCheck::postable($this->chart, $changed[~ -> $account = LedgerAccountCheck::postable~ | KILLED (UpdateExpenseCategoryTest) | not run |
| CI1 | CategoryInput | if (array_key_exists('code', $body)) { -> if (false) { | KILLED (CategoryInputTest) | KILLED (QaExpenseCategoryHostileTest) |
| CI3 | CategoryInput | $name = (string) Input::text($body['name'] ?? null, Limits::ACC~ -> $name = (string) Input::text($body['nam~ | KILLED (CategoryInputTest) | KILLED (QaExpenseCategoryHostileTest) |
| CI4 | CategoryInput | private const CREATE_KEYS = ['code', 'name', 'account_id']; -> private const CREATE_KEYS = ['code', 'n~ | KILLED (CategoryInputTest) | not run |
| CI5 | CategoryInput | if ($body === []) { -> if (false) { | KILLED (CategoryInputTest) | not run |
| G1 | ExpenseAccountRule | if ($account->controlType !== ControlType::None) { -> if (false) { | KILLED (ExpenseAccountRuleTest) | KILLED (QaExpenseCategoryHostileTest) |
| G2 | ExpenseAccountRule | if ($account->type !== AccountType::Expense) { -> if (false) { | KILLED (ExpenseAccountRuleTest) | not run |
| G3 | ExpenseAccountRule | && $account->subtype !== AccountSubtype::OtherExpense) { -> ) { | KILLED (ExpenseAccountRuleTest) | KILLED (QaExpenseCategoryHostileTest) |
| G5 | ExpenseAccountRule | 'control_type' => $account->controlType->value, -> 'control_type' => 'none', | KILLED (ExpenseAccountRuleTest) | not run |
| V1 | ExpenseView | $payment === null ? null : (string) $payment->payment_date, -> $payment === null ? null : (string) $ex~ | KILLED (ExpenseReadsTest) | KILLED (QaExpenseReadsHostileTest) |
| V2 | ExpenseView | $payment === null ? null : self::nullable($payment->created_by), -> self::nullable($expense->created_by), | KILLED (GetExpenseTest) | KILLED (QaExpenseReadsHostileTest) |
| V4 | ExpenseView | $reversalEntryId === null ? null : ($numbers[$reversalEntryId] ~ -> $entryId === null ? null : ($numbers[$e~ | KILLED (ExpenseReadsTest) | not run |
| V5 | ExpenseView | Money::stored($expense->amount), -> (string) $expense->amount, | KILLED (GetExpenseTest) | KILLED (QaExpenseReadsHostileTest) |
| V6 | ExpenseView | self::nullable($expense->cancel_reason), -> self::nullable($expense->rejected_reaso~ | KILLED (GetExpenseTest) | not run |
| V9 | ExpenseView | $payment === null ? null : self::nullable($payment->reversed_by~ -> $payment === null ? null : self::nullab~ | KILLED (ExpenseReadsTest) | not run |
| V10 | ExpenseView | 'paid_at' => $this->paidAt, -> 'paid_at' => $this->recordedAt, | KILLED (GetExpenseTest) | KILLED (QaExpenseReadsHostileTest) |
| V11 | ExpenseView | $payment === null ? null : (string) $payment->status, -> $payment === null ? null : 'paid', | KILLED (ExpenseReadsTest) | not run |
| V12 | ExpenseSummary | $row->expense_payment_id === null ? null : (string) $row->expen~ -> null, | KILLED (ListExpensesTest) | not run |
| V15 | ExpenseCategoryView | (bool) $row->is_active, -> true, | KILLED (GetExpenseCategoryTest) | not run |
| V16 | ExpenseCategoryView | $row->deleted_at === null ? null : (string) $row->deleted_at, -> null, | KILLED (GetExpenseCategoryTest) | not run |
| J1 | ExpenseRows | ->orderByDesc('expenses.expense_date')->orderByDesc('expenses.i~ -> ->orderBy('expenses.expense_date')->ord~ | KILLED (ListExpensesTest) | KILLED (QaExpenseReadsHostileTest) |
| J2 | ExpenseRows | $page->where('expenses.expense_date', '<', $afterDate) -> $page->where('expenses.expense_date', '~ | KILLED (ListExpensesTest) | not run |
| J3 | ExpenseRows | $query->where('expenses.expense_date', '>=', $filters['from']); -> $query->where('expenses.expense_date', ~ | KILLED (ListExpensesTest) | KILLED (QaExpenseReadsHostileTest) |
| J5 | ExpenseRows | $query->where('expenses.created_by', $filters['recorded_by']); -> $query->where('expenses.approved_by', $~ | KILLED (ListExpensesTest) | KILLED (QaExpenseReadsHostileTest) |
| J6 | ListExpensesHandler | $requested < 1 // $requested > $max -> $requested < 1 // $requested >= $max | KILLED (ListExpensesTest) | KILLED (QaExpenseReadsHostileTest) |
| J8 | ExpenseCategoryRows | $page->where('code', '>', $afterCode) -> $page->where('code', '>=', $afterCode) | KILLED (ListExpenseCategoriesTest) | KILLED (QaExpenseReadsHostileTest) |
| J9 | ExpenseCategoryRows | self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'], -> self::LIKE_ESCAPE.'%', '_'], | KILLED (ListExpenseCategoriesTest) | not run |
| J10 | ExpenseCategoryRows | $query = $this->query()->whereNull('deleted_at'); -> $query = $this->query(); | KILLED (ListExpenseCategoriesTest) | not run |
| J13 | ExpenseRows | ->leftJoin('expense_payments', 'expense_payments.expense_id', '~ -> ->join('expense_payments', 'expense_pay~ | KILLED (ListExpensesTest) | not run |
| KEY01 | ApproveExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | KILLED (QaExpensePermissionsTest) |
| KEY02 | RejectExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY03 | CancelExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY04 | RecordExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY05 | PayExpenseHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | KILLED (QaExpensePermissionsTest) |
| KEY06 | ReverseExpensePaymentHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY07 | GetExpenseHandler | $this->authorize->require($query->actorId, FinancePermissions::~ -> $this->authorize->require($query->actor~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY08 | ListExpensesHandler | $this->authorize->require($query->actorId, FinancePermissions::~ -> $this->authorize->require($query->actor~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY09 | GetExpenseCategoryHandler | $this->authorize->require($query->actorId, FinancePermissions::~ -> $this->authorize->require($query->actor~ | KILLED (ExpenseAuthorizationMatrixTest) | KILLED (QaExpensePermissionsTest) |
| KEY10 | ListExpenseCategoriesHandler | $this->authorize->require($query->actorId, FinancePermissions::~ -> $this->authorize->require($query->actor~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY11 | CreateExpenseCategoryHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY12 | UpdateExpenseCategoryHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY13 | DeactivateExpenseCategoryHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY14 | ReactivateExpenseCategoryHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| KEY15 | DeleteExpenseCategoryHandler | $this->authorize->require($command->actorId, FinancePermissions~ -> $this->authorize->require($command->act~ | KILLED (ExpenseAuthorizationMatrixTest) | not run |
| L1 | RecordExpenseHandler | removed: $this->assertCategoryUsable($category, $draft->categoryId); | KILLED (RecordExpenseTest) | KILLED (QaExpenseRecordHostileTest) |
| L2 | RecordExpenseHandler | removed: ! (bool) $category->is_active => [FinanceRefusal::ExpenseCategoryInactive, 'The expense c~ | KILLED (RecordExpenseTest) | not run |
| L3 | RecordExpenseHandler | removed: $this->assertBranchKnown($draft->branchId); | KILLED (RecordExpenseTest) | KILLED (QaExpenseRecordHostileTest) |
| L4 | RecordExpenseHandler | if ($this->branches->state($branchId) !== BranchState::Unknown)~ -> if ($this->branches->state($branchId) =~ | KILLED (RecordExpenseTest) | not run |
| L5 | RecordExpenseHandler | $winner = $this->expenses->byIdUnlocked($draft->expenseId); if ~ -> $this->assertCategoryUsable | KILLED (RecordExpenseTest) | KILLED (QaExpenseSeamTest) |
| L6 | RecordExpenseHandler | 'reference' => $draft->reference, ], ); -> 'reference' => $draft->reference, 'desc~ | KILLED (RecordExpenseTest) | KILLED (QaExpenseSecretOnFailureTest) |
| F1 | ExpenseInput | if (! $amount->isPositive()) { -> if ($amount->isNegative()) { | KILLED (ExpenseInputTest) | KILLED (QaExpenseRecordHostileTest) |
| F3 | ExpenseInput | if ($value === null // PostingInput::isBlank($value)) { throw F~ -> if ($value === null) { throw FinanceRef~ | KILLED (ExpenseInputTest) | not run |
| F4 | ExpenseInput | private const PAY_KEYS = ['expense_payment_id', 'expense_id', '~ -> private const PAY_KEYS = ['expense_paym~ | KILLED (ExpenseInputTest) | KILLED (QaExpensePayHostileTest) |
| F7 | ExpenseInput | if ($value === null // PostingInput::isBlank($value)) { return ~ -> if ($value === null) { return null; | KILLED (ExpenseInputTest) | not run |
| F9 | ExpenseInput | $reason = $kind === self::APPROVE ? null : self::reason -> $reason = $kind === self::CANCEL ? null~ | KILLED (ExpenseInputTest) | not run |
| I1 | BankTransactionRecord | // BankTransactionType::from((string) $row->type)->isTransfer(); -> // ! BankTransactionType::from((string)~ | KILLED (BankTransactionRecordTest) | not run |
| I2 | BankTransactionWriter | BankTransactionType::tryFrom($type)?->isTransfer() !== false -> BankTransactionType::tryFrom($type)?->i~ | KILLED (BankTransactionMovementRowsTest) | not run |
| I3 | ReverseBankTransactionHandler | if (BankTransactionType::from((string) $stored->type) === BankT~ -> if (BankTransactionType::from((string) ~ | KILLED (ReverseBankTransactionTest) | KILLED (QaExpenseClosedCodeTest) |
| I4 | ReverseBankTransactionHandler | ['expense_payment_id' => (string) $owner->source_id], -> ['expense_payment_id' => (string) $stor~ | KILLED (ReverseBankTransactionTest) | KILLED (QaExpenseClosedCodeTest) |
| I5 | ReverseJournalEntryHandler | ($entry->source_type !== JournalSourceType::BankTransaction->va~ -> $entry->source_type !== JournalSourceTy~ | KILLED (ReverseJournalEntryTest) | KILLED (QaExpenseClosedCodeTest) |
| I6 | ReverseJournalEntryHandler | $entry->source_type !== JournalSourceType::BankTransaction->val~ -> $entry->source_type !== JournalSourceTy~ | KILLED (ReverseJournalEntryTest) | not run |
| I8 | BankTransactionType | return ! $this->isTransfer() && $this !== self::ExpensePayment; -> return ! $this->isTransfer(); | KILLED (BankTransactionTypeTest) | KILLED (QaExpenseClosedCodeTest) |
| I9 | BankTransactionType | self::Deposit, self::Interest, self::CashIn, self::TransferIn =~ -> self::Deposit, self::Interest, self::Ca~ | KILLED (BankTransactionTypeTest) | SURVIVED |
| I10 | BankTransactionType | return $this === self::TransferOut // $this === self::TransferI~ -> return $this === self::TransferOut; | KILLED (BankTransactionTypeTest) | not run |
| H1 | ExpenseWriter | ->where('status', ExpenseStatus::Submitted->value) ->update([ '~ -> ->update([ 'status' => ExpenseStatus::A~ | KILLED (ExpenseRowsTest) | not run |
| H3 | ExpensePaymentWriter | removed: ->where('status', ExpensePaymentStatus::Paid->value) | KILLED (ExpenseRowsTest) | not run |
| H4 | ExpenseWriteFailed | $table.' '.$operation.' (statement withheld)', [], $safe, -> $table.' '.$operation.' (statement with~ | KILLED (ExpenseWriterFailureTest) | KILLED (QaExpenseSecretOnFailureTest) |
| H5 | ExpenseWriteFailed | return $safe; } } -> return $failure; } } | KILLED (ExpenseWriterFailureTest) | KILLED (QaExpenseSecretOnFailureTest) |
