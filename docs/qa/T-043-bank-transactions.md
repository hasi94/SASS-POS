# QA Report: T-043 (Bank transactions: deposit, withdrawal, bank charge, interest, adjustment, cash in, cash out)

Branch `ai/T-043-bank-transactions`, diff `fa8aac3` to HEAD (`63bb26b`, which includes review round 1: the locked "already reversed" decision, the debit-then-credit line-shape check, the retry after a missed peek), plus six new untracked QA files. No `.env` in the worktree (harness rule), so every DB-backed test carries one `file_get_contents(.env)` PHP warning; Pest reports those as "warnings", which are passes. ENGINE_HOLD applies: no real MySQL or MariaDB was reached; everything ran on the SQLite stand-in.

## Verdict: PASS

No defect found. Every AC from 1 to 69 is covered by at least one passing automated test, except the `[ENGINE]` clauses, which are NOT VERIFIED (list at the end). 93 production mutants were run; 90 were killed by the shipped tests, 2 survived them and are killed by new QA tests, 1 is equivalent. One residual leak outside the AC's stated scope is reported as a note (N-1), not a defect.

## Acceptance criteria coverage

Dev files: PBT `Features/PostBankTransaction/PostBankTransactionTest`, RBT `.../ReverseBankTransactionTest`, GBT `GetBankTransactionTest`, LBT `ListBankTransactionsTest`, MX `BankTransactionAuthorizationMatrixTest`, TYPE `Cash/BankTransactionTypeTest`, CAR `Cash/CounterAccountRuleTest`, INP `Cash/BankTransactionInputTest`, REC `Cash/BankTransactionRecordTest`, ROWS `Cash/BankTransactionMovementRowsTest`, WF `Cash/BankTransactionWriterFailureTest`, RJE `ReverseJournalEntryTest`, FAU `Support/FinanceAuthorizeTest`, SRC the host scans (`QaBankTransactionSourceRulesTest`, `QaCashSourceRulesTest`, `QaFinanceSourceRulesTest`), ENG `Engine/BankTransactionEngineTest`. QA files (new, all under `packages/finance/tests/Qa/`): QP `QaBankTransactionPostHostileTest` (15 tests), QV `QaBankTransactionReverseHostileTest` (11), QR `QaBankTransactionReadsHostileTest` (9), QI `QaBankTransactionIdempotencyHostileTest` (6), QS `QaBankTransactionSecretOnFailureTest` (6); shared fixture `packages/finance/tests/Support/qa-bank-transaction-fixture.php`.

