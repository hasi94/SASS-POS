# QA Report: T-042 (Cash and bank accounts, transfers, petty cash; FP-263)

Branch `ai/T-042-cash-bank-accounts`, diff `9d836ff` to `54eb772` (HEAD), plus seven new untracked QA test files. No `.env` in the worktree (harness rule), so every DB-backed test carries one `file_get_contents(.env)` PHP warning; Pest reports those as "warnings", which are passes. ENGINE_HOLD applies: no real MySQL or MariaDB was reached; everything ran on the SQLite stand-in.

## Verdict: FAIL (one defect, BUG-1; everything else passes)

BUG-1 breaks AC-73 on an error path: when a database write of `financial_accounts` fails, the framework's `QueryException` message carries the whole statement with its bindings, so the account number, the IBAN and the SWIFT code reach the exception message (and so the application log). The audit rows, refusals, log lines and read paths are clean. Two QA tests prove the leak and are red until it is fixed (the gate's only unexpected failures, see below).

## Acceptance criteria coverage

"Dev" names the developers' files, "QA" my new files (all under `packages/finance/tests/Qa/`): Q-T `QaCashTransferHostileTest`, Q-R `QaCashRegisterHostileTest`, Q-F `QaCashCreateFieldsTest`, Q-P `QaCashPermissionFirstTest`, Q-L `QaCashLockOrderTest`, Q-D `QaCashTransferReadsTest`, Q-S `QaCashSecretOnFailureTest`. Test files of the developers are under `packages/finance/tests/` (`Cash/`, `Features/<Slice>/`, `Schema/`, `Contracts/`) and `modules/host/tests/` (`Feature/QaCashSourceRulesTest`, `QaFinanceSourceRulesTest`, `CashMigrationsTest`, `Engine/CashSchemaEngineTest`). "stand-in PASS" means the criterion's engine clause is NOT VERIFIED (list at the end).

