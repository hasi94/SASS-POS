# Plan: T-042 Cash and bank accounts, transfers, petty cash

**Revision 1.** Against spec `docs/specs/T-042-cash-bank-accounts.md` (AC-1 to AC-82) and decisions `docs/decisions/T-042-cash-bank-accounts.md` (D-1 to D-27). Backlog FP-263. Branch `ai/T-042-cash-bank-accounts`, worktree `.claude/worktrees/cash-bank`, tip `2d7bb09`. Gate directory `modules/host`.

Every fact below was read in this worktree at `2d7bb09`. Nothing was run. Questions for `ba` are in section 0.3. None blocks chunk A.

---

## 0. Preconditions, verification, findings

### 0.1 Preconditions

- **P-1: T-033 is in this branch.** `9d836ff` (T-033 review fix round, backlog DONE) is an ancestor of `2d7bb09`. `packages/finance/src/Journal/` holds `DatabasePostingService`, `JournalWriter`, `JournalRows`, `Amounts` and the three ports, and `FinanceServiceProvider` binds `PostingService`. No merge is needed before chunk A.
- **P-2: catalogue versions.** The top is **85** (`modules/host/database/catalogue/tenant_schema_versions.json`, last entry `2026_11_16_003304_add_retained_earnings_entry_foreign_key`, phase contract). `modules/host/.env.example:73` is `APP_REQUIRED_SCHEMA_VERSION=85`. T-042 adds **two expand files**, which take **86** (`2026_11_17_004201_create_financial_accounts_table`) and **87** (`2026_11_17_004202_create_bank_transactions_table`). These numbers belong to this branch only. **They renumber at merge** if another task's migrations land on `main` first. T-042's own tests never type a version: they look it up by migration name (`MigrationSet::versionOf`) or derive the top. Only the house literals that already pin a number take the measured value after publishing: `IdempotencyKeysSchemaTest.php:126-128` and `.env.example:73`. `SchemaCataloguePublishTest` requires `.env.example` to equal the catalogue top.
- **P-3: file prefix.** `2026_11_17_0042xx` sorts after every existing tenant file (the last is `2026_11_16_003304`). No rename is needed.
- **P-4: no committed migration is edited, and the catalogue JSON is never written by hand.** It changes only through `"/e/xampp/php/php.exe" artisan schema:publish --write-fixture`. Both T-042 schema files are new `@phase expand` files. They only create tables, with no column change and no `down()`.

### 0.2 Facts measured against the code (`2d7bb09`)

| # | Fact | Evidence | Effect on the plan |
|---|---|---|---|
| 1 | **Assumption 2 confirmed.** `employees` (`2026_10_20_000304`) and `branches` (`2026_10_22_000501`) exist in the tenant tree, both with `deleted_at` | `Schema::create` in both files | Every FK of AC-75 has its target. No owed key |
| 2 | **D-3 confirmed, with no contradiction.** The journal has no balance table. `journal_lines` carries `index(account_id, entry_id)` (T-033 Ruling 10), and `accounts.opening_balance` is built and never written (T-032 D-9). Nothing maintains a balance anywhere | `003302`, `003201` docblock, `docs/database.md` T-032 block | The balance is one aggregate over `journal_lines` joined to `journal_entries` |
| 3 | **Assumption 3 confirmed.** Slices sit in `packages/finance/src/Features/<Slice>/{<Slice>, <Slice>Handler[, <Slice>Result]}.php` and are mirrored by `tests/Features/<Slice>/<Slice>Test.php`. There are 23 slices today | `VerticalSliceLayoutTest` (mirror rule, named and not counted) | Eleven new slices |
| 4 | Assumption 5 confirmed: `FinancePermissions::PERIODS_POST_ADJUSTMENT = 'finance.periods.post_adjustment'` | `src/Registry/FinancePermissions.php` | The posting service applies it; T-042 passes the actor |
| 5 | `PostingService::post(PostingRequest)`, `reverse(ReversalRequest)` return `PostedEntry(id, number, periodId, entryDate, totalDebit, totalCredit, status, replayed)`. Both throw `LogicException` outside a transaction. Neither checks a permission or retries. The docblock rule: call it **after every other lock the caller takes** | `contracts/src/Finance/PostingService.php`, `PostedEntry.php` | Ruling 6 |
| 6 | `PostingRequest(mixed sourceType, sourceId, sourcePurpose, entryDate, description, branchId, lines, ?string actorId)`. `PostingLine(accountId, debit='0', credit='0', memo=null, array dimensions=[])`. `ReversalRequest(entryId, entryDate, reason, actorId)` | contracts | Built directly, never through `fromArray`: the handler has already refused unknown keys |
| 7 | Posting key `unique(source_type, source_id, source_purpose_key)`. `source_id` is optional for `opening`, but when it is supplied the key applies. On a lost race the savepoint catches its own unique violation and answers with a replay (`replayed = true`) or `idempotency_conflict`. The journal fingerprint covers date, branch, description and lines, **not** a reference | `DatabasePostingService.php:101-146` | The opening entry is unique per account (AC-23). A transfer race loser can come back `replayed = true` with a different `reference`. The handler must re-judge (Ruling 7 step 8) |
| 8 | `reverse()` does a plain read of the original, a plain replay check on `(reversal, id, '-')`, `reversal_before_original`, the gate, `postable` on the original's accounts, the original `FOR UPDATE`, then a savepoint and a compare-and-set | `DatabasePostingService.php:148-207` | `ReverseTransfer` calls it once |
| 9 | `ReverseJournalEntryHandler` reverses **any** posted entry with `finance.journal.reverse`, with no look at `source_type` | `Features/ReverseJournalEntry/ReverseJournalEntryHandler.php` | **Q-1**: a transfer's entry can be reversed behind the transfer's back |
| 10 | `ChartOfAccounts::postable(id)` takes a shared lock inside a transaction and refuses `account_not_found`/`not_live`/`inactive`/`not_postable` with `field = null`. `AccountRefused` has named constructors that take `?string $field` (`notFound`, `notLive`, `inactive`, `notPostable`) | `DatabaseChartOfAccounts.php:75-93`, `AccountRefused.php:27-52` | A small mapper re-raises the same reason with `field = account_id` (or `opening_offset_account_id`, `ledger`). No contract change |
| 11 | `AccountRows::anySharedLock(id)` locks one account row shared and judges nothing | `Accounts/AccountRows.php:67` | Used to take the ledger-account locks first, before any refusal is judged (Ruling 9) |
| 12 | **Referrer census.** T-032's `DeleteAccountHandler`, `DeactivateAccountHandler` and `UpdateAccountHandler` lock the account `FOR UPDATE` **and then** call `ReferrerCensus`, which sweeps `getProviders(DeclaresAccountReferrers::class)`. Each `AccountReferrers` implementation must count under `sharedLock()`, and `QaFinanceSourceRulesTest` "AC-57 construction" scans **every** implementation under `packages/*/src` | `ReferrerCensus.php`, `QaFinanceSourceRulesTest.php:563-573` | `FinancialAccountReferrers` counts `financial_accounts` under `sharedLock()`. The account-then-referrer order forces T-042's lock order (Ruling 9) |
| 13 | `AccountUsage::hasPostings(accountId): bool` reads `journal_lines` with `sharedLock() LIMIT 1` | `Journal/Ports/JournalAccountUsage.php` | The `has_postings` check of AC-29 |
| 14 | `BranchDirectory::state(string): BranchState` (`unknown`, `active`, `inactive`; a soft-deleted row counts as unknown), published in `Contracts\Organization` and bound by organization | `contracts/src/Organization/BranchDirectory.php`, `organization/src/Support/DatabaseBranchDirectory.php` | AC-11's liveness check goes through the contract, so Finance never names `branches` |
| 15 | `Authorize::require(?string, string)` is the only method. It refuses `not_permitted` for a null, unknown or soft-deleted employee too | `Support/Authorize.php:33`, `FinanceAuthorizeTest.php:126-140` | Covers AC-70 and AC-71. **Add `Authorize::allows(?string, string): bool`** (additive) for the masking of AC-32 |
| 16 | `Input::code` (T-032 AC-2), `Input::text` (refuses control characters, trims, **refuses blank**), `Input::enum` (exact `tryFrom`), `Input::flag` (strict bool), `Input::date` (strict), `Input::id` (ULID, folded upper). Each refuses `validation`, `invalid_code` or `invalid_date` | `Support/Input.php` | Reused. Optional bank details, reference and description are normalised blank-to-null **before** `Input::text` (the T-033 D-30 shape). `Fields::only` refuses `validation`, not `unknown_field`, so Cash has its own key check |
| 17 | `Journal\Amounts::parse` uses the exact pattern of AC-20 and AC-41 but throws `PostingRefused`. `Amounts::fromStored` reads a string, an int, or a stand-in float through `sprintf('%.4F')`, exact to about 15 significant digits. `Amounts::format` uses `RoundingMode::Unnecessary` | `Journal/Amounts.php` | `Cash/Money` wraps `parse` and re-raises `FinanceRefused(invalid_amount)` |
| 18 | `FinanceRefusal` has 47 cases. Already present: `validation`, `invalid_code`, `invalid_date`, `not_permitted`, `page_size_invalid`, `cursor_invalid`, `code_in_use`, `has_postings`, `in_use`, `already_inactive`, `already_active`, `reason_required`. No test pins `cases()` | `Exceptions/FinanceRefusal.php` | +24 codes (AC-80) |
| 19 | `FinancePermissions::KEYS` is pinned exactly in `FinanceAuthorizeTest.php:51-62` (declaration order) and `:75-86` (sorted, by provider). `FinanceAuditActions::ALL` is not pinned anywhere | grep | Two list edits (section 8) |
| 20 | **AC-63 of T-033**: no Finance file outside `Journal/`, `Features/GetJournalEntry/` and `Features/ListJournalEntries/` may name `journal_entries` or `journal_lines` (`QaJournalSourceRulesTest.php:446-462`). In `Journal/`, `postable` is the only `->accounts->` call, and the journal never names `accounts` (`:521-544`) | file | **The balance and entry-number reads live in `Journal/LedgerReads.php`**. Cash code names only `journal_entry_id`, which the pattern `journal_(?:entries|lines)` does not match. No edit to that scan |
| 21 | `QaFinanceSourceRulesTest`: the slice lists must equal the slice directories (`:40-53`, `:422-446`). No write slice calls a terminal read on a builder (`:450`). Every `->…Unlocked(` call must be on the exact `QA_FINANCE_UNLOCKED_CALLERS` allow-list, every read slice must be on it, and only `AccountRows` and `PeriodRows` are exempt as callers (`:62-89`, `:288-307`, `:514-529`) | file | Each step that adds a slice or an `*Unlocked` call adds its rows in the same step (section 8) |
| 22 | Generated "live holder" markers through the identifier helper are house practice: `IdentifierColumn::nullable($table, 'default_employee_id')->storedAs('CASE WHEN is_default THEN employee_id END')` (`000307:60`) and `open_terminal_key` (`003002:73`). `MigrationTreeDisciplineTest.php:245-246` accepts that form | files | `financial_accounts.live_account_key` |
| 23 | Tests with hard-coded lists that new tables force: `Helpers.php tenantTreeTables()` (:521-610), `MigrationTreeDisciplineTest.php:152` (`71`), `TenantBaselineBuildsTest.php` FK list (:326-410) and `branches` list (:519-540), `TenantDecimalPrecisionTest.php:155-156` map, `QaAccessCloseOutSweepsTest.php:155-157`, `QaAccessSchemaShapeTest.php:236-238` (`$t033`), `IdempotencyKeysSchemaTest.php:126-128` | grep | Section 8 |
| 24 | Contract-only instruments: `BranchForeignKeysContractRunTest` and `ShippedTenantTreeTest` derive from **contract** steps only. `JournalMigrationsTest` applies T-033's files by name onto a copied template | `BranchForeignKeysContractRunTest.php:28-33`, `JournalMigrationsTest.php:139-154` | T-042 adds no contract step: expected green, no edit. **Corrected at F3:** `JournalMigrationsTest` also pins the catalogue top, so it needed an edit (section 8 row 19) |
| 25 | `number_sequences` is not touched (D-23: no transfer number) | — | The `next_number` pins of T-030 and T-033 are unaffected |

### 0.3 Questions for `ba` (non-blocking; the plan builds the recommended option)