| AC | Test(s) | Result |
|----|---------|--------|
| 1 | TYPE; QP (8 rows x 3 account types, exact allowed table) | PASS |
| 2 | INP, TYPE; QP (17 hostile type values, transfer types on every account type) | PASS |
| 3 | PBT; QP (24 type/account combinations, allowed list in the context) | PASS |
| 4 | PBT; QP (sign, both balances move by exactly the amount, 3 amounts x 8 rows) | PASS |
| 5, 6 | INP, PBT; QP (11 direction values, direction on every non-adjustment type, blank reasons) | PASS |
| 7, 8 | INP; QP (order chain), QR (17 malformed ids on get) | PASS |
| 9 | INP; QP (61 amount values through the handler, zero spellings, boundaries, 14-digit parse) | PASS |
| 10, 11 | INP; QP chain, QI (blank text equals no text) | PASS |
| 12 | INP; QP (unknown key beats every field) | PASS |
| 13 | INP, PBT; QP (field order, every stage with every later stage wrong; state order, nine stages) | PASS |
| 14 | PBT; QP (inactive, deleted, header, unknown counter for all 8 rows) | PASS |
| 15, 16, 17 | CAR, PBT; QP (38 account kinds + 4 financial accounts' ledger accounts x 8 rows = 336 outcomes against the spec table; context of the refusal) | PASS |
| 18 | PBT | PASS |
| 19, 20, 21 | PBT; QP (lines, totals, purpose, branch on both lines), QR (get equals post view for every row) | PASS |
| 22, 23 | PBT; QP (closed, soft-closed with and without the period key, no period, all 8 rows), QS (rollback on forced failure) | PASS |
| 24 | PBT; QP state chain | PASS |
| 25 | PBT; QP | PASS |
| 26 | PBT | PASS |
| 27, 28, 29 | PBT, REC; QI (7 spellings of one payload x 8 rows, world changed, after reversal; one-field conflicts, 11 fields x 8 rows) | PASS |
| 30 | PBT; QI | PASS |
| 31 | PBT; QI (either leg, pending and cancelled, both id orders) | PASS |
| 32 | PBT (stand-in seams) | stand-in PASS; two-connection race NOT VERIFIED |
| 33 | PBT; QV (entry with no movement, both service answers) | PASS |
| 34 | PBT; QI (replay by another employee; key before look-up) | PASS |
| 35 | PBT; QP (6 money-out rows including a bank charge: +0.0001 refused with both figures, whole balance passes, allow_negative) | PASS |
| 36 | PBT construction (both id orders), `QaBankTransactionSourceRulesTest` (d) | construction PASS; concurrency NOT VERIFIED |
| 37 | no code (documentation) | n/a |
| 38 | none runnable | NOT VERIFIED |
| 39 | RBT, INP; QV (11 malformed bodies in order, 500 multibyte characters) | PASS |
| 40, 41 | RBT; QV (all 8 rows restored to the exact balances, mirror lines, replay, other date or reason) | PASS |
| 42 | RBT; QV (real transfer legs, pending and cancelled, ahead of any replay) | PASS |
| 43 | RBT; QV (before original, same day, soft-closed with and without key) | PASS |
| 44 | RBT; QV (state chain: account, reconciled, balance, period) | PASS |
| 45 | RBT; QV (29.9999 refused / 30.0000 passes; money out never checked) | PASS |
| 46 | RBT; QV (reconciled refused, cleared reversed) | PASS |
| 47 | RBT; QV (contract reversal then catch-up, below the amount, one audit row) | PASS |
| 48 | RBT (seams) | seam PASS; race NOT VERIFIED |
| 49, 50 | RJE; QV (every real entry of 7 types + a real transfer entry refused in two spellings; manual, opening, sale still reversible; contract unchanged: `git diff fa8aac3 HEAD -- packages/contracts` is empty) | PASS |
| 51, 52, 53, 54 | GBT, LBT, ROWS; QR (22-row keyset walk at 10 page sizes, 12 filter cases, 24 validation cases, real transfer legs through get) | PASS |
| 55 | FAU, MX | PASS |
| 56, 57, 58 | PBT, RBT, MX; QR (5 caller kinds x 5 malformed bodies x post and reverse: not_permitted, no cash/ledger statement), QI | PASS |
| 59, 60, 61 | PBT, RBT, WF; QS (sentinel scan of audit, logs, refusals, views for description, reference, reason and bank details; failing insert and flip scanned in message, trace, chain, logged line and rendered page; retry kept for deadlock and lock wait) | PASS |
| 62, 63 | `git diff fa8aac3 HEAD` shows no migration, catalogue, `.env.example` or contract change; the T-042 schema tests are green unedited (full run) | PASS |
| 64, 65 | SRC (writer: 2 inserts, 2 updates, planted controls) | PASS |
| 66 | MX (two tenants) | PASS |
| 67 | TYPE | PASS |
| 68 | diff of existing tests: only `QaCashSourceRulesTest`, `QaFinanceSourceRulesTest`, `FinanceAuthorizeTest`, `ReverseJournalEntryTest` edited; the removed lines are the "only one update" assertion (generalised to two, each with the same keys and both guards, and a new in-method transfer guard check), the "snapshot" scan line (extended by one handler) and the key-count titles; none loosened, none deleted or skipped | PASS |
| 69 | ENG: the "refuses to reach the engine" case runs, the rest are `[ENGINE]`, skipped with the stated reason | PASS (as a held set) |

## Test run summary

Gate, run from `modules/host` with a throwaway `APP_KEY`, one PHP process at a time, after my last edit:

| Step | Command | Result |
|------|---------|--------|
| Lint | `composer lint` | `{"tool":"pint","result":"passed"}` |
| Static analysis | `vendor/bin/phpstan clear-result-cache`, then `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` (a first run flagged two things in my files, fixed) |
| Boundaries | `composer deptrac` | Violations 0, Skipped 0, Errors 0, Warnings 0, Allowed 2594, Uncovered 1485 |
| Scans after adding files | `QaFinanceSourceRulesTest`, `QaCashSourceRulesTest`, `QaBankTransactionSourceRulesTest`, `QaAssertionShapeGuardTest`, `ToolchainGroupCoverageTest`, `QaJournalSourceRulesTest`, `VerticalSliceLayoutTest` | 88 passed, 0 failed; none of my files spawns a child process, so none is in `toolchainGroupFiles()`; basenames are unique |
| Baseline before my files | `pest ../../packages/finance/tests` | 676 passed (1172 warnings are passes), 0 failed, 429 s |
| My files alone | the five QA test files | 47 passed, 0 failed |
| Full suite | `vendor/bin/pest` (whole repository, background) | `Tests: 10 failed, 5880 warnings, 1442 passed (50145 assertions)`, 2612.51 s. No skipped count is printed (the held engine cases skip by their own tag). The 10 failures are exactly the expected ones: the 9 env-only child-Pest cases (HostTestSuiteCollectionTest 1, ModuleMakeAtomicGenerationTest 1, QaGeneratedModuleTestDiscoveryTest 1, QaHostSuiteCollectionProofTest 2, QaModuleConnectionRemovalTest 1, QaRegenerationGuardTest 2, QaTestSuiteIsolationTest 1) and `QaVocabularyRenameSweepTest` with a hit list of exactly the 2 baseline entries (`.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`; checked by list, no third). No `config:cache` timeout occurred. Nothing else failed. |

## Defects

None.

## Notes (not defects)

- N-1 (AC-60 scope, plan risk 7). A database failure of the **posting service's own** journal write (not this task's two writer operations) raises the framework's query error, whose message embeds the statement with its bound values, including the entry `description`. Probed with a trigger aborting the `journal_entries` insert on a post whose description was a sentinel: the sentinel was in the exception message, so it reaches the application log. AC-60 limits its failed-write clause to this task's own two operations, which are clean (QS), and the plan records it; but the same free text the task keeps out of the audit trail can leave by this path. Follow-up row suggested with the T-042 "wrap the transfer leg insert" one: wrap the journal writer the same way.
- N-2. A description or reference that is only a control character (a tab, a line feed) is not characterised by the spec ("blank" or "contains a control character"); I did not pin it. A tab inside a longer text is refused as a control character, which AC-11 states.
- N-3. `0.00000` (five decimals, value zero) is refused `invalid_amount`, not `amount_not_positive`: the shape is judged before zero, as AC-9 says. Pinned in QP.
- N-4. The unique-violation backstop and every lock claim are statement-order proofs on a stand-in whose lock clauses compile to nothing. R17 below shows the one case where the order of a plain read versus a locking read of the original entry is protected only by the host source scan, not by a behavioural test (it cannot be made behavioural without an engine).
- N-5. Soft-deleted financial accounts are still listed by `ListBankTransactions` (history stays readable, plan Ruling 10); the spec is silent. Pinned by the developers' test.