| AC | Test(s) | Result |
|----|---------|--------|
| 1 | `FinancialAccountContractsTest`; deptrac (0 violations, no new exemption) | PASS |
| 2 | `DatabaseFinancialAccountsTest` (usable inside/outside a transaction, byId, lock) | PASS |
| 3 | `DatabaseFinancialAccountsTest`, `LedgerReadsTest` | PASS |
| 4 | `DatabaseFinancialAccountsTest` (container binding) | PASS |
| 5 | `CreateFinancialAccountTest`; Q-F (stored edge values, id, flags) | PASS |
| 6 | `FinancialAccountInputTest`, `CreateFinancialAccountTest`; Q-F (15 code spellings through the handler); Q-R (reserved code in 3 letter cases, after a delete) | PASS |
| 7 | `FinancialAccountInputTest`; Q-F (name 150 chars multibyte, 151, control, UTF-8, notes 500/501) | PASS |
| 8 | `FinancialAccountInputTest`; Q-F (all 5 unsupported types, case variants) | PASS |
| 9 | `CreateFinancialAccountTest`; Q-R (9 wrong type/subtype cases, header, inactive, deleted, unknown, 7 malformed ids) | PASS |
| 10 | `CreateFinancialAccountTest`, `CashTenantSchemaTest`; Q-R (one live holder, replacement after delete) | PASS |
| 11 | `CreateFinancialAccountTest`, `FinancialAccountInputTest`; Q-F (inactive branch accepted and upper-cased, unknown ULID, malformed) | PASS |
| 12 | `FinancialAccountInputTest`, `UpdateFinancialAccountTest`, `CashWidthsTest`; Q-F (every width at max and max+1, blank to null, case, detail on a cash drawer) | PASS |
| 13 | `FinancialAccountInputTest`; Q-F (6 non-boolean forms) | PASS |
| 14 | `CreateFinancialAccountTest`, `FinancialAccountInputTest`; Q-F (18 keys one by one, three named at once) | PASS |
| 15 | `CreateFinancialAccountTest`; Q-F (code beats type beats the rest) | PASS |
| 16 | `CreateFinancialAccountTest`; Q-R (entry source/date/actor/lines, two audit rows, balance exact) | PASS |
| 17 | `CreateFinancialAccountTest`; Q-R (zero spellings, date or offset beside a zero, no entry, one audit row) | PASS |
| 18 | `FinancialAccountInputTest`; Q-R (missing, impossible, date-time date; missing offset) | PASS |
| 19 | `CreateFinancialAccountTest`; Q-R (revenue offset, the mapped account as its own offset) | PASS |
| 20 | `CashMoneyTest`, `FinancialAccountInputTest`; Q-R (19 hostile opening amounts incl. float, int, null, exponent, 15 digits, Arabic-Indic digits) | PASS |
| 21 | `CreateFinancialAccountTest`; Q-R (closed period, no period: field `entry_date`, nothing left behind) | PASS |
| 22 | `CreateFinancialAccountTest`; Q-R (manage key alone refused before any statement; manual-post key alone cannot manage) | PASS |
| 23 | `CreateFinancialAccountTest`, `ReverseJournalEntryTest`; Q-R (opening entry reversed through the journal, end to end) | PASS |
| 24 | `UpdateFinancialAccountTest`, `FinancialAccountInputTest`; Q-F (immutable vs unknown order, empty body, unchanged value writes nothing, not found, bad id) | PASS |
| 25 | `UpdateFinancialAccountTest`; Q-F (balance_negative with the figure) | PASS |
| 26 | `DeactivateFinancialAccountTest`; Q-R (+0.0001, -0.0001, draft only, reversed pair, already_inactive) | PASS |
| 27 | `ReactivateFinancialAccountTest`; Q-R (ledger subtype changed while inactive, already_active) | PASS |
| 28 | `DatabaseFinancialAccountsTest`; Q-R (post in and out refused, reads and rename still work); Q-T (reversal) | PASS |
| 29 | `DeleteFinancialAccountTest`, `BankTransactionRowsTest`; Q-R (contra-only movement, postings, second delete, still readable, off the list) | PASS |
| 30 | `FinancialAccountReferrersTest` (real T-032 handlers) | PASS |
| 31 | `CreateFinancialAccountTest` (seam); `CashSchemaEngineTest` (held) | stand-in PASS, engine NOT VERIFIED |
| 32 | `GetFinancialAccountTest`, `ListFinancialAccountsTest`; Q-R (masking of 5 value shapes in get and list, full for a manager) | PASS |
| 33 | `LedgerReadsTest`, `GetFinancialAccountTest`; Q-T (draft excluded, future-dated and reversed counted) | PASS |
| 34 | `CashTenantSchemaTest` (no balance columns) | PASS |
| 35 | `LedgerReadsTest` (0.1 + 0.2 and 15-digit sums); wide clause in `CashSchemaEngineTest` | small clause PASS, wide clause NOT VERIFIED |
| 36 | `LedgerReadsTest`, `GetFinancialAccountTest` | PASS |
| 37 | `ListFinancialAccountsTest`, `QaFinanceSourceRulesTest`; Q-R (LIKE wildcards as text, 7 bad filters, 7 bad page sizes) | PASS |
| 38 | `LedgerReadsTest` (stand-in plan); engine plan and timing in `CashSchemaEngineTest` | stand-in PASS, engine NOT VERIFIED |
| 39 | `TransferInputTest`, `PostTransferTest`; Q-T (7 bad ids, case folding on replay) | PASS |
| 40 | `TransferInputTest`; Q-T (same account in 4 spellings, no table read, incl. an unknown account) | PASS |
| 41 | `CashMoneyTest`, `TransferInputTest`; Q-T (46 hostile amount values, 5 zero spellings, 4 boundary spellings) | PASS |
| 42 | `TransferInputTest`; Q-T (8 bad dates, nothing read) | PASS |
| 43 | `TransferInputTest`; Q-T (widths, controls, non-strings, blank to null, 100 multibyte) | PASS |
| 44 | `TransferInputTest`; Q-T (unknown keys incl. an int key, no table read) | PASS |
| 45 | `PostTransferTest` (entry and lines compared whole) | PASS |
| 46 | `PostTransferTest`, `BankTransactionRowsTest` (legs compared whole) | PASS |
| 47 | `PostTransferTest`; Q-T (closed, soft-closed, no period; nothing written) | PASS |
| 48 | `PostTransferTest`; Q-T (adjuster vs not, boundary days) | PASS |
| 49 | `PostTransferTest`; Q-T (source and destination each x inactive, deleted, unknown, lower-case; ledger account inactive, deleted, header) | PASS |
| 50 | `PostTransferTest` | PASS |
| 51 | `PostTransferTest`; Q-T (7 spellings of one payload, blank text vs null, after period close, deactivation, deletion) | PASS |
| 52 | `PostTransferTest`; Q-T (12 single differences incl. case of reference, removed reference, swapped accounts, 0.0001) | PASS |
| 53 | `PostTransferTest`; Q-T (original request after a reversal) | PASS |
| 54 | `PostTransferTest` (seams, whole-balance loser); `CashSchemaEngineTest` (held) | stand-in PASS, two-connection race NOT VERIFIED |
| 55 | `PostTransferTest`; Q-T (another employee, 5 non-employee callers) | PASS |
| 56 | `PostTransferTest`; Q-T (drafts, a later posting and a reversed entry in the balance; 60.0000 passes, 60.0001 refused; flag on) | PASS |
| 57 | `PostTransferTest` (statement order); Q-L (ascending in both directions, post and reversal); `CashSchemaEngineTest` (held) | order PASS, concurrency NOT VERIFIED |
| 58 | `DeactivateFinancialAccountTest` (sequential); `CashSchemaEngineTest` (held) | sequential PASS, in-flight case NOT VERIFIED |
| 59 | `ReverseTransferTest`; Q-T (replay with 3 spellings; other date or reason refused) | PASS |
| 60 | `ReverseTransferTest`; Q-T | PASS |
| 61 | `ReverseTransferTest`, `TransferInputTest`; Q-T (10 bad reasons, dates, ids, keys) | PASS |
| 62 | `ReverseTransferTest`; Q-T (closed period; before original) | PASS |
| 63 | `ReverseTransferTest`; Q-T (4 account states) | PASS |
| 64 | `ReverseTransferTest`; Q-T (29.9999 vs 30.0000 refused with both figures, equal passes) | PASS |
| 65 | `ReverseTransferTest`; Q-L (writer leaves a reconciled leg untouched) | PASS |
| 66 | `ReverseTransferTest` (seams); `CashSchemaEngineTest` (held) | seam PASS, race NOT VERIFIED |
| 67 | `GetTransferTest`; Q-D | PASS |
| 68 | `ListTransfersTest`; Q-D (3 pages of 5 transfers, same-day tie, inclusive bounds, either account, 13 bad inputs) | PASS |
| 69 | `CreateFinancialAccountTest`, `PostTransferTest` | PASS |
| 70 | `CashAuthorizationMatrixTest`, `FinanceAuthorizeTest`, every slice test; Q-P (all 11 slices, 4 caller kinds, malformed request: not_permitted, no table read, no transaction) | PASS |
| 71 | `CashAuthorizationMatrixTest`; Q-T (null, not an id, empty, unknown ULID), Q-P | PASS |
| 72 | each slice's test; Q-R (opening: two audit rows) | PASS |
| 73 | `CreateFinancialAccountTest`, `UpdateFinancialAccountTest`, `BankDetailsTest`; Q-R (sentinel scan of 21 operations: every audit column, log, refusal; positive control). Q-S: a failing write | FAIL on a failing write, BUG-1 |
| 74 | `CashAuthorizationMatrixTest` and each slice's refusal cases | PASS |
| 75 | `CashMigrationsTest`, `CashTenantSchemaTest` | PASS |
| 76 | `CashTenantSchemaTest`, `CashWidthsTest`, `CashMigrationsTest`; unique-key mutants MG1 to MG5 all red; engine halves in `CashSchemaEngineTest` | stand-in PASS, engine NOT VERIFIED |
| 77 | `QaCashSourceRulesTest` (with planted controls) | PASS |
| 78 | `QaCashSourceRulesTest`, `QaFinanceSourceRulesTest` | PASS |
| 79 | `CashAuthorizationMatrixTest`, `QaCashSourceRulesTest`; Q-T (same transfer id per tenant, foreign ids not found, replay in the right tenant) | PASS |
| 80 | all 37 codes of the spec's list and its named slices checked present in `FinanceRefusal` (74 cases, backed enum so no duplicate value) | PASS |
| 81 | `git diff 9d836ff HEAD` over existing tests: 12 files edited, 0 assertions removed except the pinned counts and catalogue top (71 to 73, 85 to 87, the table lists), `QaFinanceSourceRulesTest` +31 and `ReverseJournalEntryTest` +42 lines with none removed | PASS |
| 82 | `CashSchemaEngineTest`: 9 `[ENGINE]` cases tagged and skipped "ENGINE_HOLD (G-1)", one "refuses to reach the engine" case runs; none reported passed | PASS (as a held set) |
| 83 | `ReverseJournalEntryTest`; Q-R (a real transfer entry in 2 letter cases, outsider gets not_permitted, 4 unknown/malformed ids, opening reversed through the journal); mutants J1 to J5 | PASS |
| 84 | `ReverseTransferTest` (catch-up, destination may not go negative); mutants R1, R1b, R1c | PASS |
| 85 | `PostTransferTest` (RuntimeException, nothing written); mutant M3b | PASS |