- **Q-1 (spec gap, recommend a new criterion).** T-033's `ReverseJournalEntry` will reverse a transfer's entry (`source_type = bank_transaction`). If it does, the ledger is reversed while both movements stay `pending` and the transfer still reads `posted`. A later `ReverseTransfer` then gets `already_reversed` from the posting service (a different reason or date), or a replay (the same ones), so the transfer can stay wrong for good. **Recommendation:** add an AC saying that `ReverseJournalEntry` refuses an entry whose `source_type` is `bank_transaction` with a new `FinanceRefusal::ReversalOwnedBySource = 'reversal_owned_by_source'` (`field = entry_id`, `context = {source_type, source_id}`), before any transaction. The check is a plain peek at the immutable `source_type`, on the allow-list. `opening` entries stay reversible there, as AC-23 requires. The plan builds this as **step E4**. If `ba` declines, E4 is replaced by one sentence in the as-built block and a follow-up row. As a second guard either way, `ReverseTransfer` treats a `replayed = true` from `reverse()` as "already reversed with these exact values" and finishes flipping the movements (Ruling 8 step 9).
- **Q-2 (AC-35 cannot pass on the stand-in).** SQLite stores `DECIMAL(18,4)` as REAL, so `99999999999999.9999` is already rounded on write, before any sum. The spec does not mark AC-35 `[ENGINE]`. **Recommendation:** mark the 15-plus-digit clause `[ENGINE]`. The plan proves `0.1 + 0.2 = 0.3000` and a 15-significant-digit sum on the stand-in, and writes the full case in `CashSchemaEngineTest` as NOT VERIFIED. The same applies to a replay compare above 15 significant digits (Ruling 7 step 3).
- **Q-3 (scope of the overdraft guarantee).** The row lock serialises T-042's own writers (transfers, reversals, deactivation, the flag change). A posting by any other path to the same ledger account (a T-033 manual entry, a later sale or expense) does not take that lock, so it can move the balance concurrently. **Recommendation:** add a sentence to D-9 saying the rule holds among T-042 writers, and add a follow-up row saying that FP-266 (petty cash spending) must lock the financial account before it credits the ledger account. There is no code change here.
- **Q-4 (small choices the spec leaves open; the plan builds these).** (a) An update whose supplied values all equal the stored ones writes nothing and no audit row. (b) An update body naming both an immutable and an unknown key is refused `field_immutable` first. (c) An explicit `null` `opening_balance` is `invalid_amount`. Only an absent key is "no opening", the T-033 rule for an explicit null side. (d) A malformed `transfer_id` on reversal is `invalid_transfer_id`. (e) Posting-service refusals keep the service's own field path (`entry_date`, `lines.N.account_id`). They are not renamed to `transfer_date` or `opening_date`, because AC-47 says "unchanged". (f) The opening entry and the transfer entry carry no memo. The opening entry's description is null. (g) An inactive branch (`BranchState::Inactive`) is live and accepted.
- **Q-5 (informational).** AC-29's `in_use` has nothing to count in this task (no referrer of a financial account exists, D-17). The delete path has no referrer port, and the till-linkage follow-up adds one in the `AccountReferrers` shape. AC-75's foreign-key list grows by two keys on additive columns (`reversal_entry_id`, `reversed_by`), which Assumption 4 permits.

### 0.4 Rulings

**Ruling 1: placement.**
- `packages/contracts/src/Finance/` (new, 5 files): `FinancialAccounts`, `FinancialAccountSnapshot`, `FinancialAccountType`, `FinancialAccountRefusal`, `FinancialAccountRefused`.
- `packages/finance/src/Cash/` (new): `DatabaseFinancialAccounts`, `FinancialAccountRows`, `FinancialAccountWriter`, `BankTransactionRows`, `BankTransactionWriter`, `FinancialAccountReferrers`, `FinancialAccountInput`, `TransferInput`, `Money`, `LedgerAccountCheck`, `BankDetails` (mask and audit redaction), `FinancialAccountView`, `TransferView`, `BankTransactionType`, `BankTransactionStatus`, `TransferStatus`.
- `packages/finance/src/Journal/LedgerReads.php` (new): `balanceUnlocked`, `balancesUnlocked`, `numbersUnlocked`. These are journal reads and belong in `Journal/` (fact 20).
- `packages/finance/src/Features/`: `CreateFinancialAccount`, `UpdateFinancialAccount`, `DeactivateFinancialAccount`, `ReactivateFinancialAccount`, `DeleteFinancialAccount`, `GetFinancialAccount`, `ListFinancialAccounts`, `PostTransfer`, `ReverseTransfer`, `GetTransfer`, `ListTransfers`.
- There is no new package, deptrac layer or edge, route, command, job, outbox event, cache or dependency (brick/math is already in Finance). Finance reaches Organization only through `Contracts\Organization\BranchDirectory`. Deptrac stays clean with no exemption (AC-1).

**Ruling 2: the published contract** (AC-1 to AC-4). Plain PHP with no vendor import. `QaFinanceSourceRulesTest:757` keeps `contracts/src/Finance` pure.

| Symbol | Shape |
|---|---|
| `FinancialAccounts` | `byId(string $id): FinancialAccountSnapshot`: a live account, active or not, with no lock and no transaction needed. It refuses `financial_account_not_found` or `financial_account_not_live`. `usable(string $id): FinancialAccountSnapshot`: `LogicException` when `transactionLevel() < 1`, **before any read**; otherwise a shared lock on the row, then refusal of `not_found`, `not_live` or `financial_account_inactive`. `balance(string $id, ?string $asOf = null): string`: four decimals, signed, with no lock and no transaction needed. It refuses `invalid_date` (checked first, before any read) or `financial_account_not_found`. A soft-deleted account's balance is still answered, because history is readable. Docblock: a caller that will credit the account must lock it first (Q-3) |
| `FinancialAccountSnapshot` | readonly `id` (ULID, folded upper, the `AccountSnapshot` shape), `code`, `name`, `FinancialAccountType $type`, `ledgerAccountId`, `?string $branchId`, `bool $isActive`, `bool $allowNegative`. **No bank-detail property** (reflection test) |
| `FinancialAccountType` | The eight documented values in documented order (`cash_drawer`, `petty_cash`, `bank`, `credit_card`, `gateway`, `wallet`, `cheque_clearing`, `undeposited_funds`). `isSupported(): bool` is true for the first three only (D-5). `requiredSubtype(): ?AccountSubtype` returns `cash`, `cash`, `bank`, and null otherwise |
| `FinancialAccountRefusal` | `financial_account_not_found`, `financial_account_not_live`, `financial_account_inactive`, `invalid_date` |
| `FinancialAccountRefused` | `RuntimeException`, private constructor, named constructors, `public readonly FinancialAccountRefusal $reason`, `?string $field`. The strings equal the `FinanceRefusal` cases of the same name (the `entry_not_found` precedent) |

The provider binds `FinancialAccounts` to `Cash\DatabaseFinancialAccounts` with `bind` (AC-4). Boundary effect: other packages may import only these five symbols. No model, builder or table name crosses the boundary, and the rows are mapped to snapshots inside Finance.

**Ruling 3: schema** (AC-75, AC-76). Two expand files, each with every own key declared inside `Schema::create` (the T-033 D-24 precedent; `SourceRules` AC-34 forbids keys only when an **existing** table is altered). ULIDs go through `IdentifierColumn`, datetimes are `dateTime(…, 3)`, and enumerations are `VARCHAR(30)` with application enums. There is no `timestamps()` and no `down()`.