## Mutation testing

Mutants were served from scratch copies by a prepended autoloader (a bootstrap in a temporary `phpunit.qamut.xml`, deleted after each run and at the end), except R17b, which edited the handler in place and was restored (asserted byte for byte by the driver). A byte-identical control ran first for each batch (`served=yes`, green). At the end `git status` shows no production change: only the six new QA files and the developers' own memory notes differ.

"dev" is the shipped tests of the slice (Post group: PBT, CAR, TYPE, INP, REC; Reverse group: RBT, REC, ROWS, WF; read group: GBT, LBT, ROWS, MX; RJE for the journal guard). A survivor was then run against my QA files.

| Guard | Mutants | Killed by shipped tests | Notes |
|-------|---------|-------------------------|-------|
| Line sides and sign (swap sides, sign flipped in the draft, money-out type direction flipped, interest and bank charge directions) | P01, D01, T04, T05 | 4 of 4 | |
| Counter rule table and control check (asset allowed, control type unchecked, subtype ignored, type ignored, interest to expense, adjustment direction flipped, bank charge to owner set, drop a pair of the owner set, drop other expense) | C01 to C09 | 8 of 9 | **C04 (type ignored, subtype alone compared) survived** the shipped tests; killed by QP (38 kinds incl. wrong type with right subtype, e.g. liability/capital) |
| Type-versus-account matrix (bank takes cash in, cash takes deposit, cash drops adjustment, check removed, second look before it) | T01 to T03, P12, P06b | 5 of 5 | |
| Second look after the account lock (removed, after the account judgement, after the type rule) | P05, P06, P06b | 3 of 3 | |
| Lost-race answer (conflict instead of an error for no movement, service replay ignored, backstop removed) | P07, P08, P09 | 3 of 3 | |
| Overdraft comparison, post and reversal (`>=`, flag ignored, wrong direction) | P02 to P04, R03 to R05 | 6 of 6 | |
| Locked "already reversed" decision (never, always, entry peek instead of the locked read) | R01, R02, R17, R17b | 4 of 4 | **R17** (locked read replaced by a plain read) survives every behavioural test on the stand-in, as locks compile to nothing; it is killed by the host source scan `QaBankTransactionSourceRulesTest` (d) / `QaCashSourceRulesTest` snapshot rule (R17b: 2 failed) |
| The flip's three guards and its count | W01 to W03, R07 | 4 of 4 | |
| Writer insert guards and failure wrapping | W04 to W07 | 4 of 4 | |
| Line-shape checks (numbering, first credit, second debit, same account, first not a debit, second not a credit) | K02 to K07 | 5 of 6 | **K04 (second line also a debit) survived**; killed by QV (new shapes "a both-sided second line", "a zero second line", "a zero first line"); K04b re-run against the final QV: killed |
| Counter account read by position (line 2 for money in) | K01 | 1 of 1 | |
| Replay comparison (counter, date, reference, description, type, account) and reversal replay (date, reason) | K08 to K15 | 8 of 8 | |
| Retry after a missed peek (throw instead, no second attempt) | P10, P11 | 2 of 2 | |
| Authorization order and keys (transact key wrong or late, adjust key dropped or late, reverse key wrong or after the body, get and list keys) | P13 to P16, R14, R15, G01, L01 | 8 of 8 | |
| Lock order (descending, counter account omitted), post and reversal | P18, P19, R12, R13 | 4 of 4 | |
| Reversal state order (cancelled re-judge, peek replay, transfer leg, account state, reconciled) | R06, R08 to R11 | 5 of 5 | |
| Audit content (description added, counter dropped, reason dropped) | P20, P21, R16 | 3 of 3 | |
| Branch dimension dropped | P17 | 1 of 1 | |
| Input (zero accepted, direction key by `isset`, transfer type unsupported dropped, adjustment reason optional, type folded, direction folded) | I01 to I06 | 6 of 6 | |
| Journal guard (purpose `transfer` only, removed) | J01, J02 | 2 of 2 | |
| Reads (page-size bounds, status unvalidated, account unchecked, line read for a leg, order asc and id asc, date bounds exclusive, cursor inclusive, account unscoped) | L02, L03, L05, L06, G02, O01 to O06 | 11 of 11 | L04 below |
| Cursor "either part missing" as "both" | L04 | equivalent | the next line judges the missing part and refuses with the same `cursor_invalid`; same outcome, not killable |

