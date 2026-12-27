# Plan: T-043 Bank transactions (deposit, withdrawal, bank charge, interest, adjustment, cash in, cash out)

**Revision 1.** Against spec `docs/specs/T-043-bank-transactions.md` (AC-1 to AC-69) and decisions `docs/decisions/T-043-bank-transactions.md` (D-1 to D-27). Backlog FP-497. Branch `ai/T-043-bank-transactions`, worktree `.claude/worktrees/bank-transactions`, tip `5155506`. Gate directory `modules/host`.

Every fact below was read in this worktree at `5155506`. Nothing was run except `ls`, `grep` and `git log`. T-043 is a sibling of the T-042 transfer slices: it reuses T-042 plan Rulings 7 to 10 and section 9a, and builds in the T-042 review and QA findings (R-1, W-2, BUG-1, the eight surviving mutants) from the first step. Questions for `ba` are in section 0.3; none blocks chunk A, but Q-1 must be ruled before chunk B (it decides whether a migration exists).

---

## 0. Preconditions, findings, rulings

### 0.1 Preconditions

- **P-1: `modules/host/vendor` does not exist in this worktree** (`ls` says so). `dev` must run `cd modules/host && composer install` (full PHP and composer.phar paths, CLAUDE.md) before step A0. No `.env` exists either; T-042's QA measured nine env-only child-Pest failures without it, which are not this task's. Neither blocks the plan; both block running anything.
- **P-2: no migration, no catalogue change.** The catalogue top is **87** (`2026_11_17_004202_create_bank_transactions_table`, expand). Under Ruling 2 (the counter account is read from the entry) this task adds no migration, so the catalogue, `.env.example` and every schema pin stay as they are. If `ba` rules Q-1 the other way, section 0.5 is the fallback (versions 88 and 89).
- **P-3: T-042 is in this branch.** `Cash/`, `PostTransfer`, `ReverseTransfer`, the `ReverseJournalEntry` guard, `FinancialAccountWriteFailed` (BUG-1 fix) and the R-1 and W-2 fixes are present in `packages/finance/src`.

### 0.2 Facts measured against the code (`5155506`)