## Test run summary

Gate commands, run from `modules/host` with a throwaway `APP_KEY`, stdin from `/dev/null`, one PHP process at a time, all after my last edit:

| Step | Command | Result |
|------|---------|--------|
| Lint | `composer lint` | `{"tool":"pint","result":"passed"}` |
| Static analysis | `vendor/bin/phpstan clear-result-cache` then `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | `[OK] No errors` (the seven QA files were first fixed to clean) |
| Boundaries | `vendor/bin/deptrac analyse ...` | Violations 0, Skipped 0, Errors 0, Warnings 0, Allowed 2511, Uncovered 1424 |
| Source scans after adding files | `QaFinanceSourceRulesTest`, `QaCashSourceRulesTest`, `QaJournalSourceRulesTest`, `ToolchainGroupCoverageTest` | green; none of my files spawns a child process, so none is registered in `toolchainGroupFiles()` |
| Sweep | `QaVocabularyRenameSweepTest` | the 2 baseline hits only: `.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43` and `frontend/package-lock.json:2371`; none from this task or from my files |
| Full suite | `composer test` | `Tests: 12 failed, 5584 warnings, 1355 passed (44738 assertions)`, 2079.41 s (limit 7800 s, ratio 3.75). The 12 failures: 9 expected env-only child-Pest cases caused by the missing `.env` (HostTestSuiteCollectionTest 1, ModuleMakeAtomicGenerationTest 1, QaGeneratedModuleTestDiscoveryTest 1, QaHostSuiteCollectionProofTest 2, QaModuleConnectionRemovalTest 1, QaRegenerationGuardTest 2, QaTestSuiteIsolationTest 1); `QaVocabularyRenameSweepTest` with exactly the 2 baseline hits (hit list checked, not the count: the developer memory note line 43 and `frontend/package-lock.json:2371`, no third); and the 2 cases of `QaCashSecretOnFailureTest` = BUG-1. Nothing else failed. No `config:cache` timeout occurred. The summary line prints no skipped count; the 9 held engine cases are skipped by their own tag |

QA files, run alone before the gate: QaCashTransferHostile 20 tests, QaCashRegisterHostile 10, QaCashCreateFields 4, QaCashPermissionFirst 2, QaCashLockOrder 3, QaCashTransferReads 1, QaCashSecretOnFailure 2 (both red, BUG-1). 42 tests in all, 40 green.

## Defects

### BUG-1 (major) | AC-73 | failing test: `packages/finance/tests/Qa/QaCashSecretOnFailureTest.php` (both cases)
- Steps: force a database failure on the write of a bank account (the test aborts the statement with a trigger; in production the same happens when a deadlock survives the single retry, a lock wait times out, or the connection drops mid-statement). Run `CreateFinancialAccountHandler` with `account_no`, `iban` and `swift` set, or `UpdateFinancialAccountHandler` changing them.
- Expected: AC-73, "no log line or error message of this task contains" the account number, the IBAN or the SWIFT code.
- Actual: the `Illuminate\Database\QueryException` that escapes the handler has a message of the form `... SQL: insert into "financial_accounts" (...) values (<id>, BANKX, Bank, bank, <ledger id>, ?, ?, ?, SENTACCPROBE777, SENTIBANPROBE888, SENTSWFTPRB, 1, 0, ...)`: Laravel substitutes the bindings into the message. The exception handler writes that message to the application log, so all three identifiers are logged in clear. An update leaks the same way (`update "financial_accounts" set "account_no" = ..., "iban" = ..., "swift" = ...`).
- Suspected location: `packages/finance/src/Cash/FinancialAccountWriter.php` (`insert` and `update`) and the two handlers' transactions. A fix is a catch around those two writes that re-throws a `RuntimeException` carrying only the SQLSTATE and driver code (never the previous exception, whose message holds the bindings), keeping the retry behaviour of `transaction(..., 2)` for the deadlock case. The audit path and every refusal path are already clean.
- Scope note: a normal request never reaches this. Everything else AC-73 asks is proven (sentinel scan across 21 operations; see AC table). If the lead rules the abnormal-failure path out of AC-73's scope, the verdict is PASS and the two tests should be dropped or re-pointed.

## Mutation testing

Mutants were served from a scratch copy by a prepended autoloader (bootstrap in `phpunit.qamut.xml`, deleted after every run); the migration mutants edited the two migration files in place and restored them byte for byte (asserted by the driver). A byte-identical control was run first and again at the end, each printing `served=yes` and green. At the end `git status` shows no production change: only the seven new QA test files (and the developers' own memory notes, which were already modified before I started) differ.

71 distinct production mutants. The "dev" column is the developers' tests of the slice plus my hostile files; "survived dev" is the set that stayed green against the developers' tests alone for the slice named (I did not run those against the whole developer suite).

| Group | Mutants | Killed | Notes |
|-------|---------|--------|-------|
| Overdraft comparison (post `>=`, flag off, wrong account; reversal `>=`, wrong account, gate removed) | M1a, M1b, M1c, R1d, R1e, R1f | 6 of 6 | |
| Replay-before-state order, replayed flag, R-1 winner look-up, no-legs error (AC-85) | M2, M3, M3b, M3c, R4b | 5 of 5 | |
| Payload comparison of a replay (accounts, amount, date, reference, description) | M-actor-in-compare, M-compare-description/-date/-amount/-accounts | 5 of 5 | |
| Same account, zero amount | M15, M16 | 2 of 2 | |
| Already-reversed skip (AC-84) | R1, R1b, R1c | 3 of 3 | |
| Compare-and-set count, reconciled and re-reversal guards in the handler | R2, R3, R4 | 3 of 3 | |
| Compare-and-set predicate in the writer (cancelled guard, reconciled guard, transfer scope) | W1, W2, W3 | 3 of 3 | **W2 survived** the reversal tests: the handler's own reconciled check stands in front of it. Killed by new `QaCashLockOrderTest` (writer called directly) |
| Lock order ascending: ledger accounts and financial accounts, post and reversal; descending | P5a, P5b, P5c, R5a, R5b, R5c | 6 of 6 | **R5a and R5b survived**: the developers' reversal test only moves money from the older account to the newer one, so unsorted equals sorted. Killed by new `QaCashLockOrderTest` (both directions) |
| Source judged first | P6 | 1 of 1 | |
| Journal-reversal guard (removed, inverted, no case fold, bad regex, wrong source) | J1 to J5 | 5 of 5 | |
| Masking (account number, IBAN, short, tail, byte length, get full/never, list full), audit drop of the secrets, update audit values | K1 to K10 | 10 of 10 | |
| Delete (movement check, postings, contra), deactivate (non-zero, skipped) | D1 to D5 | 5 of 5 | |
| Balance (drafts counted, as_of exclusive) | L1, L2 | 2 of 2 | |
| Create (manual-post key, equity offset, ledger kind, code holder, ledger holder) | C1 to C5 | 5 of 5 | C4 and C5 are behaviourally equivalent on their own (the unique index backstop gives the same refusal) and are killed only by the developers' check-order test |
| Permission before the body is read (post, reverse, create, update, get) | PX1 to PX5 | 5 of 5 | **all five survived the developers' authorization matrix**: it calls every slice with a well-formed request. Killed by new `QaCashPermissionFirstTest` (malformed request, caller without the key) |
| Stand-in unique keys (live key ignoring deletion, live key constant, code unique, live key unique, `(transfer_id, type)` unique) | MG1 to MG5 | 5 of 5 | |
| Final re-run on the final QA files (mask IBAN, journal guard, contra, audit unset, replay order, overdraft `>=`, float amount, drafts) | F1 to F8 | 8 of 8 | |

Survivors against the developers' tests: R5a, R5b, W2, PX1 to PX5 (8). All eight are covered by new tests and killed. No survivor remains. No unexplained equivalent mutant.

## Hostile and edge coverage (written by QA)

- Money: 46 hostile amount values (floats and ints as numbers, arrays, objects, null, absent, exponent, hex, thousands comma, signs, five decimals, 15 digits, leading zero, non-ASCII digits, trailing newline, null byte), zero in 5 spellings, minimum 0.0001, the widest value the stand-in float holds exactly. Same for the opening balance (19 values).
- Transfers: same account in 4 spellings before any read; dead account on either side (inactive, deleted, unknown, lower-case) with the field named; ledger account deactivated, deleted or made a header since; closed, soft-closed and absent period with and without the adjustment key; replay in 7 spellings, 12 single-difference conflicts, replay after period close, deactivation and deletion; overdraft boundary (equal, +0.0001, draft entry, future-dated entry, reversed entry, flag on, destination overdrawn); reversal twice, other date, other reason, boundary 29.9999/30.0000, accounts deactivated or deleted, before the original date, closed period, wrong key; non-employee callers; two tenants.
- Register: ledger account matrix; one live holder per ledger account and re-creation after a soft delete; code reserved case-insensitively; every field of create and update through the handler; opening balance (key, closed period, wrong offset, own account as offset); deactivate at non-zero, negative and draft-only balances; delete with a contra-only movement, with postings, twice; masking of 5 value shapes; list filters, LIKE wildcards, page sizes; permission before body for all 11 slices.
- Secrecy: sentinel values with a slash and a quote, scanned in raw and JSON-escaped form across every audit column, every `MessageLogged` line and every refusal message and context, over 21 operations, with a positive control proving each sink can see the sentinel. Clean, except BUG-1.

## NOT VERIFIED (ENGINE_HOLD)

Written, tagged `[ENGINE]`, skipped or held; none run; none claimed passed:
- AC-31: two simultaneous creates for one code or one ledger account (engine unique keys under the real collation, `cash-1` vs `CASH-1`).
- AC-35: the wide-number clause (`99999999999999.9999 + 0.0001`) and any replay comparison above 15 significant digits (the stand-in stores decimals as floats).
- AC-38: the engine plan and timing with 200 000 lines.
- AC-54: the two-connection same-id race, including the whole-balance loser.
- AC-57: two simultaneous transfers out of one account; no deadlock A to B against B to A. My lock-order tests prove statement order only.
- AC-58: a transfer in flight against a deactivation, delete or flag change.
- AC-66: two simultaneous reversals.
- AC-76 engine halves: `CHAR(26)` `ascii_bin`, `DECIMAL(18,4)`, the generated live key and `(transfer_id, type)` uniqueness under the engine; migrating twice as a no-op.
- AC-82 itself, and plan Ruling 9 item 4 (the snapshot rule: the balance read after the row lock sees an earlier committed transfer).
- Deadlock-and-retry (needs two processes; owed with FP-262).

## Regression risks / notes

- SWIFT is shown unmasked to a view-only caller (AC-32 masks only `account_no` and `iban`); the spec is followed, but the same broad read key sees it. Worth an owner decision (D-14 question 9).
- The `q` filter is a contains match on code and name (a LIKE with both ends open). The spec says "matched against" and is silent on prefix or contains; pinned by Q-R.
- Stack traces: with `zend.exception_ignore_args` off (a development ini), a trace prints the first 15 characters of string arguments, so a logged trace can carry the start of an account number. Out of scope for this task's code; stated so the ini is not forgotten on a server.
- A reversal of a transfer's reversal entry through the journal is refused by the posting service itself (`not_reversible`), so the desync D-28 worries about cannot be reached that way; checked with a scratch probe.
- The dev suite has a blind spot in two areas now covered: lock order for a transfer that runs from the newer account to the older one (reversal), and permission-before-body (an `Authorize` placed after validation stays green in the developers' matrix).

## History

Run 1: FAIL (BUG-1, AC-73 on a failing database write).
Run 2: FAIL -> PASS for BUG-1 (targeted runs only, no second full Pest gate; see Round 2).

## Round 2 (BUG-1 fix, commit a3bacf9, diff `628d0b6..HEAD`)

### Verdict: PASS for BUG-1. No new defect. Not a full-gate verdict (see NOT VERIFIED).

The fix: `FinancialAccountWriter::insert()` and `update()` catch the query exception and throw `FinancialAccountWriteFailed` (operation, SQLSTATE, driver code, no SQL, no bindings, no previous); a duplicate key becomes a `UniqueConstraintViolationException` with the statement withheld and empty bindings; a concurrency failure stays recognisable to the framework's detector so the one retry survives.

### Probed (new file `packages/finance/tests/Qa/QaCashSecretOnFailureDeepTest.php`, 5 tests, all green)
- My two round-1 BUG-1 cases (`QaCashSecretOnFailureTest`) pass unchanged.
- For a failing insert and a failing update of bank details, with sentinels longer than 15 characters (a trace prints the first 15 of a string argument) carrying a slash and a quote: message, `__toString()`, `getTraceAsString()`, code, `errorInfo`, every link of the previous chain (none exists), the line the application's exception handler reports to the log (captured through `MessageLogged`, with the exception object expanded), and the handler's rendered JSON page with `app.debug` off and on. All clean.
- A failing write inside a create that carries bank details and an opening balance: the journal write fails (the account row is rolled back, count unchanged) and the audit write fails. Same scan, clean. The audit write of an update that changed bank details failing: clean.
- Retry kept: a trigger raising a deadlock phrase, a lock wait phrase and "database is locked" makes the transaction start twice; an ordinary failure starts it once. All secret-free.
- Duplicate key: the writer raises a `UniqueConstraintViolationException`, `getBindings()` is `[]`, chain and message clean; through the handler, a rival row winning the index after the checks still gives `code_in_use`.
- Not probed: the raw `getTrace()` argument arrays. They hold the request objects (the command body, the row) whenever `zend.exception_ignore_args` is off, which it is on this CLI, as for every exception in the application; the objects are circular and could not be dumped. Laravel's own report and render strip arguments (the log and page scans above are clean). A custom dumper that prints arguments would still show a bank detail.

### Mutants of the fix (served from copies; control green with `served=yes`; `git status` shows no production change)
Each run against the developers' `FinancialAccountWriterFailureTest` alone (dev), against that plus my two files (all), and against my two files alone (qa).

| Mutant | dev | qa only |
|--------|-----|---------|
| X1 catch removed from `insert` | killed (8) | killed (4) |
| X2 catch removed from `update` | killed (2) | killed (2) |
| X3a driver text (with SQL) appended to the message | killed (10) | killed (5) |
| X3b previous exception chained on the unique branch | killed (2) | killed (1) |
| X3c unique branch keeps the SQL and bindings | killed (2) | killed (1) |
| X4a concurrency phrase dropped, so retry is lost | killed (2) | killed (1) |
| X4b SQLSTATE no longer kept as the exception code | killed (5) | **survived** (my tests drive a phrase, not a 40001) |
| X4c SQLSTATE not read at all | killed (1) | **survived** (same) |
| X5 unique branch skipped | killed (4) | killed (1) |
| X6 `update` foreign-column guard (pre-existing, outside the fix) | survived the writer tests | survived |

X4b and X4c are the developers' to kill and they do; my file does not claim them. X6 is not part of the fix and was not run against the whole suite.

### Counts
- Whole `packages/finance/tests`: 589 passed (973 of them DB-backed "warnings", which are passes), 0 failed, 9649 assertions, 230.93 s. The two round-1 red tests are now green.
- Host `QaFinanceSourceRulesTest`, `QaCashSourceRulesTest`, `QaJournalSourceRulesTest`, `ToolchainGroupCoverageTest`: green. `QaVocabularyRenameSweepTest`: the hit list is exactly the 2 baseline hits (`.claude/agent-memory/developer/project_t026_create_owner_verify_activate.md:43`, `frontend/package-lock.json:2371`), nothing else.
- `composer lint`: `{"tool":"pint","result":"passed"}`. PHPStan after `clear-result-cache`: `[OK] No errors`. Deptrac: Violations 0, Skipped 0, Errors 0, Warnings 0, Allowed 2519.

### NOT VERIFIED
- No second full Pest run was made. The BUG-1 fix, and the review fix round it follows, were verified by the targeted runs above only; the nine env-only child-Pest cases and the full-suite count of round 1 (12 failed, of which 2 were BUG-1) were not re-measured. Expected now: 10 failed (the nine and the sweep baseline), unproven.
- Every `[ENGINE]` item of round 1 stays NOT VERIFIED: a real deadlock or lock-wait exception from MySQL or MariaDB was never produced (the failures here are injected on SQLite, with the SQLSTATE and phrase the framework's detector reads, plus the developers' hand-built 40001 and lock-wait exceptions).