Totals: 93 distinct mutants (the 2 controls not counted); 90 killed by shipped tests (one of them, R17, only by the host scan), 2 killed by new QA tests (C04, K04), 1 equivalent (L04). No unexplained survivor. Two script errors (O03, O04: pattern occurred twice) were re-run with unique context and killed.

## Hostile and edge coverage (written by QA)

- Types and accounts: every one of 8 rows on every account type (24 + 6 transfer-type attempts), 17 hostile type values, direction (11 values, on 5 types), reason blank forms.
- Counter accounts: 38 (type, subtype, control type) kinds including wrong-type-right-subtype, allowed pairs with a control type, null subtype, the four financial accounts' own ledger accounts, header, inactive, deleted and unknown, for each of the 8 rows (336 outcomes).
- Amounts: 61 values (floats and integers as numbers, arrays, objects, signs, exponents, separators, whitespace, newline, null byte, non-ASCII digits, 5 decimals, 15 digits), 5 zero spellings with a bad date behind, boundaries, a 14-digit parse.
- Order: every stage of AC-13 with all later stages wrong, the state order in nine stages, the reversal's malformed-body order and its state order.
- Journal: debit then credit per row at 3 amounts, totals, purpose, both balances, branch on both lines.
- Overdraft: six money-out rows on fresh accounts (exact balance, +0.0001, allow_negative); money in on a negative account.
- Period: closed, soft-closed (with and without the period key and the adjust key), no period, for all 8 rows.
- Idempotency: replay in 7 spellings x 8 rows, after period close, deactivation of the account, counter account and ledger account, after reversal; 11 single-field conflicts x 8 rows; blank text; transfer id and leg id spaces in both orders and both leg states; replay by another employee, key before look-up.
- Reversal: all 8 rows restore both ledger balances exactly; replay, other date and reason; money-in reversal to the last unit; reconciled and cleared; closed and soft-closed periods; before original; replay after the world closed; the contract-reversed entry catch-up.
- Corrupt data: 14 wrong entry shapes (lines missing, extra, numbered wrong, credit first, two debits, two credits, one account twice, both-sided and zero lines on either side) through get, reverse and replay: always an error, never a refusal, nothing written; the list still shows the row. Entry with no movement, both service answers.
- Reads: get equals the post and reversal views; 17 malformed ids; real transfer legs; 22-row keyset walk at 10 page sizes with same-day ties; 12 filter cases; 24 validation cases; permission before everything for 5 caller kinds; reads write and lock nothing and issue one statement on the movement table.
- Secrecy: sentinel description, reference, reason and four bank details through post, replay, conflict, 8 refusals, reversal, get and list; failing movement insert and failing flip (message, string form, trace, chain, logged line, rendered page debug on and off); deadlock and lock-wait retry (2 begins) versus an ordinary failure (1 begin).