| # | Fact | Evidence | Effect |
|---|---|---|---|
| 1 | `PostingInput::PURPOSE` is `\A[a-z][a-z0-9_]{0,29}\z`; every T-043 type value is a valid purpose. `JournalSourceType::BankTransaction` exists | `Journal/PostingInput.php:34`, contracts | `source_purpose` = the type value, no contract change |
| 2 | `post()` makes a plain `byKeyUnlocked` read first, then the gate and `postable`; a lost race in its savepoint answers replay or `idempotency_conflict`. The fingerprint covers date, branch, description and lines, not the reference | `DatabasePostingService.php:101-146` | The handler re-judges a service replay on the stored movement (Ruling 5 step 7) |
| 3 | `reverse()` answers an existing reversal key as replay (same date and reason) or `already_reversed` before any gate | `DatabasePostingService.php:148-207` | The AC-47 catch-up path |
| 4 | `journal_lines` has `line_no` with `unique(entry_id, line_no)`; `JournalRows::linesOfEntryUnlocked` returns lines by `line_no` and states lines are immutable; `JournalRows::entryByIdUnlocked` returns status and number | `003302:41,55`, `JournalRows.php:58-73` | The counter account can be read back exactly (Ruling 2) |
| 5 | `BankTransactionWriter` has `insertLegs` and `markTransferReversed`; it is not final; neither statement wraps a failure. `BankTransactionRows` is not final and has only transfer-keyed reads plus `namesAccountSharedLock` | `Cash/BankTransactionWriter.php`, `Cash/BankTransactionRows.php` | Two new writer operations, three new reads |
| 6 | `BankTransactionType` holds `TransferOut`, `TransferIn` and `other()`, an exhaustive `match`. `other()` has no caller in `src` or tests | grep | Adding cases makes that `match` non-exhaustive: PHPStan red and a runtime `UnhandledMatchError`. Gets a `default` arm that throws `LogicException` |
| 7 | `BankTransactionStatus` has `pending`, `cleared`, `reconciled`, `cancelled` (no `bounced`) | `Cash/BankTransactionStatus.php` | The list's status filter is this enum exactly (AC-52) |
| 8 | `FinanceRefusal` has 74 cases; `validation`, `invalid_date`, `not_permitted`, `page_size_invalid`, `cursor_invalid`, `unknown_field`, `invalid_amount`, `amount_not_positive`, `insufficient_balance`, `idempotency_conflict`, `already_reversed`, `reason_required`, `invalid_reason`, `reversal_owned_by_source` and the three `financial_account_*` codes exist. No test pins `cases()` exactly; `FinancialAccountInputTest.php:418-440` checks a named subset, uniqueness and snake case | file, grep | +8 cases (AC-67); that test stays green |
| 9 | `FinancePermissions::KEYS` and `declarations()` hold 14 keys. Pinned exactly in `FinanceAuthorizeTest.php:48-66` (declaration order), `:74-95` (sorted, by provider) and `:117-135` (the cash group) | file | Three list edits (section 8) |
| 10 | `FinanceAuditActions::ALL` is not pinned; `AuditCatalogueTest` pins modules only | grep | +2 actions, no test edit |
| 11 | `CashAuthorizationMatrixTest` reads `FinancePermissions::KEYS` dynamically and iterates its own 11 slices | `:179-279` | Expected green with no edit. The new slices get their own matrix (adjust needs two keys, which that matrix's "exactly the key" shape cannot express) |
| 12 | `QaFinanceSourceRulesTest.php:40-58` slice lists must equal the slice directories; `:70-114` `QA_FINANCE_UNLOCKED_CALLERS` is exact per file and method | file | Rows per slice step |
| 13 | `QaCashSourceRulesTest.php`: `QA_CASH_SLICES` (:50-53); writer anti-vacuity (:450-461) pins `insert, update` for the movements writer; "the only update" (:520-533) pins one update list and `preg_match_all(update) = 1`; Ruling 9 lock-order list (:741-753); snapshot rule (:768-777) requires the first `*Unlocked` in a named method to be `balanceUnlocked` | file | Rows gain in B1, C1, D1 (section 8) |
| 14 | `ReverseJournalEntryHandler::refuseTransferEntry` refuses on `source_type = bank_transaction` alone (every purpose already), message "The entry belongs to a transfer, …". No test pins the message (`grep`) | handler, `ReverseJournalEntryTest.php:143-179` | Message neutralised; one new dataset case over eight purposes (AC-49) |
| 15 | `FinancialAccountWriteFailed` is final, private constructor, message hard-codes `financial_accounts`; `FinancialAccountWriterFailureTest` asserts `toBeInstanceOf(FinancialAccountWriteFailed::class)` | files | A sibling class, not a generalisation (Ruling 9) |
| 16 | `toolchainGroupFiles()` is `modules/host/tests/Helpers.php:57`; spawn tokens `:123` | file | No new test spawns a process; none is registered |
| 17 | `ChartOfAccounts::postable` returns `AccountSnapshot` with `type`, `subtype`, `controlType`; `LedgerAccountCheck::postable($chart, $id, $field)` re-raises the four account refusals with the field | contracts, `Cash/LedgerAccountCheck.php` | Counter account check (AC-14) |
| 18 | `FinanceServiceProvider` needs no change: handlers autowire, every port they use is already bound | provider | No provider edit |

### 0.3 Questions for `ba` (route before coding; the plan builds the recommendation)

- **Q-1 (spec wording, must be ruled before chunk B).** Ruling 2 stores no counter account column: the counter account is read back from the entry's counter line. AC-62 and Assumption 3 allow this, but AC-20 says "recorded so a replay and a read can name it **without re-reading the entry**". **Recommendation:** reword AC-20's last clause to "and the counter ledger account readable for a replay and a read (from the entry's counter line, plan Ruling 2)"; resolve D-9 as "no column, no schema change"; AC-62 and AC-68's column and key clauses then apply as "no schema change". If declined, section 0.5 is built instead.
- **Q-2 (check order).** AC-13 places `amount` at one position. T-042's `TransferInput` checks `amount_not_positive` only after every shape check. **Recommendation:** for T-043, a zero amount is refused at the `amount` step (before `transaction_date`), as AC-13 reads. `TransferInput` is unchanged. Confirm in AC-13.
- **Q-3 (field paths the spec leaves open).** (a) Post: `insufficient_balance` names `amount`; (b) reversal: the account refusals, `insufficient_balance` and `transaction_reconciled` name `bank_transaction_id`, with `context.financial_account_id` where an account is meant (the T-042 section 9a D-7 precedent); (c) `transaction_type_not_allowed` names `type` with `context = {financial_account_type, allowed}`; (d) `counter_account_mismatch` carries `context = {type, subtype, control_type, allowed}`. **Recommendation:** add these to AC-35, AC-44, AC-46 and AC-3.
- **Q-4 (write-failure scope, lesson 4).** The new insert binds `description`, which is free text deliberately kept out of the audit (AC-59), so both new writer statements wrap a failure (Ruling 9). T-042's `insertLegs` also binds a transfer's description and is not wrapped. **Recommendation:** leave `insertLegs` unchanged here (AC-2 keeps transfers unchanged) and add a follow-up row to wrap it.
- **Q-5 (view keys).** One view serves post, reverse and get. To show a transfer leg (AC-51) it also carries `transfer_id` and `contra_financial_account_id`, both null for these seven types. **Recommendation:** confirm AC-21 allows these two extra keys.
- **Q-6 (reverse check order).** The spec gives no order among the reversal's state checks. **Recommendation, built:** outside the transaction: `bank_transaction_not_found`, then `reversal_owned_by_source` (a transfer leg, cancelled or not), then the cancelled replay or `already_reversed`; inside, after every lock: the cancelled re-judgement, then the account refusals, then `transaction_reconciled`, then the overdraft rule, then the posting contract. Add to AC-39.
- **Q-7 (descriptions of reused keys).** `finance.cash.view` reads "…balances and transfers" and `finance.cash.reverse` reads "Reverse a posted transfer". AC-55 says both are reused unchanged. **Recommendation:** leave the text unchanged (no test pins it) and add a one-line follow-up to reword both when roles are seeded.
- **Lesson 7:** after `ba` rules Q-1 to Q-7, the spec and decisions are revised before chunk C (the T-042 W-1 finding).

### 0.4 Rulings

**Ruling 1: placement.** No new package, layer, contract, route, command, job, outbox event, dependency or provider binding.
- `packages/finance/src/Cash/` new: `MovementDirection` (enum `in`, `out`), `BankTransactionInput`, `BankTransactionHead` (id, financial account, type: the part known before the adjust key), `BankTransactionDraft`, `BankTransactionReversalDraft`, `CounterAccountRule`, `BankTransactionRecord`, `BankTransactionView`, `BankTransactionSummary`, `BankTransactionWriteFailed`.
- `packages/finance/src/Cash/` edited: `BankTransactionType` (+7 cases and methods), `BankTransactionRows` (+3 reads), `BankTransactionWriter` (+2 operations).
- `packages/finance/src/Features/` new slices: `PostBankTransaction`, `ReverseBankTransaction` (write), `GetBankTransaction`, `ListBankTransactions` (read), each `{<Slice>, <Slice>Handler[, <Slice>Result]}.php`.
- Edited: `Exceptions/FinanceRefusal.php` (+8), `Registry/FinancePermissions.php` (+2), `Registry/FinanceAuditActions.php` (+2), `Features/ReverseJournalEntry/ReverseJournalEntryHandler.php` (message wording only).

**Ruling 2: the counter account is read from the entry, not stored** (D-9, AC-20, AC-62; chosen against the analyst's recommendation, Q-1).
- Every bank transaction's entry has exactly two lines on two different accounts (AC-17: the counter can never be an asset, the mapped ledger account always is). Money in: line 1 the ledger account, line 2 the counter. Money out: line 1 the counter, line 2 the ledger account. The stored sign says which. So `counter = line 2 when amount > 0, else line 1`.
- `BankTransactionRecord::of(object $movement, list<object> $lines)` derives it. For any of the seven types it requires exactly two lines with `line_no` 1 and 2; anything else is a `RuntimeException` (corrupt data, lesson 2). For a transfer leg it reads no lines and the counter is null.
- **Why:** the replay and Get already read the journal for the entry number (`LedgerReads::numbersUnlocked`, as T-042 does), so this adds one plain statement of the same kind, through the existing `JournalRows::linesOfEntryUnlocked`, and no Cash file names a journal table. In return: no migration, no catalogue change, no contract step, no foreign key, no renumbering at merge, no engine FK clause, and about eight fewer pinned-test edits (section 0.5). Journal lines never change once posted (T-033), so the derived value cannot drift. The list (AC-52) does not show the counter account, so a page never reads lines.
- **Cost, stated:** reconciliation (FP-290) that wants the counter account per movement joins the entry or adds the column later as its own expand step (a backfill from `journal_lines` is exact). Recorded in section 10.

**Ruling 3: types, signs and the account rule** (AC-1 to AC-5, D-2 to D-4).
- `BankTransactionType` gains, in this order: `Deposit`, `Withdrawal`, `BankCharge`, `Interest`, `Adjustment`, `CashIn`, `CashOut`. New methods: `isPostable(): bool` (true for the seven), `direction(): ?MovementDirection` (in for deposit, interest, cash in, transfer in; out for withdrawal, bank charge, cash out, transfer out; null for adjustment), `allowedOn(FinancialAccountType): bool` (bank: deposit, withdrawal, bank charge, interest, adjustment; cash drawer and petty cash: cash in, cash out, adjustment; any other: none), `static allowedFor(FinancialAccountType): list<string>` (for the refusal context). `other()` gains `default => throw new LogicException(...)`. Docblock updated.
- Parsing `type`: not a string, or `tryFrom` null: `invalid_transaction_type`; a transfer type: `transaction_type_not_supported`. Exact, never case-folded or trimmed.
- Stored amount: `Money::format($amount)` for in, `'-'.Money::format($amount)` for out. The request amount is never signed.

**Ruling 4: the counter account rule** (AC-14 to AC-18, D-5, D-6). `CounterAccountRule::assert(BankTransactionType $type, MovementDirection $direction, AccountSnapshot $account, string $field = 'counter_account_id'): void`, pure:
1. `controlType !== ControlType::None`: `counter_account_mismatch` (this catches cash, bank, AR, AP, inventory, GRNI, tax, payroll payable and retained earnings).
2. `type === AccountType::Asset`: `counter_account_mismatch` with a message saying money between two financial accounts is a transfer.
3. The allowed pairs: deposit, withdrawal, cash in, cash out: `equity/capital`, `liability/current_liability`, `liability/long_term_liability`; interest and adjustment in: `revenue/other_income`; bank charge and adjustment out: `expense/operating_expense`, `expense/other_expense`. A null subtype never matches.
Context `{type, subtype, control_type, allowed: [{type, subtype}, …]}`. Called after `LedgerAccountCheck::postable($chart, $counterId, 'counter_account_id')`.

**Ruling 5: `PostBankTransaction`, the fixed order** (AC-13, D-21; replay before every state check).
1. `Authorize::require(actor, finance.cash.transact)`: the first statement, before the body is read (AC-56, AC-58).
2. `BankTransactionInput::head($body)`: unknown keys outside `bank_transaction_id`, `financial_account_id`, `type`, `direction`, `amount`, `transaction_date`, `counter_account_id`, `reference`, `description` give `unknown_field` naming every offending key (`BodyKeys::only`); then `bank_transaction_id` (`Input::id`, else `invalid_bank_transaction_id`), `financial_account_id` (`Input::id`, else `validation`), `type` (Ruling 3).
3. When the type is `adjustment`: `Authorize::require(actor, finance.cash.adjust)`, before any further parsing and before any Finance read (AC-56).
4. `BankTransactionInput::rest($head, $body)`, in order: `direction` (adjustment: exactly `in` or `out`, else `invalid_direction`; any other type: a present key, even null, is `validation` naming `direction`, `array_key_exists`); `amount` (`Money::parse`, else `invalid_amount`; zero is `amount_not_positive` here, Q-2); `transaction_date` (`Input::date`, else `invalid_date`); `counter_account_id` (`Input::id`, else `validation`); `reference` (blank to null, then `Input::text` ≤ 100); `description` (blank to null, then `Input::text` ≤ 500; an adjustment with a null result is `validation` naming `description`, AC-6). Pure: no statement is issued in steps 2 to 4.
5. **Replay look-up, outside the transaction:** `BankTransactionRows::byIdUnlocked(id)`. Found: `answer()` (step 9). Not found: continue.
6. **Peek, outside the transaction:** `FinancialAccountRows::ledgerAccountsUnlocked([fa])` (an unknown account yields an empty map, judged under the lock).
7. `transaction(fn, attempts: 2)`, the `post()` method:
   1. L1: `AccountRows::anySharedLock` on `{peeked ledger account, counter account}`, unique, ascending `strcmp`. Nothing judged.
   2. L2: `FinancialAccountRows::anyForUpdate(fa)`. Nothing judged yet.
   3. **Second look** (lesson 1, generalising the T-042 R-1 fix): `BankTransactionRows::byIdUnlocked(id)`, a **plain** read. It is the first consistent read of the transaction, so its view is built after the L2 lock was granted and sees any same-account winner that committed while this request waited. Found: `answer()`, before any state check (so a lost race is never refused for the balance, the account's state or the type rule).
   4. `FinancialAccountRefusals::usable($row, fa, 'financial_account_id')`; the locked `account_id` must equal the peek, else `LogicException` (as T-042).
   5. `type->allowedOn(row type)`, else `transaction_type_not_allowed` (AC-3).
   6. `LedgerAccountCheck::postable($chart, counter, 'counter_account_id')`, then `CounterAccountRule::assert` (AC-14 to AC-17).
   7. Money out with `allow_negative` false: `LedgerReads::balanceUnlocked(ledger)` (same view as the second look); `amount > balance` gives `insufficient_balance`, field `amount`, `context = {balance, amount}`. Equal passes.
   8. `PostingService::post(new PostingRequest('bank_transaction', id, type->value, date, description, null, lines, actor))`, lines per Ruling 2 with `dimensions` = the account's branch (or `[]`) on both lines (AC-19, D-10). Every `PostingRefused` passes unchanged except `idempotency_conflict`; that, or `replayed = true`, goes to `lostRace()`.
   9. `BankTransactionWriter::insertTransaction(row)`: `id`, `financial_account_id`, `type`, signed `amount`, `transaction_date`, `reference`, `contra_financial_account_id` null, `description`, `status = pending`, `journal_entry_id`, `transfer_id` null, the five reversal columns null, `created_by`, `created_at` and `updated_at` from `RunnerClock`.
   10. `AuditTrail::record('finance', actor, 'bank_transaction_posted', 'bank_transaction', id, null, {financial_account_id, type, amount (signed), transaction_date, counter_account_id, reference, journal_entry_id, journal_entry_number})`. No description (AC-59).
   11. Return `BankTransactionView` built from the computed strings, `replayed = false`.
8. **`lostRace()`**: `BankTransactionRows::byIdForUpdate(id)`. Found: `answer()`. Not found: `RuntimeException('A journal entry exists under the bank transaction key but no movement carries the id.')`, for both the replay and the conflict answer of the service (AC-33, lesson 2; the T-042 review fix shape).
9. **`answer($row)`**: a transfer leg (`transfer_id` not null, or a transfer type) is `idempotency_conflict` at once, no line read (AC-31). Otherwise `BankTransactionRecord::of($row, JournalRows::linesOfEntryUnlocked(entry))`; `matches($draft)` compares financial account, type, the signed amount at four places (`BigDecimal::compareTo`, which also compares the direction), date, counter account, trimmed reference and description; actor and clock excluded. Match: the view with the stored status (`pending` or `cancelled`) and `replayed = true`, numbers from `LedgerReads::numbersUnlocked([entry, reversal entry])`. No match: `idempotency_conflict`, field `bank_transaction_id`, `context.bank_transaction_id`.
10. **Primary-key backstop, outside the transaction** (AC-31, AC-32): `handle()` wraps step 7 in `try … catch (UniqueConstraintViolationException)`. It is reached only when two requests with one id but different types race on different accounts (their journal keys differ by purpose, so both entries are written and the second movement insert collides): the framework rolls the whole transaction back (the loser's entry and number with it; a unique violation is not a concurrency error, so there is no retry), and the handler re-reads `byIdUnlocked(id)`. Found: `answer()` (a conflict). Not found: rethrow. A duplicate-key error is never surfaced for this id.

**Ruling 6: `ReverseBankTransaction`, the fixed order** (AC-39 to AC-48, D-12).
1. `Authorize::require(actor, finance.cash.reverse)`, first.
2. `BankTransactionInput::forReverse($body)`: unknown keys outside `bank_transaction_id`, `reversal_date`, `reason` give `unknown_field`; `bank_transaction_id` (`invalid_bank_transaction_id`); `reversal_date` (`invalid_date`); `reason` (`reason_required`, `invalid_reason`, trimmed; the `TransferInput::reason` shape).
3. Outside the transaction (Q-6 order): `byIdUnlocked(id)`: none is `bank_transaction_not_found`; a transfer leg is `reversal_owned_by_source`, field `bank_transaction_id`, `context.transfer_id` (AC-42); `cancelled` answers the same date and trimmed reason as a replay and anything else as `already_reversed` (never `idempotency_conflict`, AC-41).
4. Peeks, outside: `ledgerAccountsUnlocked([fa])`; `JournalRows::entryByIdUnlocked(entry)` (status and number; a missing entry is a `RuntimeException`); `linesOfEntryUnlocked(entry)` for the counter account through `BankTransactionRecord`. `$alreadyReversed = entry status === reversed` (the T-042 W-2 fix, lesson 3; `reversed` is terminal, so the peek stays true).
5. `transaction(fn, 2)`, the `reverse()` method:
   1. L1: ledger account and counter account shared, ascending.
   2. L2: the financial account `FOR UPDATE`.
   3. L3: `byIdForUpdate(id)`. Now `cancelled` (a lost race): step 3's replay or `already_reversed` (AC-48).
   4. `FinancialAccountRefusals::usable($row, fa, 'bank_transaction_id')` with `context.financial_account_id` (AC-44); peek equality as in Ruling 5.
   5. `reconciled`: `transaction_reconciled` (AC-46). `cleared` passes.
   6. Money in (stored amount > 0), `allow_negative` false and **not** `$alreadyReversed`: `balanceUnlocked(ledger)` (the first plain read of this transaction); `|amount| > balance` gives `insufficient_balance` (AC-45). Money out is never checked.
   7. `PostingService::reverse(new ReversalRequest(entry, reversalDate, reason, actor))`. Its refusals pass unchanged (AC-43, and AC-47's `already_reversed` for a different date or reason). A `replayed = true` answer is the catch-up path and continues.
   8. `BankTransactionWriter::markTransactionReversed(id, reversalEntryId, reversalDate, reason, actor, now)`; the result must be exactly 1, else `RuntimeException`.
   9. One audit row, `bank_transaction_reversed`: the post fields plus `reversal_date`, `reason`, `reversal_entry_id`, `reversal_entry_number` (the original number from the step 4 peek, the reversal number from `PostedEntry`).
   10. Return the view built from the locked row and the known values, `replayed = false`.

**Ruling 7: lock table and lock order.** Every engine claim here is **NOT VERIFIED** (ENGINE_HOLD: nothing connects to MySQL or MariaDB; the SQLite stand-in compiles every lock to nothing, so the stand-in proves statement order only).

| Order | `PostBankTransaction` | `ReverseBankTransaction` | T-042 `PostTransfer` / `ReverseTransfer` (unchanged) |
|---|---|---|---|
| L0, before the transaction (plain) | replay look-up; ledger peek | look-up and replay; ledger peek; entry peek; lines peek | look-up; ledger peek (+ entry peek on reverse) |
| L1 `accounts` S, ascending | ledger account and counter account | ledger account and counter account | both ledger accounts |
| L2 `financial_accounts` X | the one account | the one account | both, ascending |
| L3 `bank_transactions` | (plain second look: first consistent read) | the movement X, by primary key | both legs X (reverse) |
| L4 balance (plain) | money out, flag false | money in, flag false, entry not reversed | source / destination |
| L5 posting contract (period S, accounts S again, [original X], sequence X, inserts) | `post` | `reverse` | `post` / `reverse` |
| L6 | movement insert; audit | movement compare-and-set; audit | leg inserts / compare-and-set; audit |

Reasoning:
1. **Accounts before financial accounts, with the counter account inside L1.** T-032's account handlers lock an account X and then count its referrers under S (`financial_accounts`, `journal_lines`). If the counter account were first locked by `postable` inside the posting contract, this transaction would hold X on the financial account while waiting for S on the counter account held X by an admin. Taking both accounts in L1 makes every Finance path "accounts, then financial accounts" (T-042 Ruling 9 item 1). Ascending order on L1 matches the posting contract's own order and `AccountRows::allForUpdate`'s `orderBy('id')` (re-parent), so a re-parent holding X on every account in id order cannot cycle with it.
2. **Against transfers.** A bank transaction holds at most one financial account X and takes it after only shared account locks; a transfer takes two financial accounts X ascending after only shared account locks. No path takes an account X, so neither can hold something the other waits for at L1. At L2 a bank transaction waits for at most one row, while holding nothing a transfer wants. Beyond L2 both contend only on the journal sequence row X, which the holder takes last and keeps to commit without waiting on any financial account. No cycle.
3. **Against T-042 deactivate, flag change, delete and reactivate.** The first three take the financial account X first and no account lock; reactivate takes the ledger account S then the financial account X. Both orders agree with L1 then L2. A delete's `namesAccountSharedLock` comes after its X on the account, which this post already holds or waits for, so delete and post serialise on L2 (AC-26, AC-38).
4. **The snapshot rule, restated for T-043.** Under repeatable read, InnoDB builds a transaction's read view at its first consistent (plain) read, not at `BEGIN`. The rule is therefore "**no plain read inside the transaction before the last lock of L2/L3 is granted**". In the post the first plain read is the second look; in the reversal it is the balance. Both see every movement and posting that committed before the financial-account lock was granted, which is what makes AC-35, AC-36 and the R-1 case hold. The F1 scan enforces it per method.
5. **Why the second look is plain, not locking.** A `FOR UPDATE` or shared read of a missing primary key takes a gap lock; ULIDs are time-ordered, so concurrent first posts on different accounts would share the supremum gap and deadlock on their inserts. A plain read takes no lock (the T-033 and T-042 precedent).
6. **Races, by case.** Same id, same account: the loser waits at L2, then answers from the second look. Same id, same type, different accounts: the posting contract's savepoint loses on the journal key and answers replay or conflict; `lostRace` reads the movement `FOR UPDATE` (it exists, committed). Same id, different types, different accounts: both entries post (purposes differ), the loser's insert collides on the primary key, the transaction rolls back and Ruling 5 step 10 answers. Two reversals: serialised at L2 and re-judged at L3.
7. **Deadlock freedom is not claimed.** The design aims at no cycle among Finance transactions. A residual engine deadlock is rolled back and absorbed by `attempts: 2`, and the data stays correct.

**Ruling 8: idempotency and id spaces** (AC-27 to AC-33, D-8). Three guards on one id: the movement's primary key, the journal key `(bank_transaction, id, type)`, and the two look-ups. A transfer's key is `(bank_transaction, transfer_id, transfer)` and its legs are found by `transfer_id`; a bank transaction is found by `id`. So a transfer id X and a bank transaction id X coexist (different purpose, different column), and an id that equals a leg's own server-generated row id is found by `byIdUnlocked` as a transfer leg and refused `idempotency_conflict` (AC-31). `PostTransfer`, `ReverseTransfer`, `GetTransfer` and `ListTransfers` never see a T-043 row: it has a null `transfer_id` and is not a `transfer_out`.

**Ruling 9: the writer and failed writes** (AC-60, AC-64, lesson 4). `BankTransactionWriter` gains, after its two existing methods and in this order:
- `insertTransaction(array $row): void`: `LogicException` before writing when `type` is a transfer type or `transfer_id` is not null; then one `insert`, inside `try … catch (QueryException $e) { throw BankTransactionWriteFailed::from($e, 'insert'); }`.
- `markTransactionReversed(string $id, string $reversalEntryId, string $reversalDate, string $reason, string $actorId, string $now): int`: `UPDATE … SET status='cancelled', reversal_entry_id, reversal_date, reversal_reason, reversed_at, reversed_by, updated_at WHERE id = ? AND transfer_id IS NULL AND status <> 'cancelled' AND status <> 'reconciled'`, returning the count, same catch with `'update'`.
- `Cash/BankTransactionWriteFailed`: the `FinancialAccountWriteFailed` shape exactly (operation, SQLSTATE and driver code; no SQL, no bindings, no previous exception; a unique violation comes back as `UniqueConstraintViolationException` with the statement withheld and empty bindings; a concurrency error keeps a detector phrase so the one retry survives), with the table name `bank_transactions`. **Why a sibling and not a shared base:** that class is final with a private constructor and its tests pin its type; changing it edits closed T-042 code for no behaviour gain.
- What the statements bind: the insert binds `description` (free text, not audited, may name a counterparty, D-25) and `reference`; the update binds the reversal reason (audited) and ids. Both are wrapped for one rule. The existing `insertLegs` and `markTransferReversed` are unchanged (Q-4).

**Ruling 10: reads** (AC-51 to AC-54).
- `GetBankTransaction(mixed $bankTransactionId, ?string $actorId)`: `finance.cash.view`; the id (`invalid_bank_transaction_id`); `byIdUnlocked` (none: `bank_transaction_not_found`); a transfer leg is shown with `transfer_id` and contra account and a null counter account, with no line read; any other row through `BankTransactionRecord` and `linesOfEntryUnlocked`; numbers for the entry and the reversal entry in one `numbersUnlocked`. No transaction, no lock, no audit.
- `ListBankTransactions(mixed $financialAccountId, array $filters, mixed $pageSize, mixed $afterTransactionDate, mixed $afterBankTransactionId, ?string $actorId)`: `finance.cash.view`; `financial_account_id` (`Input::id`, else `validation`; `FinancialAccountRows::byIdUnlocked` null is `financial_account_not_found`; a soft-deleted account is still listed, history is readable); filters exactly as `ListTransfersHandler` validates them (`from`, `to` strict dates; `type` any `BankTransactionType` value exactly, else `invalid_transaction_type`; `status` any `BankTransactionStatus` value exactly, else `validation`); page size from `finance.page_size` (default 50) and `finance.max_page_size` (200), else `page_size_invalid`; cursor both parts or neither, else `cursor_invalid`. One statement: `BankTransactionRows::movementsPageUnlocked(fa, filters, size + 1, afterDate, afterId)`, `WHERE financial_account_id = ?`, order `transaction_date DESC, id DESC`. Summary rows: `bank_transaction_id`, `type`, signed `amount` (`Money::stored`), `transaction_date`, `reference`, `status`, `journal_entry_id`, `transfer_id`. No running balance, no total, no line read, no bank detail.

**Ruling 11: permissions, audit, refusals** (AC-55, AC-59, AC-67).
- `FinancePermissions`: `CASH_TRANSACT = 'finance.cash.transact'` and `CASH_ADJUST = 'finance.cash.adjust'`, appended after `CASH_REVERSE` in `KEYS` and `declarations()`, group `cash`, not branch-scoped. Descriptions: "Post a deposit, withdrawal, bank charge, interest, cash in or cash out against a financial account." and "Post an adjustment against a financial account (also needs finance.cash.transact).".
- `FinanceAuditActions::ALL` gains `PostBankTransactionHandler::ACTION` (`bank_transaction_posted`) and `ReverseBankTransactionHandler::ACTION` (`bank_transaction_reversed`) under a T-043 comment.
- `FinanceRefusal` gains, under a `// Bank transactions (T-043 AC-67)` heading, each with a docblock: `InvalidTransactionType`, `TransactionTypeNotSupported`, `TransactionTypeNotAllowed`, `InvalidDirection`, `CounterAccountMismatch`, `InvalidBankTransactionId`, `BankTransactionNotFound`, `TransactionReconciled`. 74 → 82.

**Ruling 12: the journal-reversal guard** (AC-49, AC-50, D-13). `ReverseJournalEntryHandler` keeps its place, its key (`source_type` alone) and its code, field and context. Only the message changes, to one neutral sentence for every purpose: "The entry belongs to a bank document, which is reversed only through that document's own operation." The method name `refuseTransferEntry` may stay (renaming is optional, `refuseBankDocumentEntry`). `PostingService` and its contract are untouched; the guard is proved per purpose by a new dataset case (step D2).

### 0.5 Fallback if `ba` declines Q-1 (a counter account column)

Built **instead of** Ruling 2 only if ruled. Two files, each a new committed migration (committed migrations are never edited):
- v88 `modules/host/database/migrations-tenant/2026_11_30_004301_add_counter_account_id_to_bank_transactions.php`, `@phase expand`: `IdentifierColumn::nullable($table, 'counter_account_id')` and nothing else (no key: an expand step that alters an existing table adds only).
- v89 `…/2026_11_30_004302_add_bank_transaction_counter_account_foreign_key.php`, `@phase contract`: the foreign key onto `accounts` (`RESTRICT`), refusing with a count when an existing row names a missing account (the `003304` precedent).
- Catalogue republished only through `"/e/xampp/php/php.exe" artisan schema:publish --write-fixture`; `modules/host/.env.example` `APP_REQUIRED_SCHEMA_VERSION` = the measured top (89); never hand-edit the JSON.
- Extra pins then (to be re-measured at A0): `IdempotencyKeysSchemaTest.php` top, `JournalMigrationsTest.php` top (`+ 4` from the T-033 contract file), `TenantBaselineBuildsTest.php` FK list `+ bank_transactions.counter_account_id -> accounts.id`, the T-042 `CashTenantSchemaTest` column list (a new column on an existing table), and the contract-only instruments `BranchForeignKeysContractRunTest` and `ShippedTenantTreeTest`, which derive from contract steps and are predicted red. The writer's insert row gains the column; `BankTransactionRecord` reads it instead of the lines. The engine test gains the FK clause.

---

## Approach summary

1. Seven single-account movement types on the existing `bank_transactions` table, code only: `BankTransactionType` gains seven cases with their sign, direction and account rule. No migration (Ruling 2).
2. Four slices in Finance, `PostBankTransaction`, `ReverseBankTransaction`, `GetBankTransaction`, `ListBankTransactions`, each permission-first and in a fixed check order with the replay before every state check.
3. Each post is one movement row and one two-line entry through `PostingService`, in one database transaction, with `source_purpose` = the type; the counter ledger account is caller-named, checked through the chart and a closed type table, and read back from the entry's counter line.
4. The T-042 lock order with the counter account added to the shared account locks; a plain second look after the financial-account lock answers a lost race before any refusal; a primary-key backstop answers the one race the journal key cannot see.
5. One reversal for all seven: `PostingService::reverse` plus one id-keyed compare-and-set; the T-042 catch-up path, overdraft-skip and reconciled refusal built in.
6. The writer stays the table's only writer and gains two operations whose failures carry no bound values.
7. Two permission keys, two audit actions, eight refusal codes; a neutral journal-reversal guard message proved for all eight purposes.
8. Source scans gain rows; one new scan file and one held engine file.

## Alternatives rejected

- **A counter account column** (the analyst's recommendation): one migration pair, a catalogue change and about eight pinned-test edits to store a value the immutable journal already holds exactly (Ruling 2; fallback in 0.5).
- **A locking second look**: gap locks on a missing ULID make concurrent first posts deadlock (Ruling 7 item 5).
- **Purpose-independent journal key** (`source_purpose = 'movement'`): AC-19 fixes the purpose as the type value.
- **Generalising `FinancialAccountWriteFailed`**: final, pinned by type in its tests (Ruling 9).
- **Inserting the movement before posting**: needs a second update of `journal_entry_id`, which AC-64 forbids.
- **Adding the new slices to `CashAuthorizationMatrixTest`**: its "exactly the key" control cannot express adjust needing two keys; a new matrix file instead.
- **A separate reversal slice per type**: D-12.

## Files to change / create

`dev` writes every file; `Qa*` files are `qa`-accountable; section 8 lists every edit to an existing test.

### `packages/finance/src`

| Path | What |
|---|---|
| `Cash/BankTransactionType.php` (edit) | Ruling 3 |
| `Cash/MovementDirection.php` | enum `In = 'in'`, `Out = 'out'` |
| `Cash/BankTransactionInput.php`, `Cash/BankTransactionHead.php`, `Cash/BankTransactionDraft.php`, `Cash/BankTransactionReversalDraft.php` | Ruling 5 steps 2 and 4, Ruling 6 step 2; `id()` for the read slices |
| `Cash/CounterAccountRule.php` | Ruling 4 |
| `Cash/BankTransactionRecord.php` | Ruling 2 derivation; `matches(BankTransactionDraft)`, `reversedAs(BankTransactionReversalDraft)`, `isTransferLeg()`, `isMoneyIn()`, `magnitude(): BigDecimal` |
| `Cash/BankTransactionView.php`, `Cash/BankTransactionSummary.php` | readonly views (Ruling 10, Q-5); no bank detail |
| `Cash/BankTransactionRows.php` (edit) | `byIdUnlocked(string $id): ?object`, `byIdForUpdate(string $id): ?object`, `movementsPageUnlocked(string $financialAccountId, array $filters, int $limit, ?string $afterDate, ?string $afterId): array` |
| `Cash/BankTransactionWriter.php` (edit), `Cash/BankTransactionWriteFailed.php` | Ruling 9 |
| `Features/PostBankTransaction/{PostBankTransaction, PostBankTransactionHandler}.php` | Ruling 5 |
| `Features/ReverseBankTransaction/{ReverseBankTransaction, ReverseBankTransactionHandler}.php` | Ruling 6 |
| `Features/GetBankTransaction/{GetBankTransaction, GetBankTransactionHandler}.php` | Ruling 10 |
| `Features/ListBankTransactions/{ListBankTransactions, ListBankTransactionsHandler, ListBankTransactionsResult}.php` | Ruling 10 |
| `Exceptions/FinanceRefusal.php`, `Registry/FinancePermissions.php`, `Registry/FinanceAuditActions.php` (edit) | Ruling 11 |
| `Features/ReverseJournalEntry/ReverseJournalEntryHandler.php` (edit) | Ruling 12, message only |

### `packages/finance/tests` (all new)

`Cash/BankTransactionInputTest.php`, `Cash/CounterAccountRuleTest.php`, `Cash/BankTransactionTypeTest.php`, `Cash/BankTransactionRecordTest.php`, `Cash/BankTransactionMovementRowsTest.php`, `Cash/BankTransactionWriterFailureTest.php`, `Features/PostBankTransaction/PostBankTransactionTest.php`, `Features/ReverseBankTransaction/ReverseBankTransactionTest.php`, `Features/GetBankTransaction/GetBankTransactionTest.php`, `Features/ListBankTransactions/ListBankTransactionsTest.php`, `Features/BankTransactionAuthorizationMatrixTest.php`. Seed helpers go in a new `Support/BankTransactionSeed.php` (raw movement and entry fixtures for the `reconciled`, `cleared`, corrupt-entry and transfer-leg cases); `CashSeed::clear()` already deletes `bank_transactions` first, so it is reused, not edited. Every basename is unique in the repository (checked: no `*BankTransaction*Test` exists except `BankTransactionRowsTest`).

### `modules/host`

- `tests/Feature/QaBankTransactionSourceRulesTest.php` (new, F1).
- `tests/Engine/BankTransactionEngineTest.php` (new, F2; database `flexipos_t8test_t043_tenant`, created and dropped by exact name through `EngineDatabase`, never a `LIKE` sweep).
- No migration, no catalogue, no `.env.example` change (P-2).

None of the new test files spawns a child process (no token of `toolchainSpawnTokens()`), so **none is added to `toolchainGroupFiles()`** in `modules/host/tests/Helpers.php`. If a later edit adds one, the file is registered there in the same step.

### Documents (step F3, `architect`)

`docs/database.md` (a new "As built (T-043)" block and three sentence edits in the T-042 block) and `docs/architecture.md` §3 Finance row: exact text in section 9.

## Data / API changes

- **Schema:** none (Ruling 2). Catalogue top stays 87.
- **Contracts:** none. `PostingService`, `FinancialAccounts`, `ChartOfAccounts` unchanged (AC-25, AC-50).
- **Permissions:** `finance.cash.transact`, `finance.cash.adjust`.
- **Audit actions:** `bank_transaction_posted`, `bank_transaction_reversed`; subject type `bank_transaction`.
- **Refusals:** +8 (Ruling 11).
- **Config:** none (reuses `finance.page_size`, `finance.max_page_size`).
- **HTTP, console, jobs, outbox, cache:** none (D-18).
- **Dependencies:** none (brick/math is already in Finance).

## Implementation steps

Working rules (T-042): red-first by fixture or omission, never by stubbing a guard open; each mutation run once, reverted byte for byte, recorded with red-then-green counts in `dev`'s hand-back; inside a chunk `dev` runs only the targeted files plus lint, stan and deptrac; the lead schedules the one full `composer check` (F4). **Anything red that section 8 does not predict: stop and report to `architect`.**

Commands, from `modules/host` (Git Bash):
- Targeted: `"/e/xampp/php/php.exe" artisan config:clear && "/e/xampp/php/php.exe" vendor/bin/pest <path> [<path> ...]`
- Lint, stan, deptrac: `"/e/xampp/php/php.exe" "/c/ProgramData/ComposerSetup/bin/composer.phar" lint` (then `stan`, `deptrac`)

Paths under `packages/` are relative to `modules/host` as `../../packages/...`; `F=../../packages/finance/tests` below.

### Chunk A: the pure core (ends green; about 3 h)

- [x] **Step A0: baseline** (`dev`, read-only after P-1's install). `git log -1` is `5155506` or a descendant with no change under `packages/finance/src` or `modules/host/database`. Catalogue top 87. Re-grep `finance.cash.reverse`, `QA_CASH_SLICES`, `QA_FINANCE_WRITE_SLICES` and `BankTransactionType::` across `modules/host/tests` and `packages/*/tests`; any pin not in section 8 is added to it (via `architect`) before A1.
- [x] **Step A1: refusals, type enum, direction, counter rule.** *(AC-1 to AC-5, AC-15 to AC-17, AC-67.)*
  1. `FinanceRefusal` +8; `MovementDirection`; `BankTransactionType` (Ruling 3, `other()` default arm); `CounterAccountRule`.
  2. `$F/Cash/BankTransactionTypeTest.php`: exact case list in order (nine values); `isPostable` true for exactly seven; `direction()` per case; `allowedOn` for every `FinancialAccountType` (the five unsupported types allow nothing); `other()` on a T-043 type throws `LogicException`; `TransferOut->other()` unchanged.
  3. `$F/Cash/CounterAccountRuleTest.php` (pure, hand-built `AccountSnapshot`s): every allowed pair accepted for each of the eight type and direction rows; every other `(type, subtype)` refused, including a null subtype; every non-`none` control type refused even on an allowed pair (AC-16); every asset subtype refused with the transfer message (AC-17); context shape.
  4. AC-67 case in `BankTransactionTypeTest`: the eight new strings exist, each with a docblock, values unique, snake case.
  - **M1:** allow `asset/cash` for deposit, so the AC-17 row goes red. **M2:** drop the control-type check, so an AR control account on an allowed pair goes red.
  - Targeted: `$F/Cash/BankTransactionTypeTest.php $F/Cash/CounterAccountRuleTest.php $F/Cash/FinancialAccountInputTest.php $F/Cash/TransferInputTest.php`; then lint, stan, deptrac.
- [x] **Step A2: input.** *(AC-2, AC-5 to AC-13 shape halves, AC-39 shape.)* `BankTransactionInput::head`, `rest`, `forReverse`, `id`; the drafts. `$F/Cash/BankTransactionInputTest.php` (pure datasets):
  - AC-2 (`Deposit`, `DEPOSIT`, `deposit `, `cheque`, null, 5, absent give `invalid_transaction_type`; `transfer_in`, `transfer_out` give `transaction_type_not_supported`; `bounced` is `invalid_transaction_type`);
  - AC-5 (adjustment: absent, null, `IN`, `in `, `both` give `invalid_direction`; deposit with `direction` present, null included, gives `validation` naming `direction`);
  - AC-6 (adjustment: absent, null, `"   "` description give `validation` naming `description`; a deposit without one passes);
  - AC-7, AC-8 (bad ids, lower case folded; `invalid_bank_transaction_id` versus `validation`);
  - AC-9 (every listed amount string, `"5\0"`, `'٣'`, a trailing newline: `invalid_amount`; `0`, `0.0`, `0.0000`: `amount_not_positive`; `"12.5"` gives `12.5000`);
  - AC-10, AC-11 (dates; reference 100 and 101 multi-byte characters; description 500 and 501; control characters; blank to null);
  - AC-12 (each listed foreign key named together in one `unknown_field`);
  - AC-13 order: one row per adjacent pair of the order (for example a bad `bank_transaction_id` and a bad amount gives `invalid_bank_transaction_id`; a bad direction and a bad amount gives `invalid_direction`; a zero amount and a bad date gives `amount_not_positive`, Q-2);
  - AC-39 (`forReverse`: unknown key, date, `reason_required`, `invalid_reason`, trimmed).
  - **M3:** `\A…\z` replaced by `^…$` in the id pattern, so the trailing-newline row goes red. **M4:** ignore a present `direction` on a deposit, so that row goes red.
  - Targeted: `$F/Cash/BankTransactionInputTest.php $F/Cash/CashMoneyTest.php $F/Support/FinanceInputTest.php`; then lint, stan, deptrac. **Chunk A ends.**

### Chunk B: rows, writer, record, keys (ends green; about 3 h; Q-1 ruled first)

- [x] **Step B1: rows, writer, failure class, record.** *(AC-20 storage half, AC-60 write half, AC-64.)*
  1. `BankTransactionRows` +3 reads (`byIdForUpdate` chains `lockForUpdate()`; `movementsPageUnlocked` as Ruling 10).
  2. `BankTransactionWriter` +2 operations (Ruling 9), docblock "four operations"; `BankTransactionWriteFailed`.
  3. `BankTransactionRecord` (Ruling 2).
  4. `$F/Cash/BankTransactionMovementRowsTest.php` (stand-in through `AccessTenantFixture`): `byIdUnlocked` and `byIdForUpdate` find a T-043 row and a transfer leg by id; `movementsPageUnlocked` returns one account's rows only, transfer legs included, newest first by date then id, cursor exclusive, each filter; `EXPLAIN QUERY PLAN` names the `(financial_account_id, transaction_date)` index with no full scan of `bank_transactions` (stand-in only; engine plan `[ENGINE]`); the writer directly: `insertTransaction` refuses a transfer type or a set `transfer_id` with `LogicException` and zero statements; `markTransactionReversed` changes 1 for `pending` and `cleared`, 0 for `cancelled`, `reconciled` and **a transfer leg's id** (the `transfer_id IS NULL` guard; written directly against the writer because a handler's own checks stand in front of it, the T-042 W2 survivor lesson); every other column byte-identical after the flip.
  5. `$F/Cash/BankTransactionWriterFailureTest.php` (the `FinancialAccountWriterFailureTest` shape, a trigger aborting the statement): a sentinel description over 15 characters with a slash and a quote never appears in the message, `__toString()`, trace string, `errorInfo` or a previous exception, for the insert and the update; a duplicate id gives `UniqueConstraintViolationException` with `getBindings() === []`; a deadlock, lock-wait and "database is locked" phrase keep the retry (the transaction starts twice), an ordinary failure starts it once.
  6. `$F/Cash/BankTransactionRecordTest.php` (pure): money in takes line 2, money out line 1; one line, three lines, line numbers 1 and 3, or a missing entry give `RuntimeException`; a transfer leg reads no lines; `matches` per compared field (each single difference false; `"12.5"`/`"12.5000"` and `"x"`/`" x "` true; actor and timestamps ignored); `reversedAs`.
  7. Section 8 rows 5 and 6 (`QaCashSourceRulesTest` anti-vacuity and update lists).
  - **M5:** drop `whereNull('transfer_id')` from the flip, so the transfer-leg row goes red. **M6:** chain the previous exception in `BankTransactionWriteFailed`, so the sentinel row goes red. **M7:** counter from line 1 always, so the money-in row goes red.
  - Targeted: `$F/Cash/BankTransactionMovementRowsTest.php $F/Cash/BankTransactionWriterFailureTest.php $F/Cash/BankTransactionRecordTest.php $F/Cash/BankTransactionRowsTest.php $F/Qa/QaCashLockOrderTest.php tests/Feature/QaCashSourceRulesTest.php tests/Feature/QaFinanceSourceRulesTest.php`.
- [x] **Step B2: permission keys.** *(AC-55.)* `FinancePermissions` +2; section 8 rows 1 to 3.
  - Targeted: `$F/Support/FinanceAuthorizeTest.php $F/Features/CashAuthorizationMatrixTest.php $F/Features/FinanceAuthorizationMatrixTest.php $F/Features/JournalAuthorizationMatrixTest.php $F/Periods/DatabasePeriodGateTest.php ../../packages/access/tests/Support/AuditCatalogueTest.php tests/Feature/QaAccessHttpSurfaceTest.php`; then lint, stan, deptrac. **Chunk B ends.**

### Chunk C: posting (ends green; about 4 h)

- [x] **Step C1: `PostBankTransaction`.** *(AC-3, AC-4, AC-13 to AC-37 except `[ENGINE]`, AC-56, AC-58 to AC-61.)* Slice; `FinanceAuditActions` + `bank_transaction_posted`; section 8 rows 7, 8, 11, 12 (post rows). `$F/Features/PostBankTransaction/PostBankTransactionTest.php`:
  - AC-19, AC-20, AC-21: for each of the seven types (adjustment in and out), the entry (`source_type`, `source_id`, `source_purpose`, date, null branch, description, `posted_by`, `is_auto` false, totals) and its two lines compared whole, branch dimension on both lines for a branch account and none for a company-wide one; the movement row compared whole (signed four decimals, `pending`, nulls); the view's keys exactly (Q-5) and no key containing `bank`, `account_no`, `iban` or `swift`.
  - AC-3 every type against every supported account type; AC-14 each chart refusal with field `counter_account_id`; AC-15 to AC-18 one accepted and one refused counter per row through the handler (the pure table is A1's); a system account and an account with postings accepted.
  - AC-22, AC-23: each gate refusal ({open, soft_closed, closed} × {plain, `post_adjustment`}, no period) unchanged with the service's field path; an inactive ledger account refused by the service unchanged; a forced failure on the movement insert (a writer subclass) and on the audit write (a throwing `AuditTrail` binding) leave no entry, no movement and `next_number` unchanged.
  - AC-24 unknown, deleted and inactive financial account.
  - AC-25: `FinancialAccounts::balance` after `0.1` + `0.2` deposits is `0.3000`; a withdrawal lowers it; a future-dated one counts in the all-dates figure.
  - AC-26: after a T-043 post, deleting the account gives `has_movements`; `ListTransfers` and `GetTransfer` do not show it.
  - AC-27 to AC-30: replay after the period closed, after a deactivation, after the balance fell, after a reversal (`cancelled`, `replayed = true`); one-field-different conflicts (account, type, adjustment direction, amount, date, counter, reference, description); equal content under two ids gives two entries; a replay issues no statement inside a transaction (listener: no `BEGIN`) and writes no audit row.
  - AC-31: an id equal to a transfer leg's row id gives `idempotency_conflict`; a transfer id X and a bank transaction id X both post.
  - AC-32 stand-in seams (a `BankTransactionRows` subclass whose `byIdUnlocked` returns null on its first N calls while the winner's row exists, committed beforehand): N = 1, same account, whole-balance money out with `allow_negative` false: the second look answers the replay (lesson 1) and, with a different payload, the conflict; N = 2: the service replays and `lostRace` answers; N = 2 with the winner of a **different type** on a **different account**: the insert collides, the transaction rolls back, the backstop answers `idempotency_conflict`, one entry exists, `next_number` unchanged, no `QueryException`.
  - AC-33: a raw entry under `(bank_transaction, id, deposit)` with no movement: posting that id gives `RuntimeException`, not a `FinanceRefused`, and writes nothing; both for the same payload (service replay) and a different one (service conflict).
  - AC-35: equal amount leaves `0.0000`; `0.0001` over gives `insufficient_balance` with both strings; `allow_negative` true goes negative; money in never reads the balance (listener); a bank charge is checked like a withdrawal.
  - AC-56, AC-58 (lesson 5): without `transact`, a **malformed** body (unknown keys, bad id, float amount) gives `not_permitted` and **zero** statements; with `transact` alone, an adjustment with a malformed direction gives `not_permitted` (the adjust key is checked before `direction`) and zero Finance statements; `adjust` alone gives `not_permitted`; a null, non-ULID or soft-deleted actor gives `not_permitted`.
  - AC-59, AC-61: exactly two audit rows (`journal_entry_posted`, `bank_transaction_posted`) with the exact `after`; none for a refusal or a replay; AC-60: a sentinel description never appears in any audit column, `MessageLogged` line or refusal message or context.
  - **Construction of Ruling 7 on the stand-in** (listener plus `TransactionBeginning`), **in both id orders** (counter id below and above the ledger account id, lesson 6): before `BEGIN`, the `bank_transactions` look-up then the `financial_accounts` peek; after `BEGIN`, the `accounts` reads ascending, then `financial_accounts`, then the plain `bank_transactions` read, then (money out) the `journal_lines` aggregate, then the posting contract; no statement precedes the `accounts` reads.
  - **M8:** second look moved after the account judgement, so the deactivated-account race row goes red. **M9:** counter account locked after the financial account, so the order row goes red. **M10:** L1 unsorted, so the counter-below-ledger row goes red. **M11:** `>=` in the overdraft compare, so the equal-amount row goes red. **M12:** remove the backstop catch, so the different-type seam row goes red. **M13:** `lostRace` answers a replay when the movement is missing, so AC-33 goes red. **M14:** sign of `bank_charge` flipped, so the stored-amount row goes red. **M15:** adjust key checked after `rest()`, so the malformed-direction row goes red.
  - Targeted: `$F/Features/PostBankTransaction/PostBankTransactionTest.php $F/Features/PostTransfer/PostTransferTest.php $F/Features/DeleteFinancialAccount/DeleteFinancialAccountTest.php $F/Journal/PostingServiceIdempotencyTest.php tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/QaCashSourceRulesTest.php tests/Feature/QaJournalSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`; then lint, stan, deptrac. **Chunk C ends.**

### Chunk D: reversal and the journal guard (ends green; about 3 h)

- [x] **Step D1: `ReverseBankTransaction`.** *(AC-39 to AC-48 except `[ENGINE]`, AC-57, AC-59.)* Slice; action `bank_transaction_reversed`; section 8 rows 7, 8, 11, 12, 13 (reverse rows). `$F/Features/ReverseBankTransaction/ReverseBankTransactionTest.php`:
  - AC-40 for each of the seven types: one reversal entry with sides swapped; the original `reversed`; the movement `cancelled` with the reversal record and every other column unchanged; no new movement; the balance restored; exactly one `bank_transaction_reversed` audit row with the exact `after`.
  - AC-41: unknown id; identical request replays (`replayed = true`, no statement inside a transaction); a different date or reason gives `already_reversed`; never `idempotency_conflict`.
  - AC-42: both legs of a transfer give `reversal_owned_by_source` with `context.transfer_id`, nothing written, the transfer still `posted`.
  - AC-43: closed, soft-closed without and with `post_adjustment`, no period, `reversal_before_original`: unchanged, the movement still `pending`.
  - AC-44: account inactive, deleted (raw), unknown (raw); a counter account deactivated since gives the account refusal unchanged.
  - AC-45: a deposit spent down by a withdrawal, then its reversal gives `insufficient_balance`; the reversal of a withdrawal on an empty account succeeds; `allow_negative` true allows it.
  - AC-46: a raw `reconciled` movement gives `transaction_reconciled`; a raw `cleared` one is reversed.
  - AC-47 (lesson 3): the entry reversed first through the published contract with the same date and reason, the account `allow_negative` **false** and its balance below the amount: the movement catches up, one audit row, no second reversal entry, no balance read (listener); with a different reason: `already_reversed` from the service, unchanged.
  - AC-48 seam: a `BankTransactionRows` subclass whose `byIdForUpdate` returns the row as `cancelled` (flipped between look-up and lock) gives the replay or `already_reversed`; a writer subclass returning 0 gives `RuntimeException` and rolls back the reversal entry.
  - AC-57 (lesson 5): without `finance.cash.reverse`, a malformed body gives `not_permitted` and zero statements; an adjustment's reversal needs only `reverse`.
  - Construction in **both directions** (lesson 6): before `BEGIN` the look-up and the peeks; after it `accounts` ascending (counter below and above the ledger account), `financial_accounts`, the movement, then the balance (money in only), then the contract.
  - **M16:** drop the already-reversed gate, so the AC-47 row goes red. **M17:** check the overdraft on money out too, so the empty-account withdrawal row goes red. **M18:** drop `status <> 'reconciled'` from the writer **and** the handler check, so the reconciled row goes red. **M19:** drop the `!== 1` check, so the seam row goes red. **M20:** descending L1, so one direction row goes red.
  - Targeted: `$F/Features/ReverseBankTransaction/ReverseBankTransactionTest.php $F/Features/ReverseTransfer/ReverseTransferTest.php $F/Journal/PostingServiceReverseTest.php tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/QaCashSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D2: the journal-reversal guard per purpose.** *(AC-49, AC-50.)* Ruling 12 message. `ReverseJournalEntryTest.php` gains one case with a dataset of the eight purposes (section 8 row 10): each refused `reversal_owned_by_source`, field `entry_id`, context `{source_type, source_id}`, nothing written, no transaction, the message containing no `transfer` for the seven non-transfer purposes; a caller holding only `finance.journal.view` gets `not_permitted` and no `journal_entries` statement. `PostingService.php` contract file byte-identical (a hash assertion is not needed; `git diff --stat` in the hand-back).
  - **M21:** guard on `source_purpose = transfer` only, so seven rows go red.
  - Targeted: `$F/Features/ReverseJournalEntry/ReverseJournalEntryTest.php $F/Features/JournalAuthorizationMatrixTest.php $F/Features/ReverseTransfer/ReverseTransferTest.php`; then lint, stan, deptrac. **Chunk D ends.**

### Chunk E: reads, matrix, tenancy (ends green; about 3 h)

- [x] **Step E1: `GetBankTransaction`, `ListBankTransactions`.** *(AC-51 to AC-54.)* Read slices; section 8 rows 7, 8, 11, 12. `GetBankTransactionTest.php`: every field for a posted and a reversed transaction (reversal entry number included), a transfer leg (transfer id, contra, null counter, no `journal_lines` statement), unknown and malformed ids, no transaction, no lock, no audit. `ListBankTransactionsTest.php`: legs and T-043 rows in one list, each signed; order `transaction_date DESC, id DESC`; inclusive `from`/`to`; `type` (all nine values, `Deposit` refused); `status` (four values, `bounced` and `Pending` refused `validation`); cancelled rows included; page sizes 0, 201, `"50"` refused, default 50; keyset over five rows at size 2; a partial cursor `cursor_invalid`; an unknown account `financial_account_not_found`; a soft-deleted account listed; **one** `bank_transactions` statement per page and no `journal_lines` statement (listener).
  - **M22:** ascending order, so the order row goes red.
  - Targeted: both files, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/QaCashSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step E2: matrix and tenancy.** *(AC-55 to AC-58, AC-61, AC-66.)* `$F/Features/BankTransactionAuthorizationMatrixTest.php` (the `CashAuthorizationMatrixTest` shape, four slices plus "post an adjustment" as a fifth row needing `transact` + `adjust`): no key, every other key, null actor, deleted holder: `not_permitted`, no cash, ledger, account or period statement, no `BEGIN`; the holder of exactly the needed keys gets past; no key grants another; no cash key grants a `finance.journal.*` or `finance.periods.*` key and the reverse. Two tenants (`AccessTenantFixture` twice): post, reverse and read in one leave the other's accounts, movements, journal, sequence and balances unchanged.
  - **M23:** `Authorize` after `transaction(` in the reverse handler, so the matrix goes red.
  - Targeted: that file, `$F/Features/CashAuthorizationMatrixTest.php`; then lint, stan, deptrac. **Chunk E ends.**

### Chunk F: scans, engine, documents, close-out (about 3 h)

- [x] **Step F1: `QaBankTransactionSourceRulesTest` (host, new).** *(AC-64, AC-65, AC-66 static, Ruling 7 construction.)* Code only (`SourceRules::codeOnly`), its own helpers prefixed `qaBtx` (it calls nothing from another `Qa*SourceRulesTest`). **It names what it scans:** `packages/finance/src/Cash`, the four T-043 slice directories, and `packages/finance/src/Features/ReverseJournalEntry`; rule (c) below scans `packages/*/src`, `modules/*/src`, `modules/host/app` and `modules/host/database`. Every rule has a planted-file control in a fresh temporary directory, deleted after:
  - (a) The four handlers and the new Cash classes never name `journal_entries`, `journal_lines` or `number_sequences` and never write a table (`->insert(`, `->update(`, `->delete(` on a builder).
  - (b) No `float`, `(float)`, `floatval`, `round(`, `floor(`, `ceil(`, `number_format(` in the new files (string literals blanked; the test name says it is scoped to these tokens).
  - (c) No production file outside `packages/finance/src` names `bank_transactions` (the T-042 rule, re-asserted for the new files' package scope; T-042's own rule stays in `QaCashSourceRulesTest`).
  - (d) Lock construction: in `PostBankTransactionHandler::handle` and `ReverseBankTransactionHandler::handle`, `byIdUnlocked` and `ledgerAccountsUnlocked` (and, for reverse, `entryByIdUnlocked` and `linesOfEntryUnlocked`) appear before `->transaction(`; inside the transaction method `anySharedLock` precedes `anyForUpdate`; **no `*Unlocked(` call precedes the last lock call** (`anyForUpdate(` in `post`, `byIdForUpdate(` in `reverse`) — the T-043 snapshot rule (Ruling 7 item 4).
  - (e) `BankTransactionWriteFailed` takes no previous exception (`parent::__construct` with one argument) and no `getMessage()` of the failure reaches its message.
  - (f) The four handlers name no database, schema or tenant (the AC-79 pattern of T-042).
  - Red-first controls: a planted `round(`, a planted plain read before the lock, a planted peek after `->transaction(`, a planted `table('bank_transactions')` under another package.
  - Targeted: that file, `tests/Feature/QaCashSourceRulesTest.php tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/QaJournalSourceRulesTest.php tests/Feature/QaVocabularyRenameSweepTest.php tests/Feature/ToolchainGroupCoverageTest.php`.
- [x] **Step F2: `BankTransactionEngineTest`** (`modules/host/tests/Engine/`). Under ENGINE_HOLD only the "refuses to reach the engine" case runs (the `CashSchemaEngineTest` shape). Every other case is written, tagged `[ENGINE]`, skipped with "ENGINE_HOLD (G-1)" and reported NOT VERIFIED (AC-69): AC-32 (two connections, same id, whole balance; and different types on different accounts: the primary-key backstop); AC-36 (money out against money out, and against a transfer out, one account; session 2 waits at the financial account row, `innodb_lock_wait_timeout = 1`); AC-38 (deactivation and flag change in flight); AC-48 (two reversals); AC-53 (`EXPLAIN` of the page uses `(financial_account_id, transaction_date)`); the snapshot rule (session 1 locks the account; session 2 commits a movement and a posting; session 1's second look and balance see both); the wide-number clause (`99999999999999.9999` plus `0.0001`). The deadlock-and-retry case is not built (two processes; owed with FP-262, as T-042).
  - Targeted: that file (one case runs).
- [x] **Step F3: documents** (`architect`). Apply section 9 verbatim (describe; never quote retired vocabulary), after checking it against the built code; write section 9a "Built as" with every deviation. If Q-1 was declined, section 9 is rewritten for the column before applying.
  - Targeted: `tests/Feature/QaVocabularyRenameSweepTest.php tests/Feature/QaDocumentationAccuracyTest.php`.
- [ ] **Step F4: close-out.** The lead schedules the single full `composer check` from `modules/host`; every `[ENGINE]` clause is reported NOT VERIFIED. *(AC-68, AC-69.)*

## Test strategy

- **Unit (pure):** `BankTransactionTypeTest`, `CounterAccountRuleTest`, `BankTransactionInputTest`, `BankTransactionRecordTest`.
- **Integration (stand-in, `AccessTenantFixture`):** `BankTransactionMovementRowsTest`, `BankTransactionWriterFailureTest`, one file per slice, `BankTransactionAuthorizationMatrixTest`, the `ReverseJournalEntryTest` dataset. Every refusal asserts no movement change, no entry, no audit row and an unchanged `next_number`.
- **Static (host):** `QaBankTransactionSourceRulesTest`, plus the rows added to `QaCashSourceRulesTest` and `QaFinanceSourceRulesTest`; deptrac.
- **Engine:** `BankTransactionEngineTest`, skipped under the hold, NOT VERIFIED.
- **Mutations:** M1 to M23, each in its step. Test cost: pure datasets where possible, one fixture world per file; a chunk that adds more than 10 % to the measured `test` step stops and reports to `lead`.

| ACs | Proved by |
|---|---|
| 1, 2, 4, 5 | A1, A2, C1 |
| 3 | A1 (`allowedOn`), C1 |
| 6 to 13 | A2; 13's in-work half C1 |
| 14 to 18 | A1, C1 |
| 19 to 26 | C1 (25 also through `FinancialAccounts::balance`) |
| 27 to 31 | B1 (`matches`), C1 |
| 32 | C1 seams; `[ENGINE]` F2 |
| 33 | C1 |
| 34 | C1 (replay by another employee; no key before look-up) |
| 35 | C1 |
| 36 | C1 construction, F1 (d); `[ENGINE]` F2 |
| 37 | section 9 text (no code; D-22) |
| 38 | `[ENGINE]` F2 |
| 39 to 47 | A2, D1 |
| 48 | D1 seam; `[ENGINE]` F2 |
| 49, 50 | D2 |
| 51 to 54 | E1; 53's engine plan `[ENGINE]` F2 |
| 55 | B2 |
| 56 to 58 | C1, D1, E2 |
| 59 to 61 | C1, D1, E1 (no audit on reads), B1 (60 write half) |
| 62, 63 | no schema change: the T-042 `CashTenantSchemaTest` column list stays green unedited (no column added), `TenantDecimalPrecisionTest` green |
| 64 | B1, section 8 rows 5 and 6, F1 |
| 65 | F1, `QaCashSourceRulesTest` (with the slice rows) |
| 66 | E2, F1 (f) |
| 67 | A1 |
| 68 | section 8 |
| 69 | F2, F4 |

## Risks & rollback

1. **The snapshot rule is engine behaviour no stand-in shows.** A plain read added inside either transaction before its last lock silently reopens AC-35, AC-36 and the R-1 case. Guarded by the C1 and D1 construction tests and the F1 (d) scan; NOT VERIFIED until G-1.
2. **Counter account from the entry (Ruling 2).** Any future posting path that writes a `bank_transaction` entry with lines in another order would be misread. Only this task's handler writes these purposes, and `BankTransactionRecord` refuses anything but two lines numbered 1 and 2. If FP-290 needs the column, it adds it as its own expand step.
3. **The backstop path posts and discards an entry** on a different-type same-id race across accounts: the number is rolled back with it, so nothing is consumed, but the engine holds the sequence row until rollback. Rare by construction (a client reusing an id for another type).
4. **The overdraft rule covers the writers that lock the financial account only** (D-22, FP-517).
5. **Stand-in divergence:** no locks, DECIMAL as REAL (15 significant digits; the wide-number clause is `[ENGINE]`).
6. **Cross-task edits to DONE code:** `BankTransactionType`, `BankTransactionRows`, `BankTransactionWriter`, the refusal enum, two registries, the guard message, and the test lists of section 8. All additive except the guard's message text (not pinned).
7. **A posting-contract unique violation unrelated to this id** is rethrown by the backstop unchanged and may carry the journal's bound description (T-033's writer, not wrapped). Out of scope; noted for the follow-up of Q-4.

**Rollback:** every file is new except section 8's edits and the five edited source files; there is no migration, so rollback is abandoning the branch.

## 8. Edits to existing files and predicted red (complete at `5155506`)

Every edit adds T-043 rows to an exact list (AC-68). None removes, skips or loosens an assertion. Anything red that is not here: stop and report to `architect`.

| # | File | Pinned today | Goes red because | Edit | Step |
|---|---|---|---|---|---|
| 1 | `packages/finance/tests/Support/FinanceAuthorizeTest.php:48-66` | "exactly the fourteen keys", declaration order | +2 keys | title "sixteen"; append `'finance.cash.transact'`, `'finance.cash.adjust'` after `'finance.cash.reverse'` | B2 |
| 2 | same file `:74-95` | sorted by provider | +2 keys | insert `'finance.cash.adjust'` after `'finance.accounts.view'`; insert `'finance.cash.transact'` between `'finance.cash.reverse'` and `'finance.cash.transfer'` | B2 |
| 3 | same file `:117-135` | "the four cash keys" | +2 cash keys | title "six"; append `FinancePermissions::CASH_TRANSACT`, `FinancePermissions::CASH_ADJUST`, with a T-043 comment | B2 |
| 4 | `packages/finance/src/Registry/{FinancePermissions, FinanceAuditActions}.php`, `Exceptions/FinanceRefusal.php` | 14 keys, 24 actions, 74 codes | — | +2, +2, +8 | A1, B2, C1, D1 |
| 5 | `modules/host/tests/Feature/QaCashSourceRulesTest.php:450-461` (anti-vacuity) | movements writer `insert, update` | two new statements | the movements list becomes `insert, update, insert, update` (writer method order of Ruling 9), with a T-043 comment | B1 |
| 6 | same file `:520-533` ("the only update") | one update list, `preg_match_all = 1` | a second update | title "the two updates … each sets exactly the reversal record"; `toHaveCount(2)`; each list sorted equals the same seven keys; count 2; both `toContain` status guards kept; **add** `->and($code)->toContain("->whereNull('transfer_id')")` | B1 |
| 7 | same file `:50-53` `QA_CASH_SLICES` | eleven slices | (not red; it widens the T-042 float and journal-name rules onto the new slices) | + `'PostBankTransaction'`, `'ReverseBankTransaction'`, `'GetBankTransaction'`, `'ListBankTransactions'`, each in the step that creates it; the tests titled "the eleven slices" keep their titles (a title is not a pin) or say "the cash slices" | C1, D1, E1 |
| 8 | same file `:741-753` (Ruling 9 lock order) | three handlers | (not red; additive coverage) | + `'Features/PostBankTransaction/PostBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked']`, `'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked', 'entryByIdUnlocked']` | C1, D1 |
| 9 | same file `:768-777` (snapshot rule) | two methods | (not red; additive) | + `qaCashSnapshotOffenders('Features/ReverseBankTransaction/ReverseBankTransactionHandler.php', …, ['reverse'])` and its anti-vacuity `toContain('->balanceUnlocked(')`. The post's rule is F1 (d), because its first plain read is the second look, not the balance | D1 |
| 10 | `packages/finance/tests/Features/ReverseJournalEntry/ReverseJournalEntryTest.php` | two T-042 cases | (not red) | + one case with the eight-purpose dataset (D2) | D2 |
| 11 | `modules/host/tests/Feature/QaFinanceSourceRulesTest.php:40-58` | 22 write, 12 read | the scope case fails on an unclassified slice | write + `'PostBankTransaction'` (C1), `'ReverseBankTransaction'` (D1); read + `'GetBankTransaction'`, `'ListBankTransactions'` (E1), under a T-043 comment | C1, D1, E1 |
| 12 | same file `:70-114` `QA_FINANCE_UNLOCKED_CALLERS` | 24 files | each new `*Unlocked` call | each with a one-line reason comment above its row: `'Features/PostBankTransaction/PostBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked', 'linesOfEntryUnlocked', 'numbersUnlocked', 'balanceUnlocked']` (C1); `'Features/ReverseBankTransaction/ReverseBankTransactionHandler.php' => ['byIdUnlocked', 'ledgerAccountsUnlocked', 'entryByIdUnlocked', 'linesOfEntryUnlocked', 'balanceUnlocked', 'numbersUnlocked']` (D1); `'Features/GetBankTransaction/GetBankTransactionHandler.php' => ['byIdUnlocked', 'linesOfEntryUnlocked', 'numbersUnlocked']`, `'Features/ListBankTransactions/ListBankTransactionsHandler.php' => ['byIdUnlocked', 'movementsPageUnlocked']` (E1). If `dev` places a read in a `Cash/` helper instead, the row is keyed on that file | C1, D1, E1 |
| 13 | `packages/finance/src/Cash/BankTransactionType.php` | `other()` exhaustive over two cases | PHPStan `match.unhandled` once cases are added | `default => throw new LogicException(...)` | A1 |
| 14 | `docs/database.md`, `docs/architecture.md` | as built T-042 | — | section 9 | F3 |

**Expected green with no edit** (run in the named steps): `CashAuthorizationMatrixTest`, `FinanceAuthorizationMatrixTest`, `JournalAuthorizationMatrixTest`, `DatabasePeriodGateTest` (all read `KEYS` dynamically); `AuditCatalogueTest` (modules only); `FinancialAccountInputTest` AC-80 (subset); `BankTransactionRowsTest`, `QaCashLockOrderTest`, `QaCashTransferHostileTest`, `PostTransferTest`, `ReverseTransferTest`, `GetTransfer`/`ListTransfers` tests (no T-043 row has a `transfer_id`); `DeleteFinancialAccountTest` (any movement still counts); `CashTenantSchemaTest`, `CashMigrationsTest`, `TenantBaselineBuildsTest`, `IdempotencyKeysSchemaTest`, `JournalMigrationsTest`, `SchemaCataloguePublishTest`, `TenantDecimalPrecisionTest`, `ShippedTenantTreeTest`, `BranchForeignKeysContractRunTest` (no schema change); `VerticalSliceLayoutTest` (each new slice has its mirrored test in the same step); `QaJournalSourceRulesTest` (no new file names a journal table: lines and entries are read through `JournalRows`); `FinanceProviderTest` (no binding change); `ToolchainGroupCoverageTest` (no new spawn).

**Scans the new files must satisfy** (not edited): `QaCashSourceRulesTest` one-writer rule (only `BankTransactionWriter` writes `bank_transactions`), no delete or soft delete, AC-78 b and c over `Cash/` (the new Cash classes are inside it automatically), Ruling 13 (every terminal read in `BankTransactionRows` outside `*Unlocked` locks: `byIdForUpdate`), AC-79; `QaFinanceSourceRulesTest` "no write slice calls a terminal read on a builder", FP-435 (`\z`, never `$/`), the no-route rule; `QaJournalSourceRulesTest` AC-63; `QaVocabularyRenameSweepTest` (no retired token in any new file, this plan or the docs).

## 9. `docs/database.md` and `docs/architecture.md` as-built text (applied at F3, not now)

**9.1 T-042 block, "Columns built and not built", last sentence.** Replace "Only three financial account types are accepted (`cash_drawer`, `petty_cash`, `bank`), and only the two transfer movement types are written; the other documented values wait for their tasks." with:

> Only three financial account types are accepted (`cash_drawer`, `petty_cash`, `bank`). T-042 writes only the two transfer movement types; T-043 has since added seven more (see the T-043 block below), and the other documented values wait for their tasks.

**9.2 T-042 block, "Reversal flips the movements and adds none", fifth sentence.** Replace "That update is the only update to a movement row, nothing deletes one, and each table has one writer; a source scan (`QaCashSourceRulesTest`) enforces all three." with:

> At T-042 that update was the only update to a movement row; T-043 adds a second of the same shape, keyed on one movement's id. Nothing deletes a movement, and each table has one writer; a source scan (`QaCashSourceRulesTest`) enforces all three.

**9.3 T-042 block, lock-order paragraph.** Replace "The rule therefore holds among T-042's own writers." with:

> The rule therefore holds among the writers that take the financial account's row lock: T-042's own and, since T-043, the bank transaction post and reversal.

**9.4 New block, inserted after the T-042 block and before "### 6.11 Expenses":**

> #### As built (T-043)
>
> T-043 adds seven kinds of single-account movement to `bank_transactions`: `deposit`, `withdrawal`, `bank_charge`, `interest` and `adjustment` on a bank account, and `cash_in`, `cash_out` and `adjustment` on a cash drawer or petty cash account. `cash_in` and `cash_out` are not in the design row above; they are an additive deviation, possible without a schema change because `type` is a 30-character string checked by the application. No migration comes with this task: the table, its columns and the schema catalogue are unchanged. Four slices are added in `packages/finance` (post, reverse, get and list; no HTTP route yet), with two permission keys and two audit actions. The transfer types are still written only by the transfer slices; the payment types and the `bounced` status wait for their tasks.
>
> **One movement and one entry.** A bank transaction is one `bank_transactions` row on one financial account and one journal entry, posted through `PostingService` in the same database transaction. Its identity is the `bank_transaction_id` the caller generates: it is the row's `id` and the entry's `source_id`, with `source_type = bank_transaction` and the movement type as `source_purpose`. The row's amount is signed: positive for money in (deposit, interest, cash in, an adjustment in) and negative for money out (withdrawal, bank charge, cash out, an adjustment out). Its `contra_financial_account_id` and `transfer_id` are null, and it is created `pending`. The entry has two lines for the amount: money in debits the financial account's ledger account on line 1 and credits the counter account on line 2; money out debits the counter account on line 1 and credits the ledger account on line 2. Both lines carry the financial account's branch.
>
> **The counter account lives in the entry, not in a column.** The caller names the counter ledger account on every request; there is no default. It must be postable, and its control type must be none. Deposits, withdrawals, cash in and cash out take an equity account of subtype capital or a liability of subtype current or long-term liability; interest and an adjustment in take revenue of subtype other income; a bank charge and an adjustment out take an expense of subtype operating or other expense. An asset is always refused, so a cash or bank account can never be the counter side: money between two financial accounts is a transfer. The counter account is not stored on the movement. It is read back from the entry, as the account on the counter line (line 2 for money in, line 1 for money out), whenever a retry is compared or a movement is read. Journal lines never change once posted, so the value read back cannot drift.
>
> **Retries.** A request repeated with the same id and payload returns the stored movement and writes nothing, even after its period closed, the account was deactivated or the movement was reversed. The same id with a different payload is refused, and so is an id that is already a transfer movement's own row id. A transfer id and a bank transaction id may be equal without colliding, because their journal keys differ by purpose and their movements are found by different columns. Inside the database transaction the movement is looked up again by id as the first plain read after the financial account's row lock, so a request that lost a race to its own retry answers from the winner instead of refusing for the balance. A request that loses the race on the primary key itself is rolled back and answered from the winner's row. A journal entry under a transaction's key with no movement is treated as corrupt data and raises an error.
>
> **Reversal.** All seven kinds are reversed by one operation. The entry is reversed through `PostingService::reverse`, and the movement moves from `pending` or `cleared` to `cancelled` with the reversal record, in one compare-and-set keyed on its id that never touches a transfer movement or a `reconciled` one and must change exactly one row. No new movement is written. Reversing money in takes the money back out, so it is refused when the account may not go negative and its balance is below the amount; reversing money out is never checked. When the entry was already reversed through the posting contract directly, a reversal with the same date and reason only catches the movement up, with no second entry and no balance check. A transfer movement is reversed only through the transfer's own operation. The manual journal reversal refuses every entry whose source is a bank transaction, whatever its purpose; the posting contract itself is not guarded, as its docblock says.
>
> **Writer, locks and the overdraft rule.** `BankTransactionWriter` stays the table's only writer and gains a second insert and a second compare-and-set over the same columns as the first; nothing updates any other column or deletes a movement. When one of its new statements fails, the error carries the operation, the SQLSTATE and the driver code and none of the values, because the description is free text that is never audited. A post takes its locks in this order: the financial account's ledger account and the counter account, shared, in ascending id order; then the financial account, for update. It then reads the movement by id and, for money out from an account that may not go negative, the balance; then the posting contract takes its own locks, and the movement insert and the audit row follow. A reversal takes the same locks and the movement row for update before the balance. This is the transfer order with the counter account added to the first step, so these movements, transfers, deactivation and the flag change serialise on the financial account, and the overdraft rule holds among them. A posting by another path to the same ledger account is still not serialised with them. None of this is verified on a real engine while ENGINE_HOLD is set.
>
> **Permissions and audit.** `finance.cash.transact` posts any of the seven kinds; an adjustment also needs `finance.cash.adjust`, and its description, which states the reason, is required. A reversal needs `finance.cash.reverse` and the reads need `finance.cash.view`. The new keys are not branch-scoped and are seeded into no role. Each post and reversal writes one audit row, `bank_transaction_posted` or `bank_transaction_reversed` (subject type `bank_transaction`), beside the journal's own, and the description is not audited. A financial account's movements are listed newest first, transfers and these movements together, with no running balance and no total: the balance is still read from the ledger.

**9.5 `docs/architecture.md` §3, Finance row.** Insert after the T-042 sentence group, before the row's closing ` |`:

> **As built (T-043):** single-account movements (deposit, withdrawal, bank charge, interest, adjustment, cash in, cash out) on a financial account, each one movement and one entry through `PostingService` against a counter ledger account the caller names and the chart's types bound, corrected only by reversal. No schema change.

## 9a. Built as (2026-11-30, `architect`, against `36d9844`)

Chunks A to F2 are built in `36d9844`; F3 applied section 9 to `docs/database.md` and `docs/architecture.md` (two wording changes against section 9 as written, both to match the code: the "one movement and one entry" paragraph says a company-wide account's lines carry no branch, and the ENGINE_HOLD sentence names `BankTransactionEngineTest`; the first paragraph also says outright that no column was added for the counter account). F4, the single full `composer check`, is still open. Every deviation below was read in the code at `36d9844`; none changes a ruling's behaviour.

1. **Refusal count.** Fact 8 and Ruling 11 said `FinanceRefusal` had 74 cases, going to 82. It had **72**, and now has **80**: the eight new cases are as Ruling 11 names them, under the T-043 heading. No test pins the count; the AC-67 test asserts the eight strings exist, are unique, are snake case and carry a docblock.
2. **List date filters.** Ruling 10 pointed the list's filter validation at `ListTransfersHandler`, which turns a bad `from` or `to` into the generic `validation`. The built list refuses a malformed `from` or `to` with `invalid_date`, field `from` or `to`, as AC-52 states (`ListBankTransactionsTest`, "refuses a bad date filter as invalid_date"). `from` after `to` is still a valid request with an empty page. The transfer list is unchanged.
3. **View key test.** Step C1 said the view has "no key containing `bank`". Every view key list contains `bank_transaction_id`, so the test instead asserts the exact key list and that no key names a bank detail column (`account_no`, `iban`, `swift`, `bank_name`, `branch_name`).
4. **Shared-lock loop inline.** The L1 loop (unique, sorted ascending, `anySharedLock` per id) is written inline in `post()` and in `reverse()`, above the `anyForUpdate` call, not as a shared private helper. The existing lock-order scan compares the first `anySharedLock(` with the first `anyForUpdate(` in textual order across the file, so a helper declared below the calling method would read as the wrong order.
5. **No pretend-compiled handler test.** A handler cannot be compiled under `pretend`: the authorization reads return no row and the call ends in `not_permitted`. Lock mode is shown instead by compiling the row methods directly (`BankTransactionMovementRowsTest`: `byIdUnlocked` without a lock, `byIdForUpdate` with one, the flip's three guards) and by the F1 source scan (rule (d)), with the statement-order construction tests on the stand-in for order.
6. **Write-failure test.** Step B1 item 5 named a trigger aborting the statement. The built `BankTransactionWriterFailureTest` gives the writer a stand-in connection whose query callback throws a constructed driver error (SQLSTATE, driver code, message) in place of running the statement. The deadlock, lock-wait and "database is locked" phrases, a duplicate key and two ordinary failures are each driven through it. Because the reversal reason is also an argument of the writer call, and a trace prints call arguments, the update's sentinel check reads the error without its trace; the insert's is read with it. The M6 mutation (a chained previous exception) was run against this harness, per `dev`'s hand-back; the test asserts `getPrevious()` is null for both operations.
7. **Reversal view from a re-read.** Ruling 6 step 10 said the view is built from the locked row and the known values. The built `reverse()` re-reads the movement with a plain `byIdUnlocked` after the flip and the audit row, and builds the view from that row and the original entry's lines, with both entry numbers already known. This is safe: the row has been held `FOR UPDATE` by this transaction since L3 and was changed by its own update, so a consistent read returns this transaction's own version and no other transaction's; and it comes after every lock and after the balance read, so the balance is still the first plain read of `reverse()` (the `QaCashSourceRulesTest` snapshot rule and F1 (d) both still pass on it). Cost: one extra primary-key read per reversal.
8. **Test-first discipline.** The working rule said red-first by fixture or omission. Every test was written after its code instead, and each guard was proven by mutation (applied once, red, reverted byte for byte, green), per `dev`'s hand-back. `architect` did not re-run the mutations.

Conformance with the rulings, read in the diff `8357512..36d9844`: the post's order is Ruling 5 exactly (transact key, head, adjust key before `rest`, look-up and peek outside, L1 then L2, the plain second look before the account, type, counter and balance checks, then the posting contract, `lostRace` on a service replay or conflict, the primary-key backstop in `handle`). The reversal's order is D-33 exactly (not found, transfer leg, cancelled replay or `already_reversed` outside; L1, L2, L3, the cancelled re-judgement, the account refusals, `transaction_reconciled`, the overdraft rule skipped when the entry was already reversed, then the posting contract). Both L1 lock sets include the counter account. The missing-movement case raises the Ruling 5 step 8 `RuntimeException` for both service answers. The flip carries `transfer_id IS NULL` and both status guards, and the handler requires exactly one changed row.

## 10. Follow-ups for `lead` (not built here)

- Wrap the transfer leg insert's failures like the new statements (Q-4).
- Reword the `finance.cash.view` and `finance.cash.reverse` declaration descriptions (Q-7).
- FP-290: if reconciliation wants the counter account per movement, it adds the column as its own expand step with an exact backfill from `journal_lines` (Ruling 2).
- T-043 engine evidence: every F2 case, with FP-465 and the T-042 engine evidence row (D's FP-xxx).
- `ba`: Q-1 to Q-7, then revise the spec and decisions before chunk C (lesson 7).

## Questions for the human

None. Q-1 to Q-7 are for `ba` (team mode); Q-1 must be ruled before chunk B, and none blocks chunk A.