| Table | Columns | Keys and indexes |
|---|---|---|
| `financial_accounts` (`004201`, v86) | `id` (`primary`), `code` VARCHAR(20), `name` VARCHAR(150), `type` VARCHAR(30), `account_id` (`required`), `branch_id` (`nullable`), `bank_name` VARCHAR(100) NULL, `branch_name` VARCHAR(100) NULL (request field `bank_branch_name`, D-2), `account_no` VARCHAR(50) NULL, `iban` VARCHAR(34) NULL, `swift` VARCHAR(11) NULL, `is_active` BOOL default true, `allow_negative` BOOL default false, `notes` VARCHAR(500) NULL, `created_by` (`nullable`), `created_at`, `updated_at` DATETIME(3), `deleted_at` DATETIME(3) NULL (declared **before** the marker), `live_account_key` (`IdentifierColumn::nullable(...)->storedAs('CASE WHEN deleted_at IS NULL THEN account_id END')`). **Absent:** `current_balance`, `opening_balance`, `currency`, `last_reconciled_at`, `last_statement_balance`, `tenant_id` | `unique(code)` (spans soft-deleted rows; upper-case ASCII by construction, so the engine's case-insensitive collation can only agree). `unique(live_account_key)` (one live holder per ledger account; a soft-deleted holder yields NULL, and NULLs are distinct). FKs (3, RESTRICT): `account_id` → `accounts`, `branch_id` → `branches`, `created_by` → `employees` |
| `bank_transactions` (`004202`, v87) | `id`, `financial_account_id` (`required`), `type` VARCHAR(30), `transaction_date` DATE, `amount` DECIMAL(18,4) signed, `reference` VARCHAR(100) NULL, `contra_financial_account_id` (`nullable`), `description` VARCHAR(500) NULL, `status` VARCHAR(30), `journal_entry_id` (`nullable`, the `[GL]` shape; always written by T-042), **additive:** `transfer_id` (`nullable`, no key: there is no transfer table), `reversal_entry_id` (`nullable`), `reversal_date` DATE NULL, `reversal_reason` VARCHAR(500) NULL, `reversed_at` DATETIME(3) NULL, `reversed_by` (`nullable`); `created_by` (`nullable`), `created_at`, `updated_at` DATETIME(3). **Absent:** `counterparty`, `currency`, `exchange_rate`, `payment_id`, `supplier_payment_id`, `expense_payment_id`, `cash_movement_id`, `reconciliation_id`, `cleared_date`, `deleted_at`, `tenant_id` | `unique(transfer_id, type)` (with `type` in {`transfer_out`, `transfer_in`}, a transfer id holds at most one movement of each kind; rows with a null `transfer_id` are unconstrained, ready for the other types). The documented `index(financial_account_id, transaction_date)` and `index(status)`, plus `index(contra_financial_account_id)` (the `has_movements` read). FKs (6, RESTRICT): `financial_account_id`, `contra_financial_account_id` → `financial_accounts`; `journal_entry_id`, `reversal_entry_id` → `journal_entries`; `created_by`, `reversed_by` → `employees` |

Totals: tables +2 (71 → 73); foreign keys +9 (3 + 6); decimal columns +1 (`amount`, (18,4)); catalogue +2 rows (86, 87). Nothing is seeded or backfilled, and existing tenants gain two empty tables (AC-75).

**Ruling 4: how the legs link** (AC-46, AC-76, D-10, D-11). A transfer is **two movement rows and one journal entry, with no header table**.
- **Leg to leg.** Both rows carry the same `transfer_id`, and each names the other's account in `contra_financial_account_id`. The other leg is `WHERE transfer_id = ? AND type = <the other type>`.
- **Leg to transfer.** `transfer_id` is the transfer's identity. The transfer's fields are read from the legs: source is the `transfer_out` row's `financial_account_id`, destination is its contra, amount is the `transfer_in` row's `amount`, date, reference and description come from either row, and status is derived from the leg status (`cancelled` means `reversed`, any other status means `posted`).
- **Leg to entry.** `journal_entry_id` on both rows.
- **Entry to legs.** `journal_entries.source_type = bank_transaction`, `source_id = transfer_id`, `source_purpose = transfer`.
- **Singleness, three ways.** (1) `unique(transfer_id, type)` on the legs. (2) The journal key `(bank_transaction, transfer_id, transfer)`. (3) The handler's replay lookup.
- **Reversal record.** It is written on both legs by the one update (Ruling 8): `reversal_entry_id`, `reversal_date`, `reversal_reason`, `reversed_at`, `reversed_by`. These columns are generic per movement, so the follow-up deposit and withdrawal types reuse them.
- **Rejected:** a `financial_transfers` header table. It would be a third table that every pinned list must gain, a second copy of the amount, date, accounts and text, and a third row to lock. The spec's AC-75 and AC-76 speak of "the two new tables".

**Ruling 5: money** (AC-20, AC-33, AC-35, AC-41, AC-78c). `Cash/Money::parse(mixed, string $field): BigDecimal` calls `Journal\Amounts::parse` and re-raises `FinanceRefused(invalid_amount, field)`. A zero is `amount_not_positive` (transfer) or "no opening" (create). Comparison uses `BigDecimal::compareTo`. Output is always `Amounts::format`. Stored values are read through `Amounts::fromStored`. There is no `float`, `(float)`, `floatval`, `round(`, `floor(`, `ceil(`, `number_format(` or arithmetic operator on a money value in `Cash/` or the new slices (scanned, F1).

**Ruling 6: posting calls** (AC-16, AC-45, AC-59).
- **Opening:** `new PostingRequest('opening', $fa->id, null, $openingDate, null, null, [new PostingLine($fa->accountId, $amount, '0', null, $fa->branchId === null ? [] : ['branch_id' => $fa->branchId]), new PostingLine($offsetId, '0', $amount)], $actor)`.
- **Transfer:** `new PostingRequest('bank_transaction', $transferId, 'transfer', $date, $description, null, [new PostingLine($to->accountId, $amount, '0', null, dims($to)), new PostingLine($from->accountId, '0', $amount, null, dims($from))], $actor)`. Line 1 debits the destination and line 2 credits the source (AC-45).
- **Reversal:** `new ReversalRequest($journalEntryId, $reversalDate, $reason, $actor)`. The reversal entry's description is the reason (T-033 writes it).
- The posting service validates the line branch dimension (live branch, T-033 AC-15a) and returns `unknown_reference` unchanged (Q-4 e).

**Ruling 7: `PostTransfer`, the fixed order** (D-21, AC-39 to AC-58). The replay check comes before every state check.
1. `Authorize::require(actor, finance.cash.transfer)`. This is the first statement, before the body is read (AC-55, AC-70, AC-71).
2. Unknown keys: anything outside `transfer_id`, `from_financial_account_id`, `to_financial_account_id`, `amount`, `transfer_date`, `reference`, `description` gives `unknown_field` naming **every** offending key (AC-44).
3. Shape, in request order: `transfer_id` (`Input::id`, else `invalid_transfer_id`); `from_…`, `to_…` (`Input::id`, else `validation` naming the field); `amount` (`Money::parse`, else `invalid_amount`); `transfer_date` (`Input::date`, else `invalid_date`); `reference` (≤ 100) and `description` (≤ 500) (blank to null, then `Input::text`). Then `amount_not_positive`, then `same_account` (after upper-casing). All of this is pure, with no statement issued.
4. **Replay, outside the transaction** (plain read, `BankTransactionRows::legsOfTransferUnlocked`). Found: compare source, destination, amount (`BigDecimal` at scale 4), date, trimmed reference and trimmed description. The same payload returns `TransferView` with `replayed = true` and the stored status (`posted` or `reversed`, AC-53), with entry numbers from `LedgerReads::numbersUnlocked`. A different payload is `idempotency_conflict`, `context.transfer_id`. Actor and clock are excluded (AC-51, AC-52). **Why outside:** see Ruling 9, the snapshot rule.
5. **Peek, outside the transaction:** `FinancialAccountRows::ledgerAccountsUnlocked([from, to])` gives id to `account_id` (plain; `account_id` is immutable, D-7).
6. `transaction(fn, attempts: 2)`:
   1. `AccountRows::anySharedLock` on each peeked ledger account id, ascending `strcmp`. No refusal is judged here.
   2. `FinancialAccountRows::anyForUpdate` on `from` and `to`, ascending id. The refusals are then judged **source first**: `financial_account_not_found`, `financial_account_not_live`, `financial_account_inactive`, each naming its field (AC-49). A locked `account_id` that differs from the peek is a `LogicException`, which cannot happen under D-7.
   3. Overdraft: when `from.allow_negative` is false, `LedgerReads::balanceUnlocked(from.account_id)` (all dates, D-22). `amount > balance` gives `insufficient_balance`, `context = {balance, amount}` (AC-56). An equal amount passes.
   4. `PostingService::post(...)` (Ruling 6). Every `PostingRefused` passes through unchanged (AC-47 to AC-49), **except** the race-loser path in step 8.
   5. `BankTransactionWriter::insertLegs([...])`: **one** insert of two rows. `transfer_out` on the source with `-amount` and the destination as contra; `transfer_in` on the destination with `+amount` and the source as contra. Both carry `transfer_id`, `journal_entry_id`, `transaction_date`, `reference`, `description`, `status = pending`, `created_by` and the `RunnerClock` timestamps.
   6. `AuditTrail::record('finance', actor, 'transfer_posted', 'transfer', transfer_id, null, {from, to, amount, transfer_date, reference, journal_entry_id, journal_entry_number})`.
   7. Return `TransferView` with `replayed = false`, built from the computed strings and never re-read.
   8. **Race loser.** When `post()` returns `replayed = true` or refuses `idempotency_conflict`: call `BankTransactionRows::legsOfTransferForUpdate(transfer_id)`. Legs found: replay or `idempotency_conflict`, judged on the stored legs (step 4's compare). None found: `RuntimeException` (an entry exists under this key without legs, an invariant failure). A duplicate-key error is never surfaced (AC-54).

**Ruling 8: `ReverseTransfer`, the fixed order** (AC-59 to AC-66, D-12).
1. `Authorize::require(actor, finance.cash.reverse)`.
2. Unknown keys outside `transfer_id`, `reversal_date`, `reason` give `unknown_field`.
3. Shape: `transfer_id` (`invalid_transfer_id`); `reversal_date` (`invalid_date`); `reason` (missing, null or blank gives `reason_required`; over 500 characters or a control character gives `invalid_reason`; trimmed).
4. **Lookup and replay, outside the transaction** (`legsOfTransferUnlocked`). None found: `transfer_not_found`. Legs `cancelled`: the same `reversal_date` and trimmed reason returns the stored view with `replayed = true`; anything else is `already_reversed`. It is never `idempotency_conflict` (AC-60).
5. Peek the two ledger account ids (as Ruling 7 step 5).
6. `transaction(fn, 2)`:
   1. Ledger accounts shared, ascending.
   2. Financial accounts `FOR UPDATE`, ascending. Refusals source then destination: `not_found`, `not_live`, `inactive` (AC-63).
   3. `legsOfTransferForUpdate`. If they are now `cancelled` (a lost race), apply step 4's replay or `already_reversed` (AC-66). If either leg is `reconciled`: `transfer_reconciled` (AC-65).
   4. Overdraft on the **destination** (it loses the money): when `allow_negative` is false and its balance is below the amount, `insufficient_balance` (AC-64).
   5. `PostingService::reverse(...)`. Its refusals pass through unchanged: `reversal_before_original`, the period codes, the account codes (AC-61 to AC-63).
   6. `BankTransactionWriter::markTransferReversed(transfer_id, reversalEntryId, reversalDate, reason, actor, now)`: `UPDATE bank_transactions SET status='cancelled', reversal_entry_id, reversal_date, reversal_reason, reversed_at, reversed_by, updated_at WHERE transfer_id = ? AND status <> 'cancelled' AND status <> 'reconciled'`. It must affect **exactly 2** rows, else `RuntimeException`.
   7. One audit row, `transfer_reversed`: the transfer fields plus `reason`, `reversal_entry_id`, `reversal_entry_number`.
   8. Return the view with `replayed = false`.
   9. If `reverse()` returns `replayed = true`, the entry was already reversed with these exact values through the journal path (Q-1). Proceed with steps 6 and 7, so the transfer catches up with the ledger.

**Ruling 9: lock table and lock order.** Every engine claim here is **NOT VERIFIED** (ENGINE_HOLD: nothing connects to MySQL or MariaDB; the stand-in compiles every lock to nothing).

| Order | `PostTransfer` | `ReverseTransfer` | Deactivate | Update (`allow_negative` to false) | Delete | Reactivate | Create |
|---|---|---|---|---|---|---|---|
| L0, outside the transaction (plain) | replay look-up; ledger peek | look-up and replay; ledger peek | — | — | — | ledger peek | — |
| L1 `accounts` S, ascending (`AccountRows::anySharedLock`) | both ledger accounts | both ledger accounts | — | — | — | the ledger account | the ledger account and the offset, ascending |
| L2 `financial_accounts` | both X, ascending | both X, ascending | X | X | X | X | S: `byCodeSharedLock`, `liveHolderOfLedgerSharedLock` |
| L3 `bank_transactions` | — | both legs X | — | — | S `namesAccountSharedLock` | — | — |
| L4 balance (plain, first consistent read after L1 to L3) | source, when the flag is false | destination, when the flag is false | the account | the account | — | — | — |
| L5 posting contract (period S, accounts S again, [original X], `journal_entry` sequence X, inserts with FK S on parents) | `post` | `reverse` | — | — | `hasPostings` S on `journal_lines` | `postable` S (already held) | (`postable` S already held); insert `financial_accounts`; then `post` for an opening |
| L6 after the posting | two leg inserts; audit | the leg compare-and-set; audit | update; audit | update; audit | soft delete; audit | update; audit | audit |

Reasoning:
1. **Ledger accounts before financial accounts.** T-032's account handlers lock an account `FOR UPDATE` and then count its referrers, reading `financial_accounts` under a shared lock (fact 12). A transfer that locked the financial account first and then reached `postable` would hold X(financial account) and want S(account), while the admin holds X(account) and wants S(financial account): a cycle. Taking L1 first makes both orders "accounts, then financial accounts". The peek is safe because `account_id` is immutable (D-7) and is re-checked on the locked row.
2. **Ascending ids** on both L1 and L2. Opposite transfers (A to B and B to A) take the same rows in the same order (AC-57). This equals `AccountRows::allForUpdate`'s `orderBy('id')` (re-parent) and the posting service's account order.
3. **Accounts S before the period S.** The posting service takes period S and then accounts S, so after L1 the transaction holds accounts while it waits for a period. That is not a cycle: every lock a poster takes on periods and accounts is shared, and the only exclusive holders, T-032's period and account handlers, never take both domains ("account locks never interleave with period locks", `docs/database.md` T-032 block).
4. **Snapshot rule for the balance (L4).** Under REPEATABLE READ, InnoDB builds a transaction's read view at its **first consistent (plain) read**, not at `BEGIN`; locking reads do not build one. Every read inside the transaction before L4 is locking (L1 to L3), and the replay look-up and the peek run **before** the transaction opens. So L4's plain read sees every transfer that committed before this one got its row locks, which is what makes AC-57 hold. A step that adds a plain read inside these transactions before L4 breaks AC-57 silently. The F1 scan and a stand-in listener test (E1) guard the order.
5. **Rejected: a locking balance read** (`SUM … LOCK IN SHARE MODE`). It would hold next-key S locks on the ledger account's `journal_lines` range. A concurrent poster to that account (a manual entry, a later sale) holding the `journal_entry` sequence X would wait on that gap to insert its line, while this transfer waits on the sequence row: a cycle on every busy till.
6. **"Post last", and the one exception.** The leg inserts and the leg update follow the posting because they carry its entry id. The keys they touch are already serialised by L2 (every T-042 writer of a financial account's movements holds its row X) and by the journal key on the transfer id, so no other transaction waits on them while holding something this one needs.
7. **Create.** L2 is shared on the code and live-holder keys (gap locks on a miss). Two simultaneous creates of one code both pass and both insert. InnoDB either rolls one back as a deadlock victim (1213, then the retry sees `code_in_use`) or makes it wait and raises a duplicate key, which the T-032 `backstopRefusal` shape turns into `code_in_use` or `ledger_account_in_use` (AC-31). The insert of `financial_accounts` comes before `post()` for the opening, honouring "post last".
8. **Delete versus a transfer** is serialised by L2 X. Delete versus T-032's account admin: the delete takes no `accounts` lock, so no cycle.
9. **Deadlock freedom is not claimed.** The design aims at no cycle among Finance transactions. Any residual cycle is rolled back by InnoDB and absorbed by `attempts: 2`, and the data stays correct.

**Ruling 10: handler orders for the register** (D-21, AC-5 to AC-29).
- **Create.** (0) Authorize `finance.cash.manage`. (1) `unknown_field` over the accepted keys `code`, `name`, `type`, `account_id`, `branch_id`, `bank_name`, `bank_branch_name`, `account_no`, `iban`, `swift`, `allow_negative`, `notes`, `opening_balance`, `opening_date`, `opening_offset_account_id` (AC-14, AC-69). (2) Shape in AC-15 order. For `code`, `Input::code`, then `invalid_code`. For `name`, ≤ 150 and required. For `type`, an exact `FinancialAccountType::tryFrom`, else `invalid_type`; a value that is not supported is `type_not_supported`. `account_id` must be a ULID, else `validation`. `branch_id` must be a ULID, else `invalid_branch`, and is folded upper. Bank details are each blank-to-null then `Input::text` at their width; `iban` and `swift` are upper-cased; any of them on a non-bank type is `validation` naming the field. `allow_negative` goes through `Input::flag`. `notes` goes through `Input::text`, ≤ 500, optional. Then the opening fields: `opening_balance` through `Money::parse` (`invalid_amount`); a positive amount requires `opening_date` (`invalid_date`) and `opening_offset_account_id` (ULID, `validation`); zero or absent with either of those supplied is `validation` naming it (AC-17). (3) A positive amount also requires Authorize `finance.journal.post_manual`, before any transaction (AC-22). (4) `transaction(fn, 2)`: L1 on the ledger account and the offset, ascending; `code_in_use` (with the holder's id); `ledger_account_in_use` (with the holder's id); `LedgerAccountCheck::postable('account_id', …)`, then the type rule (`asset` plus `FinancialAccountType::requiredSubtype()`), else `ledger_account_mismatch` with `context.required = {type, subtype}`; the branch through `BranchDirectory::state` (`unknown` gives `unknown_reference` naming `branch_id`); the offset through `postable('opening_offset_account_id', …)`, then `equity`, else `ledger_account_mismatch`. Then insert (unique violation goes through the backstop re-read), then `post()` for the opening, then audit `financial_account_created`. (5) Return the view: balance `0.0000`, or the opening amount computed, not re-read.
- **Update.** (0) Authorize. (1) `field_immutable` naming every one of `code`, `type`, `account_id`, `branch_id`; then `unknown_field`; an empty body is `validation`. (2) The id. (3) Shape of each supplied field (name, bank details, `allow_negative`, notes). (4) Transaction: L2 X; `not_found` or `not_live`; bank details on a non-bank type give `validation`; `allow_negative` true to false with balance `< 0` gives `balance_negative` with `context.balance` (AC-25). No change writes nothing (Q-4 a). Otherwise update, then audit with `changes` as `{field: {before, after}}`, except `account_no`, `iban` and `swift`, which appear as `{field: {changed: true}}` (AC-73).
- **Deactivate.** L2 X, then `not_found` or `not_live`, then `already_inactive`, then balance `≠ 0.0000` gives `balance_not_zero` with `context.balance` (AC-26). The ledger account is untouched.
- **Reactivate.** Peek, L1, L2 X, then `not_found` or `not_live`, then `already_active`, then `LedgerAccountCheck::postable('account_id')` and the type rule (AC-27).
- **Delete.** L2 X, then `not_found` or `not_live`, then `has_movements` (L3 S, any row naming the account as account or contra), then `AccountUsage::hasPostings(account_id)` gives `has_postings`. There is no referrer port (Q-5). Then `deleted_at` and `updated_at`, then audit (AC-29).
- **Get and List** (AC-32, AC-37). Authorize `finance.cash.view`, with no transaction. Plain reads: `byIdUnlocked`, `balanceUnlocked`; `pageUnlocked(filters, limit, afterCode, afterId)` plus **one** `balancesUnlocked(ids)` per page. Filters are validated exactly: `type` (`tryFrom`), `branch_id` (ULID), `is_active` (strict bool), `q` (1 to 100 characters, a code and name `LIKE`). Size is 1 to 200, defaulting to `finance.page_size`; the cursor is all or none. Soft-deleted rows are excluded from the list; Get shows `deleted_at`. Masking goes through `BankDetails::mask` unless `Authorize::allows(actor, finance.cash.manage)`.
- **GetTransfer and ListTransfers** (AC-67, AC-68). Plain reads. The list reads the `transfer_out` rows only, one per transfer. Filters: `from` and `to` on `transaction_date` (strict, inclusive); `status` (`posted` means the leg status is not `cancelled`, `reversed` means it is); `financial_account_id` (account or contra). Order is `transaction_date DESC, transfer_id DESC`, with a cursor of `(after_transfer_date, after_transfer_id)`. Summary rows only.

**Ruling 11: permissions and audit** (AC-70 to AC-74). `FinancePermissions` gains `CASH_VIEW`, `CASH_MANAGE`, `CASH_TRANSFER`, `CASH_REVERSE` (group `cash`, not branch-scoped), appended to `KEYS` and `declarations()`. `FinanceAuditActions::ALL` gains the seven handler `ACTION` constants (`financial_account_created`, `_updated`, `_deactivated`, `_reactivated`, `_deleted`, `transfer_posted`, `transfer_reversed`). Subject types are `financial_account` and `transfer`. `branchId` is null, as in the rest of Finance. `BankDetails::forAudit(array): array` is the **only** way a financial-account row reaches `after`: it drops `account_no`, `iban` and `swift` values and lists their names under `bank_details_set`. No audit row is written for a refusal, a replay or a read.

**Ruling 12: `FinanceRefusal` additions** (AC-80, 24 codes, each with a docblock and appended under a `// Cash and bank (T-042)` heading): `UnknownField`, `InvalidType`, `TypeNotSupported`, `LedgerAccountMismatch`, `LedgerAccountInUse`, `FieldImmutable`, `BalanceNegative`, `BalanceNotZero`, `HasMovements`, `InvalidTransferId`, `SameAccount`, `InvalidAmount`, `AmountNotPositive`, `InsufficientBalance`, `IdempotencyConflict`, `TransferNotFound`, `AlreadyReversed`, `TransferReconciled`, `InvalidReason`, `FinancialAccountNotFound`, `FinancialAccountNotLive`, `FinancialAccountInactive`, `InvalidBranch`, `UnknownReference`. Each string equals its snake_case name. Where the same string exists in `PostingRefusal` (`unknown_field`, `invalid_amount`, `idempotency_conflict`, `already_reversed`, `invalid_reason`, `invalid_branch`, `unknown_reference`), the meaning is the same, so no code is reused for a different meaning. Step E4 adds `ReversalOwnedBySource` if Q-1 is accepted.

**Ruling 13: keeping the existing scans exact.** `FinancialAccountRows`, `BankTransactionRows` and `LedgerReads` never call their own `*Unlocked` methods through `->` (only `AccountRows` and `PeriodRows` are exempt callers, fact 21). Every `->…Unlocked(` call is added to `QA_FINANCE_UNLOCKED_CALLERS` method by method in the step that writes it, each with a one-line reason (section 8, row 13).

---

## Approach summary

1. Two expand migrations build `financial_accounts` (with a generated live-holder key) and `bank_transactions` (with an additive `transfer_id` and reversal record). The catalogue goes to 87 through `schema:publish --write-fixture` only.
2. A transfer is two linked movement rows plus one journal entry, with no header table. The transfer id is single by `unique(transfer_id, type)` and by the journal's idempotency key.
3. Balances are never stored. `Journal/LedgerReads` sums `journal_lines` in exact decimal (D-3), one aggregate per account and one grouped read per page.
4. Every write is a permission-checked slice in Finance, in a fixed check order (D-21). The replay check runs outside and before every state check. One transaction per operation, with `attempts: 2`.
5. One lock order: ledger accounts S, then financial accounts X ascending, then movements, then a plain balance read as the first consistent read, then the posting contract, then the movement writes and the audit. It is built to avoid the cycle with T-032's referrer census and with the journal sequence lock. It is NOT VERIFIED.
6. The posting goes only through `PostingService` (`opening`, and `bank_transaction` with purpose `transfer`). A reversal goes only through `PostingService::reverse` plus one compare-and-set on the two legs.
7. A published `FinancialAccounts` read contract (snapshot without bank details) and the financial account registered as an account referrer.
8. Source scans prove one writer per table, the only update, no float, no foreign table naming, and the lock construction. An engine test (held) carries every `[ENGINE]` clause.

## Alternatives rejected

- A `financial_transfers` header table: a third table and a duplicate of the leg data (Ruling 4).
- A stored `current_balance` or `opening_balance`: a second source of truth (D-3).
- A locking balance read: it deadlocks against any concurrent poster to the same ledger account (Ruling 9 item 5).
- Locking the financial account before its ledger account: it cycles with T-032's census (Ruling 9 item 1).
- A shared-lock replay pre-check: gap locks make two first posts of one id deadlock (the T-033 precedent).
- A payload fingerprint column on the legs: the legs store every compared field already. A direct compare avoids a frozen document format. The cost is Q-2's 15-digit stand-in limit.
- New `AccountKind` cases for cash and bank: a contract change, and the spec wants `ledger_account_mismatch`, not `account_kind_mismatch`.
- Reading `branches` directly: `BranchDirectory` is the published question (fact 14).
- Editing `Support/Fields` or `Journal/JournalRows`: new `Cash/` and `Journal/LedgerReads` classes instead, so no T-032 or T-033 class changes behaviour (apart from E4, under Q-1).

## Files to change / create

`dev` writes every file. `Qa*` files are `qa`-accountable. Edits to existing files are all in section 8.

### `packages/contracts/src/Finance/` (new, 5)
`FinancialAccounts.php`, `FinancialAccountSnapshot.php`, `FinancialAccountType.php`, `FinancialAccountRefusal.php`, `FinancialAccountRefused.php` (Ruling 2).

### `packages/finance`

| Path | What |
|---|---|
| `src/Cash/{DatabaseFinancialAccounts, FinancialAccountRows, FinancialAccountWriter, BankTransactionRows, BankTransactionWriter, FinancialAccountReferrers, FinancialAccountInput, TransferInput, Money, LedgerAccountCheck, BankDetails, FinancialAccountView, TransferView, BankTransactionType, BankTransactionStatus, TransferStatus}.php` | Rulings 3 to 11 |
| `src/Journal/LedgerReads.php` | `balanceUnlocked(string $accountId, ?string $asOf = null): string`; `balancesUnlocked(list<string>): array<string,string>`; `numbersUnlocked(list<string> $entryIds): array<string,string>` |
| `src/Features/{CreateFinancialAccount, UpdateFinancialAccount, DeactivateFinancialAccount, ReactivateFinancialAccount, DeleteFinancialAccount, GetFinancialAccount, ListFinancialAccounts, PostTransfer, ReverseTransfer, GetTransfer, ListTransfers}/` | Command, handler and (where a view is returned) a result: Rulings 7, 8, 10 |
| `src/FinanceServiceProvider.php` (edit) | bind `FinancialAccounts`; `implements DeclaresAccountReferrers` returning `[FinancialAccountReferrers::class]`; docblock (fourteen keys) |
| `src/Registry/{FinancePermissions, FinanceAuditActions}.php` (edit) | +4 keys, +7 actions |
| `src/Exceptions/FinanceRefusal.php` (edit) | +24 cases (Ruling 12) |
| `src/Support/{Limits, Authorize}.php` (edit) | `Limits`: `BANK_NAME = 100`, `BANK_BRANCH_NAME = 100`, `ACCOUNT_NO = 50`, `IBAN = 34`, `SWIFT = 11`, `REFERENCE = 100` (name reuses `ACCOUNT_NAME`; notes and description reuse `DESCRIPTION`). `Authorize::allows()` |
| `tests/Contracts/FinancialAccountContractsTest.php` | B1 |
| `tests/Cash/{FinancialAccountInputTest, TransferInputTest, MoneyTest, BankDetailsTest, LedgerReadsTest, FinancialAccountRowsTest, DatabaseFinancialAccountsTest, FinancialAccountReferrersTest}.php` | B2 to C3 |
| `tests/Features/<Slice>/<Slice>Test.php` × 11, `tests/Features/CashAuthorizationMatrixTest.php` | D, E |
| `tests/Schema/{CashTenantSchemaTest, CashWidthsTest}.php` | A2 |
| `tests/Support/{CashSeed.php, cash-fixture.php}` | `CashSeed::clear()` deletes `bank_transactions`, then `financial_accounts`, then calls `JournalSeed::clear()`. Raw-insert helpers for a financial account and for legs (tests only; a `reconciled` leg fixture for AC-65) |

### `modules/host`

| Path | What |
|---|---|
| `database/migrations-tenant/2026_11_17_004201_create_financial_accounts_table.php` | `@phase expand`, v86 |
| `database/migrations-tenant/2026_11_17_004202_create_bank_transactions_table.php` | `@phase expand`, v87 |
| `database/catalogue/tenant_schema_versions.json` | regenerated by `schema:publish --write-fixture`, never by hand |
| `.env.example` (edit) | `APP_REQUIRED_SCHEMA_VERSION=87` |
| `tests/Feature/CashMigrationsTest.php` | A3 |
| `tests/Feature/QaCashSourceRulesTest.php` | F1 |
| `tests/Engine/CashSchemaEngineTest.php` | F2 |

None of the new test files spawns a child process. **None is registered in `toolchainGroupFiles()`** (`modules/host/tests/Helpers.php:57`). If a later edit adds `Process::` or any token from `toolchainSpawnTokens()`, that file must be added there in the same step.

### Documents (step F3, by `architect`)
`docs/database.md` §6.10 (a new "As built (T-042)" block, and one sentence each in the T-032 and T-033 blocks); `docs/architecture.md` §3 Finance row. Exact text in section 9.

## Data / API changes

- **Schema:** Ruling 3 (tenant only, no master change). Catalogue +2 rows (v86, v87 on this branch).
- **Contracts:** Ruling 2.
- **Permissions:** `finance.cash.view`, `finance.cash.manage`, `finance.cash.transfer`, `finance.cash.reverse`.
- **Audit actions:** the seven of Ruling 11.
- **Refusals:** Ruling 12.
- **Config:** none (reuses `finance.page_size`).
- **HTTP, console, jobs, outbox, cache:** none (D-16).
- **Dependencies:** none new.

## Implementation steps

Working rules (from T-033): red-first by fixture or omission, never by stubbing a guard open. No child processes. Unique test basenames. Each mutation is run once, reverted byte for byte, and recorded with red-then-green counts in `dev`'s hand-back. Inside a chunk, `dev` runs only the targeted files named plus lint, stan and deptrac. The lead schedules the single full `composer check` (F4). Anything red that section 8 does not predict: stop and report to `architect`.

Commands, from `modules/host` (Git Bash):
- Targeted: `"/e/xampp/php/php.exe" artisan config:clear && "/e/xampp/php/php.exe" vendor/bin/pest <path> [<path> ...]`
- Lint, stan, deptrac: `"/e/xampp/php/php.exe" "/c/ProgramData/ComposerSetup/bin/composer.phar" lint` (and `stan`, `deptrac`)
- Publish: `"/e/xampp/php/php.exe" artisan schema:publish --write-fixture`

Paths under `packages/` are written relative to `modules/host` as `../../packages/...`.

### Chunk A: schema and pinned lists (ends green; about 3 h)

- [x] **Step A0: baseline read** (`dev` reads only). *(No AC.)* Confirm `git log -1` is `2d7bb09` or a descendant with no change under `packages/finance/src`, `packages/contracts/src/Finance` or `modules/host/database`. Record V0 = 85 (catalogue top) and 85 (`.env.example`). Re-grep `tenantTreeTables`, `toHaveCount(71)`, `toBe(85)` and `$t033` across `modules/host/tests` and `packages/*/tests`. Any pin not in section 8 is added to it before A1.
- [x] **Step A1: the two migrations, publish, host pins.** *(Schema halves of AC-34, AC-75, AC-76.)*
  1. `004201`: Ruling 3. The docblock covers: the live-holder marker and why `deleted_at` sits inside it; `code` reserved across deletes; the columns not built and why (D-2, D-3, D-27); keys declared with the new table (T-033 D-24).
  2. `004202`: Ruling 3. The docblock covers: the leg linking of Ruling 4; `unique(transfer_id, type)`; the additive columns, each owed to nobody; the columns not built and their owners.
  3. `schema:publish --write-fixture`, then `.env.example` = the measured top (V0 + 2, 87 expected).
  4. Host pins (section 8 rows 1 to 7): `Helpers.php tenantTreeTables()` (+2 under a T-042 comment); `MigrationTreeDisciplineTest` 71 → 73; `IdempotencyKeysSchemaTest` 85 / `003304` / contract → measured / `2026_11_17_004202_create_bank_transactions_table` / **expand**, with a T-042 comment line; `TenantBaselineBuildsTest` FK list +9 sorted in, and the `branches` list + `financial_accounts`; `TenantDecimalPrecisionTest` + `'2026_11_17_004202_create_bank_transactions_table.php' => [['amount', 18, 4]]`; `$t042 = ['financial_accounts', 'bank_transactions']` in both `QaAccess*` sweeps.
  - Targeted: `tests/Feature/MigrationTreeDisciplineTest.php`, `tests/Feature/TenantBaselineBuildsTest.php`, `tests/Feature/TenantDecimalPrecisionTest.php`, `tests/Feature/IdempotencyKeysSchemaTest.php`, `tests/Feature/QaAccessCloseOutSweepsTest.php`, `tests/Feature/QaAccessSchemaShapeTest.php`, `tests/Feature/SchemaCataloguePublishTest.php`, `tests/Feature/MigrationHelperAndImportRulesTest.php`, `tests/Feature/QaDatetimePrecisionSourceTest.php`, `tests/Feature/BranchForeignKeysContractRunTest.php`, `tests/Feature/JournalMigrationsTest.php`, `tests/Feature/QaBranchIdFoldTest.php`, `../../packages/kernel/tests/Schema/Features/PlanMigrationRun/ShippedTenantTreeTest.php`.
- [x] **Step A2: Finance schema and width tests, seed.** *(AC-34, AC-75, AC-76 stand-in.)*
  1. `Limits.php`: the six constants.
  2. `tests/Support/CashSeed.php`, `cash-fixture.php`.
  3. `tests/Schema/CashTenantSchemaTest.php` (stand-in, the `JournalTenantSchemaTest` shape):
     - exact sorted column lists with nullability for both tables; every absent column of AC-34 and AC-76 is asserted absent; no `tenant_id`;
     - uniques by raw double insert: `code` (a soft-deleted holder still blocks); `live_account_key` (two live rows on one ledger account refused; soft-delete one and a second live row is accepted, AC-10); `(transfer_id, type)` (a second `transfer_out` for one id refused; `transfer_out` and `transfer_in` coexist; two rows with null `transfer_id` coexist);
     - the 3 + 6 own FKs exactly (`pragma foreign_key_list`);
     - the marker expression parsed from `004201` equals `CASE WHEN deleted_at IS NULL THEN account_id END`;
     - `SourceRules::inspect()` is clean; no `down()`; every ULID column goes through `IdentifierColumn`; versions are looked up by name.
     - **Mutation M1:** drop `deleted_at IS NULL` from the marker. The soft-deleted-holder row goes red.
  4. `tests/Schema/CashWidthsTest.php`: every `string()`/`char()` in `004201`/`004202` equals its `Limits` constant. Red-first: a fixture `string('iban', 35)` is reported.
  - Targeted: `../../packages/finance/tests/Schema/CashTenantSchemaTest.php`, `../../packages/finance/tests/Schema/CashWidthsTest.php`, `../../packages/finance/tests/Schema/FinanceWidthsTest.php`, `../../packages/finance/tests/Schema/JournalWidthsTest.php`, `../../packages/finance/tests/Schema/FinanceTenantSchemaTest.php`, `../../packages/finance/tests/Schema/JournalTenantSchemaTest.php`.
- [x] **Step A3: `CashMigrationsTest` (host).** *(AC-75.)* Both T-042 catalogue rows (found by name) are `expand` and `is_destructive = false`. Neither alters an existing table. A second run is a no-op. On two fixture tenants (one empty, one with sales and journal rows) the two tables appear empty and every other table's rows are unchanged (the `JournalMigrationsTest` AC-78 shape, `jmig*` helpers copied with a `cmig` prefix, never imported). **Mutation S1:** a scratch expand file with `->change()` is reported destructive.
  - Targeted: `tests/Feature/CashMigrationsTest.php`, then lint, stan, deptrac. **Chunk A ends.**

### Chunk B: contracts and the pure core (ends green; about 3 h)

- [x] **Step B1: contracts**, `tests/Contracts/FinancialAccountContractsTest.php`. *(AC-1.)* Exact enum lists (`FinancialAccountType` eight in documented order, `isSupported` true for three, `requiredSubtype`; `FinancialAccountRefusal` four). The snapshot folds its id and refuses a non-ULID (including a trailing newline). Reflection: the snapshot's properties are exactly the eight of AC-1, and no property name contains `bank`, `account_no`, `iban` or `swift`. The interface's three method signatures are exact (reflection). `FinancialAccountRefused` carries reason and field. Only contracts and PHP core are imported.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php` (contract purity, expected green).
- [x] **Step B2: refusals, enums, money, inputs** (pure datasets). *(AC-6 to AC-8, AC-12 to AC-15, AC-17 to AC-20, AC-39 to AC-44, AC-61 shape halves, AC-80.)*
  1. `FinanceRefusal` +24 (Ruling 12); `Cash/{BankTransactionType, BankTransactionStatus, TransferStatus, Money, FinancialAccountInput, TransferInput, BankDetails}`.
  2. `tests/Cash/MoneyTest.php`: every AC-20 and AC-41 string (`1`, `1.0`, `true`, null, `''`, `-1`, `-0`, `+5`, `1e3`, `1,000.00`, `' 5'`, `.5`, `5.`, `1.00001`, a 15-digit integer part, `'٣'`, `"5\0"`) gives `invalid_amount`; `"12.5"` gives `12.5000`; zero in three spellings is detected. **M2:** compare through a float cast; the scan in F1 and the `0.1 + 0.2` row both catch it.
  3. `tests/Cash/FinancialAccountInputTest.php`: AC-6 (each listed code; lower case folded; the 21-character code; inner space; leading `.`/`-`; tab, newline, null byte, non-ASCII); AC-7 (150 multi-byte characters pass, 151 refused, control characters, invalid UTF-8, blank name); AC-8 (`Bank`, `BANK`, `bank `, unknown give `invalid_type`; the five unsupported values give `type_not_supported`); AC-11 shape (`invalid_branch`, folded upper); AC-12 (blank to null, `iban` and `swift` upper-cased, over-length refused, any detail on `petty_cash` gives `validation` naming it); AC-13 (`"true"`, `"1"`, 0, 1, null refused); AC-14 (every listed key named in one refusal); AC-15 (two wrong fields: the first in order wins, for six pairs); AC-17 to AC-20 (opening fields); update: `field_immutable` names all four, then `unknown_field`, then an empty body gives `validation` (Q-4 b).
  4. `tests/Cash/TransferInputTest.php`: AC-39 to AC-44 and the reversal shape (AC-61); order rows (a bad `transfer_id` and a bad amount give `invalid_transfer_id`; `same_account` only after every shape check; a zero amount with equal accounts gives `amount_not_positive`). **M3:** `^…$` for `\A…\z` in a pattern, so the trailing-newline row goes red (and FP-435's scan).
  5. `tests/Cash/BankDetailsTest.php`: mask (`12345678` to `****5678`; `1234` to `****`; null stays null); `forAudit` drops the three values and lists names. **M4:** mask keeps five characters, so a row goes red.
  - Targeted: the four files, `tests/Feature/QaFinanceSourceRulesTest.php`. Chunk B ends with lint, stan, deptrac.

### Chunk C: reads, rows, contract, referrer (ends green; about 3 h)

- [x] **Step C1: `Journal/LedgerReads`**, `tests/Cash/LedgerReadsTest.php` (stand-in through `AccessTenantFixture`, `JournalSeed` raw entries). *(AC-33, AC-35 stand-in half, AC-36, AC-38 stand-in half.)* Debit minus credit; drafts excluded (raw draft); a reversed entry and its reversal net to zero; `as_of` inclusive on the first and last day of a period, earlier than every entry gives `0.0000`, a future date gives the full figure; `0.1 + 0.2` gives `0.3000`; a 15-significant-digit sum is exact (Q-2); a negative balance gives `-30.0000`; `balancesUnlocked` returns every asked id (zero for none) in **one** statement (listener); `numbersUnlocked` maps ids to `JE-` numbers. `EXPLAIN QUERY PLAN` names the `(account_id, entry_id)` index and has no `SCAN journal_lines`. **M5:** drop the draft filter, so the draft row goes red.
  - Targeted: that file, `tests/Feature/QaJournalSourceRulesTest.php` (AC-63 and "postable is the only account read in `Journal/`", expected green, no edit).
- [x] **Step C2: rows, writers, `DatabaseFinancialAccounts`, provider binding**, `tests/Cash/FinancialAccountRowsTest.php`, `tests/Cash/DatabaseFinancialAccountsTest.php`. *(AC-2 to AC-4, AC-28 for `usable`.)* Provider: `bind(FinancialAccounts::class, DatabaseFinancialAccounts::class)`. `usable` outside a transaction gives `LogicException` and **zero** statements (listener); inside, it refuses unknown, soft-deleted and inactive; `byId` returns an inactive account with `isActive = false` and refuses a deleted one as `not_live`; `balance` with `'2026-02-30'` gives `invalid_date` and zero statements; an unknown id gives `financial_account_not_found`; `byId` and `balance` work with no transaction. `FinancialAccountWriter::update` throws `LogicException` for any key outside its allow-list. Section 8 row 13: `Cash/DatabaseFinancialAccounts.php => ['byIdUnlocked', 'balanceUnlocked']`.
  - Targeted: both files, `../../packages/finance/tests/Support/FinanceProviderTest.php`, `tests/Feature/QaFinanceSourceRulesTest.php`.
- [x] **Step C3: the referrer**, `tests/Cash/FinancialAccountReferrersTest.php`. *(AC-30.)* Provider `implements DeclaresAccountReferrers`. Kind `financial_accounts.account_id`, live and deleted counted separately under `sharedLock()`. **Real bindings, through the T-032 handlers** (seed raw financial accounts): with a live holder, delete gives `in_use` naming the kind with `{live: 1, deleted: 0}`, deactivate gives `in_use`, header gives `has_postings`/`in_use` per `AccountRules::toHeader`, retype, subtype change and control-type change are refused, and recode gives `code_locked`; with a soft-deleted holder only, delete is refused and deactivate is allowed. The `FakeUsagePorts`, catalog and customers referrer tests stay green.
  - Targeted: that file, `../../packages/finance/tests/Features/DeleteAccount/DeleteAccountTest.php`, `../../packages/finance/tests/Features/DeactivateAccount/DeactivateAccountTest.php`, `../../packages/finance/tests/Features/UpdateAccount/UpdateAccountTest.php`, `../../packages/finance/tests/Support/FinanceAuthorizeTest.php`, `../../packages/catalog/tests/Finance/CatalogAccountReferrersTest.php`, `../../packages/customers/tests/Finance/CustomerAccountReferrersTest.php`, `tests/Feature/OwedAccountReferrersEndToEndTest.php`, `tests/Feature/QaFinanceSourceRulesTest.php` (AC-57 construction now includes the new implementation). Chunk C ends with lint, stan, deptrac.

### Chunk D: the register (ends green; about 4 h)

- [x] **Step D1: permissions, `Authorize::allows`, `CreateFinancialAccount`.** *(AC-5 to AC-23, AC-31 stand-in, AC-69, AC-70 keys, AC-72 create, AC-73.)*
  1. `FinancePermissions` +4; `FinanceAuthorizeTest` both key lists +4 (section 8 row 10), plus one new case each for `allows()` true and false.
  2. The slice; `FinanceAuditActions` + its action; `QaFinanceSourceRulesTest` write slices + `CreateFinancialAccount`.
  3. `tests/Features/CreateFinancialAccount/CreateFinancialAccountTest.php`:
     - the stored row is compared whole (ULID id, `is_active` true, `allow_negative` false, `created_by`); the view carries the balance `0.0000`;
     - the refusal order of Ruling 10 for one pair per adjacent step;
     - AC-9, each mismatch (revenue, inventory, receivable, an asset with a bank subtype for `petty_cash`) gives `ledger_account_mismatch`, and each `AccountRefusal` is returned with `field = account_id`;
     - AC-10 (a soft-deleted holder frees the ledger account; a ledger account with postings may be mapped);
     - AC-11 (`unknown_reference` for an unknown and a soft-deleted branch; an inactive branch accepted);
     - AC-16 (one entry `opening`, source id = the new id, two lines exactly, branch dimension on the debit line, the balance equals the opening after commit, no opening column anywhere);
     - AC-17; AC-18; AC-19 (a non-equity offset); AC-21 (a closed period, a soft-closed period without and with `post_adjustment`: afterwards no row, no entry, no audit);
     - AC-22 (`manage` alone with a positive opening gives `not_permitted` and **zero** statements; `manage` alone with none gives success);
     - AC-23 (a second post under `(opening, id)` through the contract gives a replay or a conflict, never a second entry);
     - AC-31 stand-in seam (a spy `ChartOfAccounts` raw-inserts a competing row with the same code, or ledger account, before the insert, giving `code_in_use` or `ledger_account_in_use` and no `QueryException`);
     - AC-72 (exactly two audit rows with an opening, one without); AC-73 (no audit `after` contains the value of `account_no`, `iban` or `swift`; `bank_details_set` names them).
     - **M6:** check the post-manual key after the transaction opens, so the zero-statement row goes red.
  - Targeted: that file, `../../packages/finance/tests/Support/FinanceAuthorizeTest.php`, `../../packages/finance/tests/Features/FinanceAuthorizationMatrixTest.php`, `../../packages/finance/tests/Features/JournalAuthorizationMatrixTest.php`, `../../packages/finance/tests/Periods/DatabasePeriodGateTest.php`, `../../packages/access/tests/Support/AuditCatalogueTest.php`, `tests/Feature/QaAccessHttpSurfaceTest.php`, `tests/Feature/QaFinanceSourceRulesTest.php`, `tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D2: update, deactivate, reactivate, delete.** *(AC-24 to AC-29, AC-72, AC-73, AC-74.)* Four slices, four test files, four audit actions, slice lists +4, allow-list rows (section 8 row 13: Deactivate and Update `balanceUnlocked`; Reactivate `ledgerAccountsUnlocked`).
  - Update: only the four field groups change; `field_immutable`; renaming an inactive account works; a soft-deleted account gives `financial_account_not_live`; AC-25 (a raw journal entry makes the balance `-5.0000`, so turning the flag off gives `balance_negative` with `"-5.0000"`); a no-op writes nothing (Q-4 a); the audit `changes` shape; `account_no` changed gives `{changed: true}` with no value.
  - Deactivate: `balance_not_zero` with the balance; `already_inactive`; at `0.0000` it succeeds and the ledger account row is byte-identical.
  - Reactivate: `already_active`; a ledger account deactivated meanwhile gives `account_inactive` with field `account_id`.
  - Delete: `has_movements` (as account, and as contra, from a raw leg); `has_postings`; success keeps the code reserved (create with the same code gives `code_in_use`), the ledger account is mappable again, and a second delete gives `not_live`.
  - Each refusal: no row change, no audit row.
  - **M7:** read the balance before the row lock, so the listener-order case (D2 shares the E1 helper) goes red.
  - Targeted: the four files, `tests/Feature/QaFinanceSourceRulesTest.php`, `tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D3: `GetFinancialAccount`, `ListFinancialAccounts`.** *(AC-32, AC-37.)* Read slices +2, allow-list rows. Masking for `view` alone, full values for `view` + `manage`; `balance_as_of`; page sizes 0, 201 and `"50"` refused, default 50; keyset over 5 accounts at size 2; a partial cursor gives `cursor_invalid`; each filter valid plus a case variant refused; soft-deleted excluded; order `code, id`; **one** balance statement per page (listener). **M8:** mask off, so the view-only row goes red.
  - Targeted: both files, `tests/Feature/QaFinanceSourceRulesTest.php`. Chunk D ends with lint, stan, deptrac.

### Chunk E: transfers (ends green; about 4 h)

- [x] **Step E1: `PostTransfer`.** *(AC-45 to AC-58 except `[ENGINE]`, AC-69, AC-72.)* Slice, action, slice list, allow-list (`legsOfTransferUnlocked`, `ledgerAccountsUnlocked`, `balanceUnlocked`, `numbersUnlocked`). `tests/Features/PostTransfer/PostTransferTest.php`:
  - AC-45 (the entry and its two lines compared whole; the line branch is the account's own; cross-branch accepted);
  - AC-46 (two legs compared whole, signed four decimals; from either leg the other leg, the transfer and the entry are reached; the view's fields);
  - AC-47 (each gate and account refusal unchanged with nothing written; a forced failure on the leg insert and on the audit write, through a throwing `AuditTrail` binding, leaves no entry, no leg, and `next_number` unchanged);
  - AC-48 ({open, soft_closed, closed} × {plain, `post_adjustment`});
  - AC-49 (source checked before destination: both inactive gives the error on `from_…`; a ledger account deactivated after mapping gives `account_inactive` from the service);
  - AC-50;
  - AC-51 to AC-53 (a replay after the period closed, after a deactivation, and after the balance fell; `"12.5"` and `"12.5000"`, `"x"` and `" x "` replay; each single difference gives `idempotency_conflict`; a reversed transfer replays with `reversed`; a replay issues **no** statement inside a transaction (listener: no `BEGIN`));
  - AC-54 stand-in seam (a spy `PostingService` decorator commits a competing transfer under the same id just before delegating: the loser returns a replay or a conflict, with no `QueryException`);
  - AC-55; AC-56 (an equal amount leaves `0.0000`; one cent over gives `insufficient_balance` with both strings; `allow_negative` true goes negative; the destination flag is not consulted);
  - AC-69 (petty cash funded and topped up by transfer; an overdraw refused).
  - **Construction of Ruling 9 on the stand-in** (listener plus `TransactionBeginning`): after `BEGIN` the first statements read `accounts` (ids ascending), then `financial_accounts` (ids ascending, also for B to A), then the `journal_lines` aggregate; no statement precedes the `accounts` reads inside the transaction; the replay and peek reads come before `BEGIN`.
  - **M9:** replay inside the transaction after the locks, so the deactivated-account replay row goes red. **M10:** descending lock order, so the order row goes red. **M11:** `>=` in the overdraft compare, so the equal-amount row goes red.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php`, `tests/Feature/QaJournalSourceRulesTest.php`, `../../packages/finance/tests/Journal/PostingServiceIdempotencyTest.php`.
- [x] **Step E2: `ReverseTransfer`.** *(AC-59 to AC-66 except `[ENGINE]`, AC-72.)* Slice, action, slice list, allow-list. `tests/Features/ReverseTransfer/ReverseTransferTest.php`:
  - AC-59 (one reversal entry with sides swapped; the original `reversed`; both legs `cancelled` with every other column unchanged and the reversal record set; no new leg; balances restored);
  - AC-60 (`transfer_not_found`; the identical request replays; a different date or reason gives `already_reversed`; never `idempotency_conflict`);
  - AC-61 (reason rules; `reversal_before_original` unchanged; the reason on the legs, in the entry description and in the audit row);
  - AC-62; AC-63 (each account state, source first; a ledger account deactivated gives the account refusal unchanged); AC-64 (the destination spent down, then `insufficient_balance`); AC-65 (raw `reconciled` leg);
  - AC-66 stand-in seam (the legs flip to `cancelled` between the outside look-up and the lock, giving a replay or `already_reversed`; the compare-and-set asserts 2 rows);
  - Ruling 8 step 9 (an entry reversed first through the T-033 contract with the same date and reason: `ReverseTransfer` flips the legs and writes one audit row).
  - **M12:** drop `status <> 'reconciled'` from the update guard **and** the AC-65 check, so the reconciled row goes red. **M13:** update the legs without the status guard, so the race seam row goes red.
  - Targeted: that file, `../../packages/finance/tests/Journal/PostingServiceReverseTest.php`, `tests/Feature/QaFinanceSourceRulesTest.php`.
- [x] **Step E3: `GetTransfer`, `ListTransfers`, matrix.** *(AC-67, AC-68, AC-70, AC-71, AC-74, AC-79.)* Read slices +2, allow-list rows.
  - Get: both legs signed, entry id and number; unknown gives `transfer_not_found`.
  - List: as D3, plus date filters inclusive, `status`, the account as source or destination, order `transfer_date DESC, transfer_id DESC`, no legs key.
  - `tests/Features/CashAuthorizationMatrixTest.php` (the `JournalAuthorizationMatrixTest` shape, 11 slices): without the key, `not_permitted` and **no** statement on any cash, journal, account or period table; a null actor and a soft-deleted employee refused; no key grants another, and none grants a `finance.journal.*` or `finance.periods.*` key.
  - AC-79: two tenants (`AccessTenantFixture` twice): create, transfer and read in one leaves the other's tables, sequence and balances unchanged; a source scan in F1 shows no query names a tenant or a database.
  - **M14:** `Authorize` after `transaction(`, so the matrix goes red.
  - Targeted: the three files, `tests/Feature/QaFinanceSourceRulesTest.php`, `tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step E4 (only if `ba` accepts Q-1): guard the manual reversal.** `FinanceRefusal::ReversalOwnedBySource`. `ReverseJournalEntryHandler` peeks `JournalRows::entryByIdUnlocked` after `Authorize` and before the transaction, and refuses `source_type = bank_transaction` (an unknown id falls through to the service, unchanged). Allow-list `'Features/ReverseJournalEntry/ReverseJournalEntryHandler.php' => ['entryByIdUnlocked']`. `ReverseJournalEntryTest` gains two cases (a transfer's entry refused and nothing written; an opening entry still reversible), additions only. The as-built text keeps its Q-1 sentence.
  - Targeted: `../../packages/finance/tests/Features/ReverseJournalEntry/ReverseJournalEntryTest.php`, `../../packages/finance/tests/Features/JournalAuthorizationMatrixTest.php`, `tests/Feature/QaFinanceSourceRulesTest.php`. Chunk E ends with lint, stan, deptrac.

### Chunk F: scans, engine, documents, close-out (about 3 h)

- [x] **Step F1: `QaCashSourceRulesTest` (host).** *(AC-77, AC-78, AC-79 static, Ruling 9 construction.)* Code only, through `SourceRules::codeOnly`. Its own helpers (prefix `qaCash`), calling nothing from another `Qa*SourceRulesTest`. **It names the directories it scans:** `packages/*/src`, `modules/*/src`, `modules/host/app`, `modules/host/database`. Every rule has a planted-file control in a fresh temporary directory:
  - (a) Writes to `financial_accounts` (builder chains on `table|from|into('financial_accounts')` with a write verb, raw `insert into`/`update`/`delete from`, and the split-chain form) occur only in `Cash/FinancialAccountWriter.php` and `004201`. Writes to `bank_transactions` occur only in `Cash/BankTransactionWriter.php` and `004202`. Anti-vacuity: the scan finds each writer's own statements.
  - (b) No file under `Cash/` or the eleven slices names `journal_entries`, `journal_lines` or `number_sequences`, or calls `->insert`/`->update` on them.
  - (c) No `float`, `(float)`, `floatval`, `round(`, `floor(`, `ceil(`, `number_format(` in `Cash/`, `Journal/LedgerReads.php` or the eleven slices (string literals blanked). The scan is scoped to these tokens, and its name says so.
  - (d) Outside `packages/finance/src` and the two T-042 migrations, no file names either table.
  - The only update in `BankTransactionWriter` sets exactly `status`, `reversal_entry_id`, `reversal_date`, `reversal_reason`, `reversed_at`, `reversed_by`, `updated_at`, and is guarded on status. No `delete` and no `deleted_at` on `bank_transactions` anywhere. `FinancialAccountWriter`'s update allow-list contains none of `code`, `type`, `account_id`, `branch_id`, `live_account_key`.
  - Locks: every terminal read in `FinancialAccountRows` and `BankTransactionRows` outside a method named `*Unlocked` chains a lock (the `qaFinanceUnlockedTerminalOffenders` construction, copied). Each of `PostTransferHandler`, `ReverseTransferHandler` and `ReactivateFinancialAccountHandler` calls `ledgerAccountsUnlocked` and `legsOfTransferUnlocked` (where used) **before** `->transaction(` in source order, and calls `anySharedLock` before `anyForUpdate` inside it.
  - No Finance query names a database or schema (`DB::connection(`, a dotted table name, `information_schema`).
  - Red-first controls: a scratch `table('bank_transactions')->update(` under `packages/organization/src`, and a scratch extra key `amount` in the writer's update. Both are deleted after.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php`, `tests/Feature/QaJournalSourceRulesTest.php`, `tests/Feature/QaVocabularyRenameSweepTest.php`.
- [x] **Step F2: `CashSchemaEngineTest`** (database `flexipos_t8test_t042_tenant`, created and dropped by **exact name** through `EngineDatabase`, never a `LIKE` sweep). Under ENGINE_HOLD only the "refuses to reach the engine" case runs. Every other case is written, tagged `[ENGINE]`, skipped with "ENGINE_HOLD (G-1)" and reported NOT VERIFIED (AC-82):
  - AC-31 (the unique `code` under the engine's collation, `cash-1` against `CASH-1`; `live_account_key`, sequential form);
  - AC-35 (`99999999999999.9999 + 0.0001`);
  - AC-38 (`EXPLAIN` uses the index; 200 000 lines, timed);
  - AC-54 (the loser path, sequential form);
  - AC-57 (session 1 holds the financial account X; session 2 times out at the same row, `innodb_lock_wait_timeout = 1`, A to B against B to A ascending);
  - the **snapshot rule** of Ruling 9 item 4 (session 1 begins; session 2 commits a line; session 1 locks then sums and sees it);
  - AC-58; AC-66; AC-76 (`(transfer_id, type)`; CHAR(26) `ascii_bin`; DECIMAL(18,4));
  - migrating twice is a no-op.
  - The deadlock-and-retry case is **not built** (it needs two processes; the T-033 reasoning). It is owed with FP-262.
  - Targeted: that file (one case runs).
- [x] **Step F3: documents** (`architect`). Apply section 9 verbatim (describe; never quote retired vocabulary). If E4 was not built, drop the Q-1 sentence and add the follow-up.
  - Targeted: `tests/Feature/QaVocabularyRenameSweepTest.php`, `tests/Feature/QaDocumentationAccuracyTest.php`.
- [ ] **Step F4: close-out.** The lead schedules the single full `composer check` from `modules/host` (counts and `test` seconds compared with T-033's DONE gate). Every `[ENGINE]` clause is reported NOT VERIFIED. *(AC-81, AC-82.)*

## Test strategy

- **Unit (pure):** `FinancialAccountContractsTest`, `MoneyTest`, `FinancialAccountInputTest`, `TransferInputTest`, `BankDetailsTest`.
- **Integration (stand-in through `AccessTenantFixture`):** `LedgerReadsTest`, `FinancialAccountRowsTest`, `DatabaseFinancialAccountsTest`, `FinancialAccountReferrersTest`, one file per slice, `CashAuthorizationMatrixTest`, `CashTenantSchemaTest`, `CashWidthsTest`, `CashMigrationsTest`. Every refusal asserts no financial-account change, no leg, no entry, no audit row and an unchanged `next_number`.
- **Static (host):** `QaCashSourceRulesTest`, `QaFinanceSourceRulesTest`, `QaJournalSourceRulesTest`, `TenantDecimalPrecisionTest`, deptrac.
- **Engine:** `CashSchemaEngineTest`, skipped under the hold, NOT VERIFIED.
- **Mutations:** M1 to M14 and S1, each in its step.
- Test cost (the T-033 Ruling 14 rule): pure datasets where possible, one fixture file per slice. A chunk that adds more than 10 % to the measured `test` step stops and reports to `lead`.

| ACs | Proved by |
|---|---|
| 1 | B1, deptrac |
| 2, 3, 4 | C2 |
| 5 to 23, 69 | B2, D1 (AC-10 also A2) |
| 24 to 29 | D2 |
| 30 | C3 |
| 31 | D1 seam; `[ENGINE]` F2 |
| 32, 37 | D3 |
| 33, 34, 35, 36 | C1, A2 (34); AC-35 large case `[ENGINE]` F2 (Q-2) |
| 38 | C1 stand-in plan; `[ENGINE]` F2 |
| 39 to 44 | B2, E1 |
| 45 to 56 | E1; AC-54 `[ENGINE]` F2 |
| 57, 58 | E1 construction, F1; `[ENGINE]` F2 |
| 59 to 65 | E2 |
| 66 | E2 seam; `[ENGINE]` F2 |
| 67, 68 | E3 |
| 70, 71, 74 | D1, E3 matrix |
| 72, 73 | D1, D2, E1, E2 |
| 75, 76 | A1, A2, A3; unique-key engine proofs F2 |
| 77, 78 | F1 |
| 79 | E3, F1 |
| 80 | B2 |
| 81 | section 8 |
| 82 | F2, F4 |

## Risks & rollback

1. **The snapshot rule is engine behaviour no stand-in can show** (Ruling 9 item 4). A future plain read added before L4 silently re-opens AC-57. The construction is guarded by the E1 listener test and the F1 scan. It is NOT VERIFIED until G-1.
2. **The overdraft guarantee covers T-042 writers only** (Q-3).
3. **Q-1 gap** until E4 lands: a manual reversal of a transfer's entry desyncs the legs.
4. **Stand-in divergence:** SQLite ignores locks, enforces no CHECK, and stores DECIMAL as REAL (Q-2). Replays and balances above 15 significant digits are engine-only.
5. **Deadlock against T-032 account admins** if any path takes a financial account before its ledger account. That is designed out and scanned in F1, and NOT VERIFIED.
6. **Cross-task edits** to DONE code: provider, registry, refusal enum, `Limits`, `Authorize` (additive), `ReverseJournalEntryHandler` (E4, only under Q-1), and the test lists of section 8.
7. **Catalogue renumbering at merge** (P-2): `IdempotencyKeysSchemaTest`, `.env.example` and the catalogue are regenerated after rebase, never hand-edited.

**Rollback:** every file is new except section 8's edits. The migrations are forward-only and have run on no tenant outside this branch, so rollback means abandoning the branch.

## 8. Edits to existing files and predicted red (complete at `2d7bb09`)

Every edit adds T-042's rows to an exact list (AC-81). None removes, skips or loosens an assertion. Anything red that is not in this table: stop and report to `architect`.

| # | File | Pinned today | Goes red because | Edit | Step |
|---|---|---|---|---|---|
| 1 | `modules/host/tests/Helpers.php` `tenantTreeTables()` (:521-610) | ends with the T-033 pair | two new tables | + `financial_accounts`, `bank_transactions` under a T-042 comment | A1 |
| 2 | `modules/host/tests/Feature/MigrationTreeDisciplineTest.php:152` | `toHaveCount(71)` | the count | 73, plus a T-042 comment line | A1 |
| 3 | `modules/host/tests/Feature/IdempotencyKeysSchemaTest.php:126-128` | 85 / `003304` / contract | the new top | measured (87) / `2026_11_17_004202_create_bank_transactions_table` / expand, plus a comment line | A1 |
| 4 | `modules/host/.env.example:73` | `85` | `SchemaCataloguePublishTest` requires it to equal the top | the measured top | A1 |
| 5 | `modules/host/database/catalogue/tenant_schema_versions.json` | top 85 | new files | `schema:publish --write-fixture` only | A1 |
| 6 | `modules/host/tests/Feature/TenantBaselineBuildsTest.php` FK list (:326-410) | T-033 rows | +9 keys | sorted in, under a T-042 comment: `bank_transactions.contra_financial_account_id -> financial_accounts.id`, `.created_by -> employees.id`, `.financial_account_id -> financial_accounts.id`, `.journal_entry_id -> journal_entries.id`, `.reversal_entry_id -> journal_entries.id`, `.reversed_by -> employees.id`; `financial_accounts.account_id -> accounts.id`, `.branch_id -> branches.id`, `.created_by -> employees.id` | A1 |
| 7 | same file, `branches`-referencing list (:519-540) | 14 tables | `financial_accounts.branch_id` | + `financial_accounts` | A1 |
| 8 | `modules/host/tests/Feature/TenantDecimalPrecisionTest.php` map (:155-156) | T-033 entries | the new decimal | `004202` → `[['amount', 18, 4]]` | A1 |
| 9 | `modules/host/tests/Feature/QaAccessCloseOutSweepsTest.php:155-157`, `QaAccessSchemaShapeTest.php:236-238` | `$t033` | two tables not excluded | `$t042 = ['financial_accounts', 'bank_transactions']`, added to the `array_diff` | A1 |
| 10 | `packages/finance/tests/Support/FinanceAuthorizeTest.php:48-62` and `:70-87` | "exactly the ten keys", two lists | +4 keys | fourteen, the title updated; the declaration-order list + `finance.cash.view`, `.manage`, `.transfer`, `.reverse`; the sorted list gains them sorted in; + two `allows()` cases | D1 |
| 11 | `packages/finance/src/Registry/FinancePermissions.php`, `FinanceAuditActions.php` | 10 keys, 17 actions | — | +4, +7 | D1 to E2 |
| 12 | `modules/host/tests/Feature/QaFinanceSourceRulesTest.php:40-53` slice lists | 15 write, 8 read | the scope case fails on unclassified slices | write + `CreateFinancialAccount`, `UpdateFinancialAccount`, `DeactivateFinancialAccount`, `ReactivateFinancialAccount`, `DeleteFinancialAccount`, `PostTransfer`, `ReverseTransfer`; read + `GetFinancialAccount`, `ListFinancialAccounts`, `GetTransfer`, `ListTransfers` | D1 to E3 |
| 13 | same file `QA_FINANCE_UNLOCKED_CALLERS` (:62-89) | 13 files | each new `*Unlocked` call | `Cash/DatabaseFinancialAccounts.php` ⇒ `byIdUnlocked`, `balanceUnlocked`; `Features/GetFinancialAccount/…Handler.php` ⇒ `byIdUnlocked`, `balanceUnlocked`; `Features/ListFinancialAccounts/…Handler.php` ⇒ `pageUnlocked`, `balancesUnlocked`; `Features/DeactivateFinancialAccount/…Handler.php` and `Features/UpdateFinancialAccount/…Handler.php` ⇒ `balanceUnlocked` (the plain read after the row lock, Ruling 9 item 4); `Features/ReactivateFinancialAccount/…Handler.php` ⇒ `ledgerAccountsUnlocked`; `Features/PostTransfer/…Handler.php` and `Features/ReverseTransfer/…Handler.php` ⇒ `legsOfTransferUnlocked`, `ledgerAccountsUnlocked`, `balanceUnlocked`, `numbersUnlocked`; `Features/GetTransfer/…Handler.php` ⇒ `legsOfTransferUnlocked`, `numbersUnlocked`; `Features/ListTransfers/…Handler.php` ⇒ `transfersPageUnlocked`; (E4) `Features/ReverseJournalEntry/ReverseJournalEntryHandler.php` ⇒ `entryByIdUnlocked`. Each with a one-line reason comment | C2 to E4 |
| 14 | `packages/finance/src/FinanceServiceProvider.php` | six binds; two declarer interfaces | — | + `FinancialAccounts` bind; + `DeclaresAccountReferrers`; docblock | C2, C3 |
| 15 | `packages/finance/src/Exceptions/FinanceRefusal.php` | 47 cases | — | +24 (+1 under E4) | B2, E4 |
| 16 | `packages/finance/src/Support/Limits.php`, `Authorize.php` | — | — | +6 constants; + `allows()` | A2, D1 |
| 17 | (E4 only) `packages/finance/src/Features/ReverseJournalEntry/ReverseJournalEntryHandler.php`, its test | — | — | Q-1 guard; +2 cases | E4 |
| 18 | `docs/database.md` §6.10; `docs/architecture.md` §3 | as built T-033 | — | section 9 | F3 |
| 19 | `modules/host/tests/Feature/JournalMigrationsTest.php` (added at F3; missed at `2d7bb09`, fact 24 read only its by-name application) | the AC-77 case pins the catalogue top to the T-033 contract file; the per-tenant run case expects jobs to that file's version | it follows the catalogue top, which T-042 raises by two | the top is the contract file's version `+ 2`, with a T-042 comment line; the run case expects `$set->highestVersion()`. No assertion is removed or loosened | A1 |

**Expected green with no edit** (run in the named steps): `SchemaCataloguePublishTest`, `ShippedTenantTreeTest`, `BranchForeignKeysContractRunTest`, `OwedAccountColumnsMigrationsTest`, `MigrationHelperAndImportRulesTest`, `QaDatetimePrecisionSourceTest`, `QaBranchIdFoldTest`, `VerticalSliceLayoutTest`, `QaAccessHttpSurfaceTest`, `AuditCatalogueTest`, `QaJournalSourceRulesTest`, `QaToolchainRegistryCoverageTest`, `FinanceAuthorizationMatrixTest`, `JournalAuthorizationMatrixTest`, `DatabasePeriodGateTest` (all three read `KEYS` dynamically), `FinanceEnumsTest`, `FinanceShapesTest`, `FinanceTenantSchemaTest` and `JournalTenantSchemaTest` (outbound keys only), the catalog and customers referrer tests, `OwedAccountReferrersEndToEndTest`, every `FakeUsagePorts` test, `CompleteSaleTest`, `OpenCashShiftTest` (no new sequence row).

**Scans the new files must satisfy** (they are not edited): `QaJournalSourceRulesTest` AC-63 (only `Journal/LedgerReads.php` names a journal table; Cash code names `journal_entry_id` only); "postable is the only account read in `Journal/`" (`LedgerReads` has no `accounts` property); `QaFinanceSourceRulesTest` AC-57 (the new referrer locks every count), "no write slice calls a terminal read" (all reads go through rows classes), FP-435 (`\z`, never `$/`), the no-route rule, AC-60 (T-042 names no `accounts` or `fiscal_*` `table(`); `QaVocabularyRenameSweepTest` (no retired token in any new file, plan or doc).

## 9. `docs/database.md` and `docs/architecture.md` as-built text (applied at F3, not now)

**9.1 `docs/database.md`, T-032 block, first paragraph, last sentence.** Replace "The journal was built afterwards by T-033 (see the T-033 block below); the balance, subledger, cash and bank tables are still unbuilt." with:

> The journal was built afterwards by T-033 and the cash and bank tables by T-042 (see the blocks below); the balance and subledger tables are still unbuilt.

**9.2 T-033 block, first paragraph, last sentence.** Replace "Nothing else of this section is built, and no module posts yet: the first callers arrive with FP-262." with:

> At T-033 nothing else of this section was built; T-042 has since added the cash and bank tables (see the T-042 block below). No document module posts yet: the first callers arrive with FP-262.

**9.3 New block, inserted after the T-033 block and before "### 6.11 Expenses":**

> #### As built (T-042)
>
> T-042 builds the two cash and bank tables of this section, `financial_accounts` and `bank_transactions` (tenant migrations `004201` and `004202`), a register of financial accounts in `packages/finance` (`Cash/`, seven write slices and four read slices, no HTTP route yet), transfers between two financial accounts posted through `PostingService`, and the read contract `FinancialAccounts`, published under `packages/contracts/src/Finance`. Four permission keys and seven audit actions come with it. No financial account is seeded, and nothing in Sales is linked to the new table yet: `payment_methods.financial_account_id` and `cash_movements.financial_account_id` stay unbuilt.
>
> **Balances are read from the ledger; the maintained balance column is not built.** The design row above lists `current_balance` as a maintained column with `opening_balance` beside it. Neither is built, on purpose (T-042 D-3), and this is a deliberate divergence from that row. A financial account's balance is the exact sum of debits minus credits over the journal lines on its mapped ledger account whose entry is not a draft, optionally up to and including a date. The database computes it in exact decimal, in one aggregate read over the `(account_id, entry_id)` index of `journal_lines`, and a page of accounts reads its balances in one grouped statement. Every module posts to the mapped ledger account directly, so a maintained column would need every posting path to update it and would drift the first time one did not. If a measured balance read is ever too slow, a projection that can be rebuilt from `journal_lines` is added by its own task (patterns section 5). An opening balance is an ordinary journal entry: `source_type = opening`, `source_id` the financial account's id, debit the mapped account and credit an equity account the caller names. It is posted only when the account is created, in the same transaction, and the journal's idempotency key makes it at most one per account.
>
> **Columns built and not built.** `financial_accounts` carries code, name, type, `account_id`, `branch_id`, the five bank detail columns (`bank_name`, `branch_name`, `account_no`, `iban`, `swift`), `is_active`, `allow_negative`, notes, `created_by`, the timestamps and the soft delete. Not built: `currency` (one company currency), `opening_balance` and `current_balance` (above), and `last_reconciled_at` and `last_statement_balance` (reconciliation, FP-290). `bank_transactions` carries the documented `financial_account_id`, `type`, `transaction_date`, signed `amount`, `reference`, `contra_financial_account_id`, `description`, `status`, `journal_entry_id` and `created_by`. It adds six columns of its own: `transfer_id`, and the reversal record `reversal_entry_id`, `reversal_date`, `reversal_reason`, `reversed_at`, `reversed_by`. Not built: `counterparty`, `currency`, `exchange_rate`, `payment_id`, `supplier_payment_id`, `expense_payment_id`, `cash_movement_id`, `reconciliation_id` and `cleared_date`; each owning task adds its column as an expand step. Only three financial account types are accepted (`cash_drawer`, `petty_cash`, `bank`), and only the two transfer movement types are written; the other documented values wait for their tasks.
>
> **One live holder per ledger account.** `financial_accounts.live_account_key` is a stored generated column, `CASE WHEN deleted_at IS NULL THEN account_id END`, with a unique index. A second live financial account on one ledger account collides; a soft-deleted holder yields NULL and coexists with its successor. `code` is unique across live and soft-deleted rows and is stored as upper-case ASCII, as for accounts. A financial account's code, type, ledger account and branch never change after creation. The ledger account must be a live, active, postable asset with subtype cash (for a cash drawer or petty cash) or bank (for a bank account). The financial account is registered as an account referrer (kind `financial_accounts.account_id`), so the chart's delete, deactivate, retype, subtype, control-type and header guards refuse while a live holder exists; a soft-deleted holder blocks deletion only. A recode keeps the chart's own rule: it is refused once the ledger account has postings, and a holder alone does not block it.
>
> **A transfer is two movements and one entry.** A transfer has no table and no number of its own. Its identity is the `transfer_id` the caller generates. It is recorded as a `transfer_out` movement on the source (negative amount) and a `transfer_in` movement on the destination (positive amount). Each names the other account as its contra account, and both carry the same `transfer_id` and the same `journal_entry_id`. `unique (transfer_id, type)` lets a transfer id hold at most one movement of each kind, and the journal's own key, `(bank_transaction, transfer_id, transfer)`, lets it hold one entry. From either movement, the other is found by `transfer_id` and the entry by `journal_entry_id`; from the entry, the movements are found by its `source_id`. Movements are created `pending`; `cleared` and `reconciled` belong to reconciliation (FP-290). A retried request with the same id and payload returns the stored transfer and writes nothing, even after its period has closed or an account was deactivated. The same id with a different payload is refused.
>
> **Reversal flips the movements and adds none.** A transfer is corrected only by reversal. The entry is reversed through `PostingService::reverse`, and both movements move from `pending` to `cancelled` in one compare-and-set update that also writes the reversal record. Their amounts, dates and links are unchanged, and no new movement is written, so reconciliation never sees a bank movement that did not happen. A `reconciled` movement refuses the reversal. That update is the only update to a movement row, nothing deletes one, and each table has one writer; a source scan (`QaCashSourceRulesTest`) enforces all three. A transfer's entry cannot be reversed through the manual journal reversal, which refuses entries whose source is a bank transaction, so the movements and the ledger cannot disagree.
>
> **The overdraft rule and the lock order.** A transfer out of an account with `allow_negative` false is refused when the amount exceeds its current balance over all dates. So is a reversal that would take the money back out of such an account. Inside one transaction a transfer takes its locks in this order:
>
> 1. The two mapped ledger accounts, shared, in ascending id order.
> 2. The two financial accounts, for update, in ascending id order.
> 3. The balance.
> 4. The posting contract's own locks (period, accounts, sequence).
> 5. The two movement inserts and the audit row.
>
> The ledger accounts come first because the chart's account handlers lock an account for update and then count its referrers, which reads `financial_accounts` under a shared lock; taking the financial account first would close a cycle with them. The movement inserts follow the posting because they carry its id. The keys they touch are already serialised by the financial-account locks and by the journal's key.
>
> The balance is a plain read made after the row locks, and the duplicate-request check runs before the transaction opens. Under repeatable read, a transaction's snapshot starts at its first plain read, so the balance sees every earlier transfer on the same account that committed while this one waited. A locking read of the ledger lines was rejected: it would hold a gap lock that a concurrent posting's line insert waits on, while that posting holds the journal sequence the transfer needs next. The rule therefore holds among T-042's own writers. A posting by another path to the same ledger account is not serialised with it, and a module that will spend from a financial account must lock it first. None of this is verified on a real engine while ENGINE_HOLD is set (`CashSchemaEngineTest`).
>
> **Bank details.** `account_no` and `iban` are returned masked (all but the last four characters; a value of four characters or fewer is masked whole) to a caller holding only `finance.cash.view`, and in full to one that also holds `finance.cash.manage`. These two and `swift` are never written to an audit row, a log line or an error message, and a change to them is audited by field name only. No IBAN or SWIFT checksum is verified.
>
> **Permissions and the contract.** `finance.cash.view`, `finance.cash.manage`, `finance.cash.transfer` and `finance.cash.reverse` are not branch-scoped and are not seeded into any role. Each handler checks its key before any read or transaction, and an opening balance also needs `finance.journal.post_manual`. Other modules read financial accounts only through `FinancialAccounts`: `byId`, `usable` (which takes a shared lock inside the caller's transaction and refuses an inactive or deleted account) and `balance`. Its snapshot carries no bank detail.

(If E4 is not built, the last sentence of the "Reversal" paragraph is replaced by: "The manual journal reversal does not yet refuse a transfer's entry; until it does, a transfer must be reversed only through its own operation (follow-up).")

**9.4 `docs/architecture.md` §3, Finance row.** Append after the T-033 sentence group:

> **As built (T-042):** cash and bank. Finance owns `financial_accounts` and `bank_transactions`: a register of tills, petty cash boxes and bank accounts, each bound to one ledger account, and transfers between them, posted through `PostingService` and corrected only by reversal. Other modules read them through `FinancialAccounts` (`Contracts\Finance`). Balances are read from the ledger, and none is stored.

## 9a. Built as (2026-11-29, `architect`, step F3)

Read at `99c8a5e` (chunks A to F2, on top of `e75bc21`) against this plan from `4844597`. Steps A0 to F3 are ticked, E4 included (Q-1 was accepted and built, so section 9.3 keeps its Q-1 sentence). F4, the full gate, is open. Nothing was run for this section: every line below was read in the code.

**Documents applied (F3).** Section 9.1, 9.2, 9.3 and 9.4, checked against `004201`, `004202` and the code. Two sentences of 9.3 were corrected before applying and are corrected above too: the referrer sentence (recode, see D-3 below) and the mask sentence (a value of four characters or fewer is masked whole, as `BankDetails::mask` does). The D-3 paragraph matches the code: no balance column exists in either migration, and every balance comes from `Journal/LedgerReads` summing non-draft `journal_lines`.

**Deviations, each verified in the code.**

| # | Planned | Built | Ruling |
|---|---|---|---|
| D-1 | `tests/Cash/MoneyTest.php` | `tests/Cash/CashMoneyTest.php` (unique basename rule) | Accepted |
| D-2 | 16 classes under `Cash/` | 7 more, all without I/O: `BodyKeys`, `FinancialAccountChanges`, `FinancialAccountDraft`, `FinancialAccountRefusals` (judges a locked row it is handed), `ReversalDraft`, `TransferDraft`, `TransferLegs` | Accepted |
| D-3 | AC-30: a holder blocks the recode | The recode keeps T-032's own rule: `AccountRules::recode` refuses `code_locked` once the ledger account has postings; a holder alone does not block it (`FinancialAccountReferrersTest`, the recode case). The other guards refuse on a live holder; a soft-deleted holder blocks deletion only | Accepted; no T-032 change. Recorded in `docs/database.md` |
| D-4 | Any bank detail on a non-bank type is `validation` | Refused only when non-blank after blank-to-null (create and update); clearing one on any type is accepted | Accepted (AC-12's blank-to-null applies first) |
| D-5 | Create view balance | `0.0000` or the opening amount, computed and not re-read (as Ruling 10 step 5 says) | Conforms; listed for the record |
| D-6 | Update: the id at Ruling 10 step (2), shape at (3) | `FinancialAccountInput::forUpdate` (immutable, unknown, empty, then each field's shape) runs before `Input::id` | Accepted: both are pure, no statement issued before either |
| D-7 | Reversal account refusals name their field | `not_found`, `not_live`, `inactive` on reversal name `transfer_id` as the field, with `context.financial_account_id` naming the account | Accepted: the reversal request has no account field |
| D-8 | ListTransfers summary rows | Carry no entry number (the number is read by `GetTransfer`; no number read per page) | Accepted |
| D-9 | `ReverseTransfer` Ruling 8 step 9, the catch-up path | The destination overdraft check runs before `reverse()`, so the catch-up (entry already reversed through the journal, legs still `pending`) is refused `insufficient_balance` when the destination does not allow negative and its balance, already restored by the earlier reversal, is below the amount. The catch-up test sets `allow_negative` true to pass. E4 makes the path unreachable through handlers; a direct `PostingService::reverse` caller can still reach it | **Fix, below** |

**Ruling on D-9: keep the order; skip the check when the entry is already reversed.**
- Do **not** move the overdraft check after `reverse()`. That would put a refusal after the posting contract holds the journal sequence row X and has written the reversal, and the balance read would then include the reversal's own lines, changing what AC-64's `context.balance` means.
- Fix for `dev`: in `ReverseTransferHandler::handle`, after the look-up and before `->transaction(`, peek the original entry with `JournalRows::entryByIdUnlocked($legs->entryId())` (the read E4 already uses). Pass `$alreadyReversed = status === JournalEntryStatus::Reversed->value` into the transaction, and run the destination overdraft check only when it is false. The peek stays at L0, so Ruling 9 item 4 (the first plain read inside the transaction is the balance) is untouched. It is safe because `reversed` is terminal: a peek that says reversed stays true, and the reversal then moves no money. A peek that says posted while another path reverses it before the lock gives at worst a retryable `insufficient_balance`, never wrong data.
- Allow-list row in `QA_FINANCE_UNLOCKED_CALLERS`: `ReverseTransferHandler.php` gains `entryByIdUnlocked`, with a one-line reason. `QaCashSourceRulesTest`'s "before `->transaction(`" rule should name it too.
- Test: in `ReverseTransferTest`, the catch-up case keeps `allow_negative` false and a destination whose balance after the journal reversal is below the amount, and expects both legs `cancelled` and one `transfer_reversed` audit row. The AC-64 case stays as it is. Mutation: drop the gate, and the new case goes red.
- Priority: small, and it should land before DONE (the review-fix round), because Ruling 8 step 9 is a stated guarantee. It does not block F4.

**Conformance with Rulings 7 to 10** (diff `4844597..99c8a5e`). Built as written: the check order and replay-before-state of Ruling 7 (authorize, `forPost`, plain replay, plain peek, then the transaction) and Ruling 8 (authorize, `forReverse`, plain look-up and replay, peek, transaction); L1 ledger accounts shared ascending, then L2 financial accounts `FOR UPDATE` ascending, judged source first, with the ledger account re-checked against the peek; legs `FOR UPDATE` and the AC-66 and AC-65 re-judgements; the balance as the first plain read after the locks in post, reverse, deactivate and update; the compare-and-set guarded on `cancelled` and `reconciled` and checked for 2 rows; create, reactivate and delete in Ruling 10 order. Not built exactly as written:
- R7 step 8: when `post()` refuses `idempotency_conflict` and no legs are found, the service's refusal is rethrown rather than a `RuntimeException`. A `replayed = true` with no legs still throws. Accept, or align in the review round; low.
- R8 step 6.4: the D-9 order above.
- R8 step 8: the returned view re-reads the legs `FOR UPDATE` and the entry numbers (plain) after the audit row. It comes after L4, so the snapshot rule is unaffected; noted only.
- R8 step 9: there is no separate `replayed` branch. The one path (compare-and-set, then audit) serves both cases, which is what the step asks for.

## 10. Follow-ups for `lead` (not built here)

- **FP-266:** lock the financial account before crediting its ledger account (Q-3).
- **Till linkage (D-17 follow-up):** add a referrer port for financial accounts in the `AccountReferrers` shape, which is what makes AC-29's `in_use` reachable (Q-5).
- **FP-xxx T-042 engine evidence:** every F2 case, the snapshot rule, and the deadlock-and-retry case (two processes), with FP-465 and FP-262.
- **If Q-1 is declined:** a row to guard the manual journal reversal against document-owned entries.
- **`ba`:** Q-1 to Q-5; widen AC-81's parenthetical to "each listed in plan section 8" (the T-033 F-22 precedent).

## Questions for the human

None. Q-1 to Q-5 are for `ba` (team mode), and none blocks chunk A.