## NOT VERIFIED (ENGINE_HOLD)

Written, tagged `[ENGINE]`, skipped or held; none run; none claimed passed:
- AC-32: two simultaneous posts with one id (including the whole-balance loser and the different-type primary-key backstop).
- AC-36: two money-out posts, or a money-out and a transfer out, on one account; the lock order and the absence of a deadlock between posts, reversals and transfers (only statement order was proved).
- AC-38: a deactivation, delete or flag change in flight against a post.
- AC-48: two simultaneous reversals.
- AC-53: the engine plan of the page (the `(financial_account_id, transaction_date)` index).
- AC-69 / wide-number clause: `99999999999999.9999` plus `0.0001` (the stand-in holds decimals as floats; the boundary only parses here).
- The snapshot rule (the second look and the balance see a winner that committed while the account lock was awaited) and the real deadlock-and-retry path (the retry was proved with injected failures carrying the framework's phrases).
- The behaviour of `FOR UPDATE` on the original entry in a reversal (R17): protected by the source scan only.

## Regression risks

- The posting service's own writer leaks bound values on failure (N-1); every posting path shares it.
- The overdraft rule holds among the writers that take the financial account's row lock (D-22, FP-517); manual entries and later sales or expenses on the same ledger account are not serialised.
- `BankTransactionRecord` reads the counter account by line position; any future code that writes a bank-transaction entry in another shape would be refused as corrupt data (14 shapes pinned).

## History

Run 1: PASS (no defect; two mutants killed only by new QA tests; one note).
