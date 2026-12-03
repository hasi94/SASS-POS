# Plan: T-049 Financial statements, read side (trial balance, general ledger, profit and loss, balance sheet)

**Revision 0.** Against spec `docs/specs/T-049-financial-statements.md` (AC-1 to AC-63) and decisions `docs/decisions/T-049-financial-statements.md` (D-1 to D-30). Backlog FP-268 (backend half). Branch `ai/T-049-financial-statements`, worktree `.claude/worktrees/statements`, tip `39e530d`. Gate directory `modules/host`.

Every fact below was read in this worktree at `39e530d`. Nothing was run except `ls`, `grep`, `find`, `wc`, `sed` and `git log`. The model for structure and depth is `docs/plans/T-046-expenses.md`.

---

## Spec problems for ba (route before the chunk named; the plan builds the most conservative reading)

None of these blocks chunks A to C. Each is a reading the plan builds; `ba` confirms or revises the spec and decisions before the chunk named.

- **SP-1 (AC-58, AC-16, D-21; a wording fix only, blocks nothing: the code leaves one way to build it). The journal statement cannot join the chart.** AC-58 says the reports read `journal_lines` joined to `journal_entries` "and the chart". Two existing source rules forbid that one statement: `QaJournalSourceRulesTest` AC-63 allows only `Journal/` (and the two journal read slices) to name a journal table, and its case "postable is the only account read in Journal/, and the journal never names the accounts table" forbids `Journal/` from naming `accounts`. AC-61 forbids loosening either. **Built:** the journal aggregate is grouped by `account_id` only (one statement, in `Journal/`), the chart is read by its own statement through `AccountRows` (in `Accounts/`), and types, sections and totals are assembled in exact decimal in PHP. AC-16 still holds: every figure of a report, totals included, comes from the one journal statement; the chart read only places rows. The journal statement runs **before** the chart read, so every account id it returns exists in the chart read (accounts are never hard-deleted and `journal_lines.account_id` has a foreign key); a missing id is corrupt data (`RuntimeException`), never a dropped row. **Recommendation:** reword AC-58 to "the reports read `journal_lines` joined to `journal_entries`, and the chart by its own read".
- **SP-2 (AC-14 against AC-15; before chunk D).** AC-14 says an inactive or deleted account with no counted line "appears only when `include_zero` is true"; AC-15 says `include_zero` adds "every live postable account, plus every inactive or deleted account that has a counted line". For a **deleted** account with no counted line the two disagree. **Built (AC-15, the narrower):** `include_zero = true` shows every live postable account (active or inactive) and every deleted account that has a counted line in the report's read; a deleted account with no counted line never appears. "Has a counted line in the report's read" means the journal statement returned a row for it (trial balance as at: lines up to the date; period: lines up to `to`; profit and loss: lines in either range; balance sheet: lines up to the date). **Recommendation:** align AC-14's last sentence with AC-15.
- **SP-3 (AC-9 against AC-17; before step D1).** AC-9 says "a required date that is absent is refused `invalid_date`"; AC-17 says a trial balance with neither mode is refused `validation`. **Built:** the mode is chosen by key presence first (AC-17, `validation`), then each date value is parsed (AC-9, `invalid_date`, a present `null` included). Field named: neither mode, `as_at`; `as_at` with `from` or `to`, the first of `from`, `to` present; only `from`, `to`; only `to`, `from`. **Recommendation:** add these names to AC-17.
- **SP-4 (AC-17 to AC-20, AC-56; before step D1). The trial balance's shape in each mode.** AC-56 requires every named key always present, but AC-18 (as at) and AC-20 (period) name different keys, and AC-20 does not say what `difference` is in period mode. **Built:** the response always carries `as_at`, `from`, `to` (null for the mode not asked), `branch_id`, `include_zero`, `paged` (false), `provisional`, `difference` and `is_balanced`; the as-at rows and totals carry the AC-18 keys, the period rows and totals the AC-20 keys (each mode's row shape is fixed). In period mode `difference` is `total_closing_debit` minus `total_closing_credit`, and `is_balanced` is AC-20's three-pair rule. **Recommendation:** state both in AC-18 and AC-20.
- **SP-5 (AC-36, AC-38, AC-42, AC-44, AC-56; before step D3). Figure key names.** The criteria do not name the key of a profit and loss row's figure without a comparison, a balance sheet row's figure, or where the two computed equity lines sit. **Built:** a profit and loss row, header and total carries `current` (and `comparison`, `change` with a comparison): the totals `total_revenue`, `total_cost_of_sales`, `gross_profit`, `total_operating_expenses`, `net_profit` are each an object of the same shape, so AC-38's "every row, header and total carries three figures" holds by construction; a balance sheet row carries `balance`; the balance sheet totals are plain strings; `current_year_result` and `prior_years_result` are top-level keys next to the `equity` row list (a screen prints them after the equity rows). **Recommendation:** name these keys in AC-36, AC-38, AC-42 and AC-44.
- **SP-6 (AC-29; before step D2). The cursor's number half.** AC-29 says `after_number` is 1 to 30 printable ASCII characters and does not say whether it is folded. Every allocated number is upper case. **Built:** `\A[\x20-\x7E]{1,30}\z`, then folded to upper case before use, so the stand-in's binary comparison and the engine's collation compare the same string (E-6 stays `[ENGINE]`). **Recommendation:** add "folded to upper case" to AC-29.
- **SP-7 (AC-28, E-6; follow-up, not blocking).** AC-28 relies on "the allocator's width is fixed". It is padded, not fixed: the sequence row has padding 6 and `str_pad` never truncates, so from the millionth entry the number grows to seven digits and two entries of **one date** straddling that point sort wrongly as strings. Unreachable for a shop in practice; recorded as risk 4 and proposed as a follow-up for `lead` (an order key that does not depend on the string's width), not built here.
- **SP-8 (AC-26; before step D2).** AC-26 lists `normal_balance` in the account header and AC-12 says the sign comes from the account's `type`. The stored `accounts.normal_balance` always equals the type's normal balance on data written by the handlers. **Built:** `normal_balance` is derived from the type (`AccountType::normalBalance()`), so the label and the sign used can never disagree on a corrupt row. **Recommendation:** add "derived from the type" to AC-26.

## 0. Preconditions, findings, rulings

### 0.1 Preconditions

- **P-1: `modules/host/vendor` may not exist in this worktree** (new worktree). `dev` runs `cd modules/host && "/e/xampp/php/php.exe" "/c/ProgramData/ComposerSetup/bin/composer.phar" install` before step A0. No `.env` either; T-043 QA measured nine env-only child-Pest failures without it (not this task's).
- **P-2: no migration.** The tenant catalogue top and `.env.example` are not touched (AC-57).
- **P-3: T-032, T-033, T-042, T-043 and T-046 are in this branch.** `Journal/LedgerReads`, the journal tables and indexes, the chart, the calendar, `Cash/BodyKeys`, `Support/Input`, `Support/Authorize` and the permission registry are present.

### 0.2 Facts measured against the code (`39e530d`)

| # | Fact | Evidence | Effect |
|---|---|---|---|
| 1 | Only `Journal/`, `Features/GetJournalEntry/` and `Features/ListJournalEntries/` may name `journal_entries` or `journal_lines` | `QaJournalSourceRulesTest.php:446-462` | The new aggregate reads live in `Journal/StatementReads.php` (new file) |
| 2 | `Journal/` never names the `accounts` table and calls no chart method but `postable` | `QaJournalSourceRulesTest.php:521-544` | No join to the chart in the journal statement (SP-1); `StatementReads` has no `accounts` property |
| 3 | No float cast, type, `round`, `floor`, `ceil`, `fdiv`, `floatval` in `Journal/` | `QaJournalSourceRulesTest.php:563-568` | Holds for the new file by construction |
| 4 | `LedgerReads` is the one journal reader the cash rules name (`qaCashOwnFiles`, AC-78 b) | `QaCashSourceRulesTest.php:177, 681` | `LedgerReads` is **not edited**; the new reads go in a new class so the cash scan's scope is unchanged |
| 5 | Every Finance slice must be classified read or write, and every file that calls a `*Unlocked` method must be on `QA_FINANCE_UNLOCKED_CALLERS` with the exact methods, every read slice's handler included | `QaFinanceSourceRulesTest.php:58-68, 80-178, 517-541, 609-624` | Four read slices and four allow-list rows (section 8 rows 4, 5) |
| 6 | Outside `Accounts/AccountRows.php` and `Periods/PeriodRows.php`, no Finance file builds a query on `accounts`, `fiscal_years`, `fiscal_periods` (the rows classes own them); those two lock every terminal read outside a `*Unlocked` method | `QaFinanceSourceRulesTest.php:578-589`, class docblocks | Three new plain reads, each named `*Unlocked`: `AccountRows::everyAccountUnlocked`, `PeriodRows::periodsTouchingUnlocked`, `PeriodRows::yearCoveringUnlocked` |
| 7 | `AccountRows::byIdUnlocked` reads an account of any liveness | `Accounts/AccountRows.php` | The general ledger's account look-up reuses it (AC-25: inactive and deleted accepted) |
| 8 | `Cash/BodyKeys::only` refuses `unknown_field` naming every offender (field = first, `context.fields` = all); `Support/Fields::only` refuses `validation` | `Cash/BodyKeys.php`, `Support/Fields.php` | The reports use `BodyKeys` (AC-8 says `unknown_field`), as the expense inputs already do |
| 9 | `Input::date` is a strict `Y-m-d` with `checkdate`; the year range is the caller's | `Support/Input.php:160-172` | `StatementInput::date` adds 2000-01-01 to 2099-12-31 (D-18) |
| 10 | `Input::flag` refuses anything but a JSON boolean with `validation` | `Support/Input.php:128-135` | `include_zero` (AC-15) |
| 11 | `FinanceRefusal` has `validation`, `invalid_date`, `not_permitted`, `page_size_invalid`, `cursor_invalid`, `account_not_found`, `unknown_field`, `invalid_branch`; it lacks `invalid_range`, `range_too_large`, `account_not_postable`, `branch_filter_not_supported` | `Exceptions/FinanceRefusal.php` | +4 cases (AC-62). `account_not_postable` is also `AccountRefusal::AccountNotPostable` in contracts, same string and meaning (the `EntryNotFound` precedent). No test pins the case count |
| 12 | `FinancePermissions::KEYS` holds 23 keys, pinned in `FinanceAuthorizeTest.php:48-81` (declaration order) and `:83-113` (sorted); every matrix test reads `KEYS` dynamically | files | Two list edits plus one new case (section 8 row 3) |
| 13 | `PostingService::post` refuses only `reversal` as a source type | `Journal/PostingInput.php:181-191` | The `year_close` fixture (AC-37, AC-46) is posted through the service, and its reversal through `reverse` |
| 14 | The journal number is `JE-` plus the counter padded to 6 (`str_pad`, no truncation) | `packages/organization/src/Numbering/DatabaseDocumentNumbers.php:94`, migration `003303` | SP-7, risk 4 |
| 15 | Indexes: entries `(entry_date, number)`, `(period_id, status)`, unique `number`; lines unique `(entry_id, line_no)`, `(account_id, entry_id)`; accounts `parent_id`, `path`, `type`; periods unique `start_date` | the four migrations | AC-57: nothing added |
| 16 | `cashCompiled()` compiles a callable's statements with MySQL's grammar under `pretend` | `tests/Support/cash-fixture.php:103-118` | The engine SQL shape of every new read is asserted on the stand-in (no lock clause, one grouped statement) |
| 17 | `toolchainGroupFiles()` is `modules/host/tests/Helpers.php:57-86` | file | No new test spawns a child process; none is registered |
| 18 | `config('finance.page_size')` 50 and `config('finance.max_page_size')` 200 | `modules/host/config/finance.php:28-30` | The general ledger's page size (AC-29) |
| 19 | `FinanceSchemaEngineTest.php` holds the hold-refusal case and the `financeEngine*` helpers on the database `flexipos_t8test_t032_tenant` | `modules/host/tests/Engine/FinanceSchemaEngineTest.php:81-83, 274-276` | The `[ENGINE]` cases are appended there (AC-63), each skipped under the hold |

### 0.3 Answers to the spec's architect questions

- **Names and placement (assumption 2, D-21): confirmed.** Four read slices `Features/GetTrialBalance`, `Features/GetGeneralLedger`, `Features/GetProfitAndLoss`, `Features/GetBalanceSheet`. One journal read class `Journal/StatementReads.php` beside `LedgerReads`. The pure assembly in a new namespace `Flexipos\Finance\Statements` (`packages/finance/src/Statements/`), which names no table and reads nothing.
- **One shared read class: yes** for the journal (`StatementReads`, three methods); the chart and calendar reads go through their own rows classes (fact 6).
- **No projection, no migration, no route (D-1, D-25): confirmed** against the code (facts 1, 15; `QaFinanceSourceRulesTest` no-route rule).

### 0.4 Rulings

#### Ruling 1: the layers and who may name what

| Layer | Path | Names a table? | Reads? |
|---|---|---|---|
| Slices | `Features/Get{TrialBalance,GeneralLedger,ProfitAndLoss,BalanceSheet}/` | no | calls the three rows classes' `*Unlocked` methods |
| Journal reads | `Journal/StatementReads.php` (new) | `journal_lines`, `journal_entries` only | three grouped plain reads |
| Chart and calendar reads | `Accounts/AccountRows.php`, `Periods/PeriodRows.php` (edited, +3 methods) | their own tables | plain reads named `*Unlocked` |
| Pure assembly | `Statements/*.php` (new) | no | nothing: no connection, no container, no clock |

The handler is the only place the reads meet: it validates every field, then calls the reads in a fixed order, then hands plain arrays of strings to `Statements/` and returns a typed result. Deptrac: every new class is under `Flexipos\Finance\`, imports only Finance, `Flexipos\Contracts\Finance`, Illuminate and `Brick\Math`; no new layer, no new edge, no exemption (0 violations expected; run in every chunk's last step).

#### Ruling 2: the statements, their exact shape, and the budget per report

Common to every journal statement: `journal_lines as l inner join journal_entries as e on e.id = l.entry_id`, `e.status <> ?` bound to the draft status value (AC-1), dates compared on `e.entry_date` only (AC-2, AC-3), the optional branch condition `coalesce(l.branch_id, e.branch_id) = ?` (AC-10, D-8) with the id folded to upper case by the input parser. Every amount column is summed by the database (`sum(l.debit)` or `sum(case when … then l.debit else 0 end)`), wrapped in `coalesce(…, 0)`, never cast; no lock clause, no transaction (AC-53).

**R2.1 `StatementReads::positionSumsUnlocked(?string $split, string $upTo, ?string $branchId): array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>`** (trial balance in both modes, balance sheet). Keyed by account id, four-decimal strings.

```sql
select l.account_id as ledger_account_id,
       coalesce(sum(case when e.entry_date <  ? then l.debit  else 0 end), 0) as opening_debit,
       coalesce(sum(case when e.entry_date <  ? then l.credit else 0 end), 0) as opening_credit,
       coalesce(sum(case when e.entry_date >= ? then l.debit  else 0 end), 0) as movement_debit,
       coalesce(sum(case when e.entry_date >= ? then l.credit else 0 end), 0) as movement_credit
from journal_lines as l
inner join journal_entries as e on e.id = l.entry_id
where e.status <> ? and e.entry_date <= ?
  [and coalesce(l.branch_id, e.branch_id) = ?]
group by l.account_id
```

With `$split = null` the two opening columns are the literal `0` and the movement columns are plain `coalesce(sum(l.debit), 0)` and `coalesce(sum(l.credit), 0)`. Trial balance as at: `(null, as_at)`. Trial balance for a period: `(from, to)`: opening is "before `from`", movement is "`from` to `to`", closing = opening + movement. Balance sheet: `(year.start_date, as_at)` when a fiscal year contains `as_at`, else `(null, as_at)`; opening is then the prior years and movement the current year.

**R2.2 `StatementReads::profitSumsUnlocked(list<array{0: string, 1: string}> $ranges, ?string $branchId): array<string, list<array{debit: string, credit: string}>>`** (profit and loss; one or two ranges, main first). Entries of source type `year_close`, and every entry whose `reversal_of_id` names one, are excluded (AC-37, D-13); nothing else is.

```sql
select l.account_id as ledger_account_id,
       coalesce(sum(case when e.entry_date between ? and ? then l.debit  else 0 end), 0) as debit_0,
       coalesce(sum(case when e.entry_date between ? and ? then l.credit else 0 end), 0) as credit_0
       [, the same two columns over the comparison range as debit_1, credit_1]
from journal_lines as l
inner join journal_entries as e on e.id = l.entry_id
left join journal_entries as o on o.id = e.reversal_of_id
where e.status <> ?
  and ((e.entry_date between ? and ?) [or (e.entry_date between ? and ?)])
  and e.source_type <> ?
  and (o.id is null or o.source_type <> ?)
  [and coalesce(l.branch_id, e.branch_id) = ?]
group by l.account_id
```

The source type is bound from `JournalSourceType::YearClose->value`, never written as a literal. Rows of every account type come back (no join to the chart, SP-1); the assembler keeps revenue and expense accounts only (AC-34). Overlapping ranges (D-26): each column has its own `case`, so a line in both ranges counts once in each column.

**R2.3 `StatementReads::ledgerPageUnlocked(string $accountId, string $from, string $to, ?string $branchId, ?array $cursor, int $limit): array{sums: array<string, string>, rows: list<object>}`** (general ledger). **One statement** returns the six sums and the page together, so the page and the balance before it share one read view on the engine without a transaction (AC-16, E-3): an aggregate derived table `s` (always exactly one row) left-joined to the page derived table `p` on `1 = 1`.

```sql
select s.opening_debit, s.opening_credit, s.range_debit, s.range_credit, s.before_debit, s.before_credit,
       p.entry_id, p.entry_number, p.entry_date, p.entry_status, p.source_type, p.source_id,
       p.reversal_of_id, p.reversed_by_id, p.entry_description, p.line_no, p.memo, p.branch_id, p.debit, p.credit
from (
    select coalesce(sum(case when e.entry_date <  ? then l.debit  else 0 end), 0) as opening_debit,
           coalesce(sum(case when e.entry_date <  ? then l.credit else 0 end), 0) as opening_credit,
           coalesce(sum(case when e.entry_date >= ? then l.debit  else 0 end), 0) as range_debit,
           coalesce(sum(case when e.entry_date >= ? then l.credit else 0 end), 0) as range_credit,
           coalesce(sum(case when e.entry_date >= ? and <at-or-before-cursor> then l.debit  else 0 end), 0) as before_debit,
           coalesce(sum(case when e.entry_date >= ? and <at-or-before-cursor> then l.credit else 0 end), 0) as before_credit
    from journal_lines as l
    inner join journal_entries as e on e.id = l.entry_id
    where l.account_id = ? and e.status <> ? and e.entry_date <= ?
      [and coalesce(l.branch_id, e.branch_id) = ?]
) as s
left join (
    select e.id as entry_id, e.number as entry_number, e.entry_date, e.status as entry_status,
           e.source_type, e.source_id, e.reversal_of_id, e.reversed_by_id, e.description as entry_description,
           l.line_no, l.memo, coalesce(l.branch_id, e.branch_id) as branch_id, l.debit, l.credit
    from journal_lines as l
    inner join journal_entries as e on e.id = l.entry_id
    where l.account_id = ? and e.status <> ? and e.entry_date between ? and ?
      [and coalesce(l.branch_id, e.branch_id) = ?]
      [and <after-cursor>]
    order by e.entry_date, e.number, l.line_no
    limit ?
) as p on 1 = 1
order by p.entry_date, p.entry_number, p.line_no
```

- `<after-cursor>`: `(e.entry_date > ? or (e.entry_date = ? and e.number > ?) or (e.entry_date = ? and e.number = ? and l.line_no > ?))`. `<at-or-before-cursor>`: the same with `<`, `<` and `<=`. With no cursor the two `before_*` columns are the literal `0` and `<after-cursor>` is absent.
- `$limit` is `page_size + 1`: the extra row says whether more remain and is dropped.
- An empty page is the one `s` row with every `p` column null, read as "no rows" (AC-30).
- The columns are exactly AC-27's; the poster, creator, fingerprint, posting time and the six other dimensions are never selected (AC-55, D-30).
- A cursor before `from` gives `before_* = 0` and the whole range; a cursor at or after the last row gives `before_*` = the range sums and an empty page (AC-29).
- Built with the query builder (`fromSub`, `leftJoinSub`, the join condition as `whereRaw('1 = 1')` on the join clause); step C3 checks the compiled text on both grammars.

**R2.4 The chart and calendar reads.**

- `AccountRows::everyAccountUnlocked(): list<object>`: every row, live and soft-deleted, `order by code, id`.
- `PeriodRows::periodsTouchingUnlocked(list<array{0: string, 1: string}> $ranges): list<object>`: `select * from fiscal_periods where (start_date <= ? and end_date >= ?) [or (start_date <= ? and end_date >= ?)] order by start_date`. An as-at report passes `[[d, d]]`, which finds the one period containing `d` (AC-3).
- `PeriodRows::yearCoveringUnlocked(string $date): ?object`: `select * from fiscal_years where start_date <= ? and end_date >= ? limit 1`, whatever its status (AC-44).
- The general ledger's account: the existing `AccountRows::byIdUnlocked` (any liveness, fact 7).

**R2.5 Order and budget.** The permission look-up is not counted (AC-16). A refusal before the reads makes **zero** Finance statements.

| Report | The report's own statements, in order | Count | Ceiling |
|---|---|---|---|
| Trial balance (either mode) | `positionSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked` | 3 | 6 |
| General ledger | `byIdUnlocked` (AC-25: before any line), `ledgerPageUnlocked`, `periodsTouchingUnlocked` | 3 (1 when the account is refused) | 6 |
| Profit and loss | `profitSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked` (both ranges in one statement) | 3 | 6 |
| Balance sheet | `yearCoveringUnlocked` (fixes the split), `positionSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked` | 4 | 6 |

The journal statement comes before the chart read (SP-1). No count depends on the number of accounts, entries or lines: the step D tests run each report on the sample ledger and again after adding 40 accounts and 60 entries, and assert the same count (AC-16, AC-23).

#### Ruling 3: exact decimals, on the stand-in and on the engine

- **The database sums, PHP does the rest exactly.** Every sum is made by the statement; every later step (net, natural sign, opening plus movement, header subtotal, section total, gross and net profit, difference, change, result lines, running balance) is `Brick\Math\BigDecimal` arithmetic on strings, and every output goes through `Journal\Amounts::format` (four places, `RoundingMode::Unnecessary`, so a value that would need adjusting throws rather than rounds). A stored sum is read through `Journal\Amounts::fromStored`, as `LedgerReads` does. Nothing is divided (AC-4).
- **Negative zero cannot appear.** `BigDecimal` has no signed zero; a pure test pins `zero()->negated()`, `1.5000 - 1.5000` and a driver string `-0.0000` read back, each `0.0000`.
- **On the engine** a `DECIMAL` sum comes back as a string, exact at any width (`SUM` over `DECIMAL(18,4)` widens the precision; `COALESCE(…, 0)` and `CASE … ELSE 0` keep the decimal type). That is E-4: `[ENGINE]`, NOT VERIFIED.
- **On the SQLite stand-in** a `DECIMAL` is stored with numeric affinity (an integral amount as an integer, any other as a binary double) and `SUM` returns an integer or a double; `fromStored` formats a double with `%.4F`, exact while the sum stays within about 15 significant digits. How the tests stay honest:
  1. Every stand-in test keeps its sums under 15 significant digits (the sample ledger's largest total is 22000.0000).
  2. A stand-in "decimal honesty" case (step C2) posts amounts that are **not** exact binary fractions (`0.1000`, `0.2000`, `0.0003`, ten lines of `0.0001`, `1234567.8901`) and asserts the exact strings, so a plain string cast or a float addition in PHP goes red (mutation M9).
  3. The PHP half is proven exact at full width by **pure** tests that feed the assembler the strings the engine would return: `99999999999999.9999` and `0.0001` on one account, three such accounts under one header, a difference of two wide totals, a wide change. Exact, unrounded, no exponent (AC-4 PHP half).
  4. `cashCompiled()` (fact 16) shows the MySQL text of every journal statement: a plain `sum(` over the column, no `cast(`, no lock clause.
  5. What stays `[ENGINE]`: the database's own wide sum (E-4) and the isolation of one statement (E-3).

#### Ruling 4: the order of checks (AC-6, AC-7, D-29)

Each handler's first statement is `Authorize::require($actorId, FinancePermissions::REPORTS_VIEW)`; the body is a plain `array` and nothing of it is parsed before that. Then, in this order, each refusal naming its field:

- **Trial balance:** unknown keys (allowed `as_at`, `from`, `to`, `branch_id`, `include_zero`) → mode (SP-3, `validation`) → `as_at`, or `from` then `to` (`invalid_date`) → range (`invalid_range` naming `from`, then `range_too_large` naming `to`) → `branch_id` (`invalid_branch`) → `include_zero` (`validation`) → reads.
- **General ledger:** unknown keys (allowed `account_id`, `from`, `to`, `branch_id`, `page_size`, `after_entry_date`, `after_number`, `after_line_no`) → `account_id` (`validation`) → `from` → `to` → range → `branch_id` → `page_size` (`page_size_invalid`) → cursor (`cursor_invalid`) → `byIdUnlocked`: none is `account_not_found`, a header is `account_not_postable`, both naming `account_id` → the page.
- **Profit and loss:** unknown keys (allowed `from`, `to`, `compare_from`, `compare_to`, `branch_id`, `include_zero`) → `from` → `to` → range → comparison pair (one without the other: `validation` naming the missing one) → `compare_from` → `compare_to` → comparison range (`invalid_range` naming `compare_from`, `range_too_large` naming `compare_to`) → `branch_id` → `include_zero` → reads.
- **Balance sheet:** unknown keys (allowed `as_at`, `include_zero`, and `branch_id` only so that it reaches the next check) → `branch_id` present, whatever its value: `branch_filter_not_supported` naming `branch_id` → `as_at` → `include_zero` → reads.

Shared rules (`Statements/StatementInput`):

- A date is `Input::date`, then `2000-01-01 <= d <= 2099-12-31` (string comparison of two strict dates), else `invalid_date`; a required date that is absent is `invalid_date`; no date defaults.
- The range length is `diff()->days + 1` between two `DateTimeImmutable` in UTC (an integer), refused above 3660 with context `{days, max}` (counts only, AC-55).
- `branch_id` absent: no filter. Present: `Input::id`'s shape, else `invalid_branch` (null, empty string and a number included).
- `page_size` absent: `config('finance.page_size')`. Present: an `int` from 1 to `config('finance.max_page_size')`, else `page_size_invalid` (a present null, `"10"` and a float refused; never clamped).
- Cursor: all three of `after_entry_date`, `after_number`, `after_line_no`, or none. `after_entry_date` a strict date; `after_number` `\A[\x20-\x7E]{1,30}\z`, folded upper (SP-6); `after_line_no` an `int` from 1 to `Limits::MAX_LINES`. Anything else `cursor_invalid` naming `cursor`.
- Every id is folded upper before use.

#### Ruling 5: the assembly (pure, `Statements/`)

- **Natural sign** (AC-12): `NaturalSign::of(AccountType, BigDecimal $debit, BigDecimal $credit)`: debit − credit for asset and expense, credit − debit for liability, equity and revenue, from the account's `type` only.
- **Trial balance columns** (AC-18, AC-20): net = debit − credit, positive to the debit column, negative (negated) to the credit column, zero to both as `0.0000`; movement columns are the gross sums. Flat rows by `code`, then `id`: every account the journal statement returned, plus (with `include_zero`) every live postable account (SP-2). Totals are the column sums; `difference` and `is_balanced` per SP-4; `is_balanced = null` under a branch filter (AC-11).
- **The tree** (AC-13, D-15): `ChartTree` from `everyAccountUnlocked()`. Children of one parent by `code`, then `id`, depth-first. An account whose `parent_id` names no row in the read is a root (corrupt fixtures only; no line is dropped). Rows carry AC-13's keys, `depth` as stored.
- **Sections and subtotals** (AC-34, AC-36, AC-42): a section is a predicate on an account: `revenue` (type revenue), `cost_of_sales` (type expense, subtype `cogs`), `operating_expenses` (type expense, any other subtype or none), `assets`, `liabilities`, `equity` (by type). A postable row is shown when it is in the section and not all zero, or when `include_zero` admits it (SP-2). A header is shown in a section when a descendant is shown there; its figure is the exact sum of every account beneath it in that section (zero accounts add zero, so it equals the sum of the shown ones), plus its own lines if a corrupt header carries any. A section total is the sum of its top-level shown rows.
- **Profit and loss** (AC-34 to AC-40): figures from R2.2; `gross_profit = total_revenue − total_cost_of_sales`; `net_profit = gross_profit − total_operating_expenses`; with a comparison each figure is `{current, comparison, change}`, `change = current − comparison` (SP-5).
- **Balance sheet** (AC-42 to AC-47, D-14), from R2.1's two buckets:
  - an asset, liability or equity account's `balance` = natural sign of (opening + movement), the whole history up to `as_at`;
  - `prior_years_result` = Σ over every revenue and expense account of (credit − debit) in the **opening** bucket (lines before the year's `start_date`); `current_year_result` = the same over the **movement** bucket (`start_date` to `as_at`); every source type counted, `year_close` included (AC-44);
  - no fiscal year contains `as_at`: split `null`, `fiscal_year_id = null`, `current_year_result = null`, `prior_years_result` = the result over the movement bucket, which is then everything up to `as_at`;
  - `total_equity` = Σ equity balances + `prior_years_result` + (`current_year_result` or zero); `total_liabilities_and_equity` = `total_liabilities` + `total_equity`; `difference` = `total_assets` − `total_liabilities_and_equity`; `is_balanced` = `difference` is zero (AC-43: never refused, never plugged);
  - a later closing entry does not double count (AC-46): it debits revenue and credits retained earnings by one amount, moving value from the result lines into an equity account inside `total_equity`.
- **Provisional** (AC-3): `Provisional::of(list<object> $periods)`: none `null`; every status `closed` `false`; else `true`.
- **General ledger** (AC-26 to AC-32): `opening_balance` = natural(opening sums); `total_debit`, `total_credit` = range sums; `closing_balance` = opening + natural(range sums); the page's first running balance starts at opening + natural(before sums) and each row adds natural(its debit, its credit); `next_after_entry_date`, `next_after_number`, `next_after_line_no` from the last kept row when the extra row exists, all null otherwise.

#### Ruling 6: the results (AC-56)

Each handler returns a `final readonly` result in its slice (`GetTrialBalanceResult`, `GetGeneralLedgerResult`, `GetProfitAndLossResult`, `GetBalanceSheetResult`) built from row classes in `Statements/` (`TrialBalanceRow`, `StatementRow`, `GeneralLedgerRow`, `LedgerAccount`). Each has `toArray(): array` with the criteria's lower snake_case keys in a fixed order, every key always present (an empty section is `[]`). Rows are built field by field from the read objects; no database row leaves a handler. Nothing depends on the clock or a random value (AC-5).

---

## Approach summary

1. Four read slices in Finance (`GetTrialBalance`, `GetGeneralLedger`, `GetProfitAndLoss`, `GetBalanceSheet`), each checking the new key `finance.reports.view` first, then every field in a fixed order, before any statement.
2. Each report reads the journal **once**, in one grouped statement in a new `Journal/StatementReads` class (only the journal names its tables), so every figure and total of one answer comes from one read; the chart and the calendar are read by their own rows classes.
3. The general ledger's page and its balance before the page are one statement (an aggregate joined to the page), keyset-paged on `(entry_date, number, line_no)`; the running balance is computed by the server from that aggregate, never from the client.
4. The database sums; PHP subtracts, signs, subtotals and formats with exact big-decimal arithmetic; nothing is divided, rounded or stored.
5. The balance sheet carries the unclosed result into equity as a current-year and a prior-years line, split at the start of the fiscal year containing the date; the profit and loss ignores year-end closing entries so a later closing task changes no report.
6. Four new refusal codes, one new key, three new plain reads on the chart and calendar rows classes; no migration, no route, no projection, no audit row, no lock, no transaction.
7. A shared sample-ledger fixture proves every worked example of the spec; a source scan, a statement counter, compiled engine SQL and held engine cases cover what the stand-in cannot.

## Alternatives rejected

- **A projection (`account_balances`) or a cached statement:** no measurement exists (D-1, patterns section 5); it would add a second write path to every posting.
- **Joining the chart in the journal statement:** two existing source rules forbid it (SP-1); a type filter in SQL saves nothing the PHP filter does not.
- **Extending `LedgerReads`:** it is the one journal reader the cash source rules scope by name (fact 4); a new class keeps their scope unchanged.
- **Two general ledger statements (sums, then page):** without a transaction they are two read views, which breaks AC-16; a read-only transaction is forbidden (AC-53, AC-59).
- **One statement per account, or a recursive query for header subtotals:** the statement count would grow with the chart (AC-16); the tree is bounded by the chart and built in PHP.
- **Folding the provisional flag or the fiscal year into the journal statement:** they are calendar facts, read by the calendar's own rows class (fact 6).
- **A previous-period shortcut or percentage change:** out of scope (D-12, D-26).

## Files to change / create

`dev` writes every file except the documents of step F3; `Qa*` files are `qa`-accountable; section 8 lists every edit to an existing file.

### `packages/finance/src` (namespace `Flexipos\Finance\…`)

| Path | Namespace | What |
|---|---|---|
| `Journal/StatementReads.php` (new) | `Flexipos\Finance\Journal` | R2.1 to R2.3: three `*Unlocked` grouped reads; `class` (not final, so a test can count or fault it) taking `TenantConnection` |
| `Accounts/AccountRows.php` (edit) | `Flexipos\Finance\Accounts` | + `everyAccountUnlocked()` (R2.4) |
| `Periods/PeriodRows.php` (edit) | `Flexipos\Finance\Periods` | + `periodsTouchingUnlocked()`, `yearCoveringUnlocked()` (R2.4) |
| `Statements/StatementInput.php` (new) | `Flexipos\Finance\Statements` | Ruling 4 parsers: `keys`, `date`, `range`, `branch`, `includeZero`, `pageSize`, `cursor`; constants `MIN_DATE`, `MAX_DATE`, `MAX_RANGE_DAYS = 3660` |
| `Statements/NaturalSign.php`, `Statements/Figures.php` (new) | same | natural sign; stored-sum reading, net, column placement, exact sums (Ruling 3, 5) |
| `Statements/ChartTree.php` (new) | same | depth-first tree, section predicates, header subtotals, zero rules (Ruling 5) |
| `Statements/Provisional.php` (new) | same | AC-3 |
| `Statements/TrialBalanceRow.php`, `StatementRow.php`, `GeneralLedgerRow.php`, `LedgerAccount.php` (new) | same | typed rows with `toArray()` (Ruling 6) |
| `Features/GetTrialBalance/{GetTrialBalance, GetTrialBalanceHandler, GetTrialBalanceResult}.php` (new) | `Flexipos\Finance\Features\GetTrialBalance` | query `(array $body, ?string $actorId)`; handler; result |
| `Features/GetGeneralLedger/{GetGeneralLedger, GetGeneralLedgerHandler, GetGeneralLedgerResult}.php` (new) | `…\GetGeneralLedger` | same shape |
| `Features/GetProfitAndLoss/{GetProfitAndLoss, GetProfitAndLossHandler, GetProfitAndLossResult}.php` (new) | `…\GetProfitAndLoss` | same shape |
| `Features/GetBalanceSheet/{GetBalanceSheet, GetBalanceSheetHandler, GetBalanceSheetResult}.php` (new) | `…\GetBalanceSheet` | same shape |
| `Exceptions/FinanceRefusal.php` (edit) | — | + `InvalidRange`, `RangeTooLarge`, `AccountNotPostable`, `BranchFilterNotSupported`, each with a docblock, under a `// Financial statements (T-049 AC-62).` heading |
| `Registry/FinancePermissions.php` (edit) | — | + `REPORTS_VIEW = 'finance.reports.view'`, last in `KEYS`, declared with group `reports`, description "Read the trial balance, general ledger, profit and loss and balance sheet.", not branch-scoped |

No change to `FinanceServiceProvider` (handlers and rows are autowired), `FinanceAuditActions` (no audit), `LedgerReads`, any contract, any migration or any config file.

### `packages/finance/tests` (new unless marked)

- Pure: `Statements/StatementInputTest.php`, `Statements/StatementAssemblyTest.php`, `Statements/StatementCodesTest.php` (AC-62).
- Stand-in: `Statements/StatementReadsTest.php` (R2.1 to R2.4), `Statements/SampleLedgerTest.php` (the fixture proves itself), one `Features/<Slice>/<Slice>Test.php` per slice (four, mirrored for `VerticalSliceLayoutTest`), `Statements/StatementInvariantsTest.php` (AC-46 to AC-52), `Features/StatementAuthorizationMatrixTest.php` (AC-6, AC-53, AC-60).
- Support: `Support/statement-fixture.php` (functions prefixed `stm`, Ruling 7 below).
- Edited (rows and cases only): section 8.

Every new basename is unique in the repository (checked: nothing named `*TrialBalance*`, `*ProfitAndLoss*`, `*BalanceSheet*`, `*GeneralLedger*`, `StatementReads*`, `ChartTree*` or `statement-fixture*` exists under `packages/` or `modules/`).

### `modules/host/tests`

- `Feature/QaStatementSourceRulesTest.php` (new, step F1; helpers prefixed `qaStmt`, nothing imported from another `Qa*SourceRulesTest`).
- `Engine/FinanceSchemaEngineTest.php` (edit, step F2: cases appended, each skipped under the hold).
- `Feature/QaFinanceSourceRulesTest.php` (edit, section 8).

No new test spawns a child process (none uses a token of `toolchainSpawnTokens()`), so none is added to `toolchainGroupFiles()`. If one ever does, it is registered there in the same step.

### Documents (step F3, `architect`)

`docs/database.md` (one paragraph: the reports read the journal directly; `account_balances` still not built; the indexes the reads use) and `docs/architecture.md` section 3 Finance row (+ the four reports and the key). Written at F3 against the built code.

## Data / API changes

- **Schema:** none (AC-57). **Migration:** none. **Index:** none.
- **Contracts:** none. `PostingService`, `ChartOfAccounts`, `FinancialAccounts`, `JournalSourceType`, `JournalEntryStatus` unchanged.
- **Permissions:** + `finance.reports.view` (AC-54). **Refusals:** + 4 (AC-62). **Audit actions:** none.
- **Operations (in-process, no route):** `GetTrialBalanceHandler::handle(GetTrialBalance)`, `GetGeneralLedgerHandler::handle(GetGeneralLedger)`, `GetProfitAndLossHandler::handle(GetProfitAndLoss)`, `GetBalanceSheetHandler::handle(GetBalanceSheet)`; each query is `new X(array $body, ?string $actorId)`.
- **Config:** none new (`finance.page_size`, `finance.max_page_size` reused). **HTTP, console, jobs, outbox, cache, storage:** none. **Dependencies:** none (`brick/math` is already Finance's).

### Ruling 7: the sample-ledger fixture (`packages/finance/tests/Support/statement-fixture.php`)

`require_once`s `journal-fixture.php`. Every function starts `stm`.

- `stmSampleLedger(): array` builds the spec's sample exactly, **through the existing handlers and the posting service**:
  - the fourteen accounts with `FinanceSeed::header` and `FinanceSeed::account` (codes, names, types, subtypes, normal balances and parents of the spec table; children after parents so `path` and `depth` are right);
  - FY2026 with `FinanceSeed::fiscalYear('2026-01-01')` (twelve open periods); two branches with `AccessSeed::branch()`, folded upper;
  - `admin` (`FinanceSeed::admin()`) posts and closes; `viewer` holds only `finance.reports.view`;
  - JE-000001 to JE-000005 through `jrnPost` (JE-000001 source type `opening`, the rest `manual`; JE-000005's rent line carries `branch_id = B1` as a line dimension);
  - **P01 closed** right after JE-000005 through `TransitionFiscalPeriodHandler` (through each transition the period rules require to reach `closed`);
  - JE-000006, JE-000007 through `jrnPost`; JE-000008 through `jrnReverse(JE-000005, '2026-02-12', …)` (JE-000005 becomes `reversed`, the reversal copies the B1 dimension); JE-000009, JE-000010 through `jrnPost`;
  - returns `['accounts' => [code => id], 'entries' => [number => id], 'branches' => ['B1' => id, 'B2' => id], 'year' => id, 'periods' => [sequence => id], 'admin' => id, 'viewer' => id]`.
- `stmDraft(array $s, string $date, string $debitCode, string $creditCode, string $amount): string`: a `draft` entry and two lines written raw (`CashSeed::entry(…, 'draft')`), the AC-1 fixture.
- `stmYearClose(array $s, string $date): string`: the AC-37 and AC-46 closing entry posted through `jrnPost` with source type `year_close`, debiting 4100 and crediting 5000, 6100, 6200 and 3200 by the period's natural figures (the amounts are computed by the test from the profit and loss it reads first, then posted as strings).
- `stmCorruptLine(…)`: one raw unbalanced line for AC-43 (foreign keys honoured; the stand-in has no CHECK).
- Callers: `stmTrialBalance(array $body, ?string $actor)`, `stmLedger(…)`, `stmProfit(…)`, `stmSheet(…)`; `stmRefusal(callable): FinanceRefused` (fails when nothing is thrown); `stmStatements(callable): array{finance: list<string>, other: list<string>, thrown: ?Throwable, begun: bool}` (the statements naming `accounts`, `fiscal_years`, `fiscal_periods`, `journal_entries` or `journal_lines`, the rest, and whether a `TransactionBeginning` event fired: the `cashStatementsAroundTransaction` shape); `stmState(): array` (`jrnState()` plus row counts of `accounts`, `fiscal_years`, `fiscal_periods`, `audit_logs`).

## Implementation steps

Working rules (T-042 to T-046): tests first, red by omission or fixture, never by stubbing a guard open; each mutation run once, reverted byte for byte, recorded with its red-then-green counts in `dev`'s hand-back; inside a chunk `dev` runs only the targeted files plus lint, stan and deptrac at the chunk's end; the lead schedules the one full `composer check` (F4). **Anything red that section 8 does not predict: stop and report to `architect`.** Every refusal test asserts `stmState()` unchanged and, through `stmStatements`, zero Finance statements and no `TransactionBeginning`. Every success test asserts `stmState()` unchanged, no audit row and no `TransactionBeginning` (AC-5, AC-53).

Commands, from `modules/host` (Git Bash):
- Targeted: `"/e/xampp/php/php.exe" artisan config:clear && "/e/xampp/php/php.exe" vendor/bin/pest <path> [<path> ...]`
- Lint, stan, deptrac: `"/e/xampp/php/php.exe" "/c/ProgramData/ComposerSetup/bin/composer.phar" lint` (then `stan`, `deptrac`)

`F=../../packages/finance/tests` below; host paths are relative to `modules/host`. Each step is one commit `T-049: <step title>`.

### Chunk A: vocabulary and key (ends green; about 1.5 h)

- [x] **Step A0: baseline** (read only, after P-1). `git log -1` is `39e530d` or a descendant with no change under `packages/finance/src`. Re-grep `FinancePermissions::KEYS`, `'finance.expenses.reverse'`, `QA_FINANCE_READ_SLICES`, `QA_FINANCE_UNLOCKED_CALLERS`, `FinanceRefusal::cases`, `Journal/LedgerReads.php` and `everyAccount|periodsTouching|yearCovering` across `modules/host/tests` and `packages/*/tests`; any pin not in section 8 is added to it (via `architect`) before A1. Run the targeted list of A1 once to record the green baseline.
- [x] **Step A1: refusal codes and the key.** *(AC-54, AC-62; AC-6 declaration half.)* `FinanceRefusal` + 4; `FinancePermissions` + `REPORTS_VIEW`; section 8 rows 1 to 3.
  - Tests first: `$F/Statements/StatementCodesTest.php` (pure): the four strings exactly, snake case, unique across `FinanceRefusal::cases()`, each with a docblock (the `ExpenseStatusTest` shape); `account_not_postable` equals `AccountRefusal::AccountNotPostable->value`; the eight reused codes of AC-62 keep their strings. `FinanceAuthorizeTest` rows and its new case (section 8 row 3): the key in group `reports`, not branch-scoped, in no `role_permissions` row of a fresh tenant, found by the registry sweep.
  - **M1:** declare the key branch-scoped: the new case goes red.
  - Targeted: `$F/Statements/StatementCodesTest.php $F/Support/FinanceAuthorizeTest.php $F/Features/FinanceAuthorizationMatrixTest.php $F/Features/JournalAuthorizationMatrixTest.php $F/Features/CashAuthorizationMatrixTest.php $F/Features/BankTransactionAuthorizationMatrixTest.php $F/Features/ExpenseAuthorizationMatrixTest.php $F/Qa/QaExpensePermissionsTest.php $F/Expenses/ExpenseStatusTest.php ../../packages/access/tests/Support/AuditCatalogueTest.php tests/Feature/QaAccessHttpSurfaceTest.php`; then lint, stan, deptrac. **Chunk A ends.**

### Chunk B: the pure core (ends green; about 3 h)

- [x] **Step B1: `StatementInput`.** *(Shape halves of AC-8, AC-9, AC-10, AC-15, AC-17, AC-24, AC-29, AC-33, AC-41; AC-55 refusal half.)* `$F/Statements/StatementInputTest.php`, pure datasets:
  - keys: every AC-8 example (`status`, `source_type`, `account_id` where undefined, `currency`, `period_id`, `year`, `format`, `page`) named together in one `unknown_field`, field = the first, `context.fields` = all;
  - dates: `2026-02-30`, `2026-1-1`, a date-time, null, an integer, an array, a trailing space, a trailing newline, `1999-12-31`, `2100-01-01` refused `invalid_date` naming the field; `2000-01-01` and `2099-12-31` accepted;
  - ranges: `from` after `to` `invalid_range` naming `from`; a one-day range valid; 3660 days valid; 3661 `range_too_large` naming `to` with context exactly `{days: 3661, max: 3660}`; a leap-year span counted right (`2024-01-01` to `2033-12-31` is 3653 days);
  - branch: null, `''`, `123`, 25 and 27 characters, a lower-case ULID (accepted, folded) → `invalid_branch` or the folded id;
  - `include_zero`: `"true"`, `1`, `"yes"`, null → `validation` naming `include_zero`;
  - page size: `"10"`, 0, 201, -1, `2.0`, null → `page_size_invalid`; absent → 50; 200 accepted;
  - cursor: each single and pair of the three keys, a bad date, `''`, 31 characters, a tab, `after_line_no` 0, 201, `"3"` → `cursor_invalid`; a lower-case number folded;
  - no message or context carries an input value that is free text (AC-55): every refusal's message and context are matched against a sentinel string sent in each field.
  - **M2:** `<=` for `<` in the range length check: the 3660-day row goes red. **M3:** `$` for `\z` in the number pattern: the trailing-newline row goes red.
  - Targeted: that file, `$F/Support/FinanceInputTest.php`.
- [x] **Step B2: the assembly.** *(AC-4 PHP half, AC-11, AC-12, AC-13, AC-15, AC-18 to AC-21, AC-34 to AC-36, AC-38, AC-42 to AC-45 arithmetic, AC-3.)* `NaturalSign`, `Figures`, `ChartTree`, `Provisional`, the four row classes. `$F/Statements/StatementAssemblyTest.php` (pure; account rows and sums are hand-built arrays of strings):
  - natural sign for all five types, both sides, opposite-side balances negative and never reclassified; a contra account; the subtype never consulted (a revenue account with an expense subtype name is still revenue);
  - trial balance placement: positive, negative, zero; totals; `difference`; `is_balanced` true, false and null under a filter; period closing = opening + movement debit − movement credit for every row;
  - tree order: depth-first, siblings by `code` then `id` (two siblings with one code differ by id), `sort_order` ignored, an orphan as root; a re-parented account appears under its new parent;
  - sections: a header with a `cogs` child and an `operating_expense` child appears in both sections with each part only; hidden zero rows add nothing; a section total equals the sum of its top-level rows; with `include_zero` every live postable account and every deleted account with a counted line, never a deleted one without (SP-2);
  - comparison: `change` per row, header and total, a row shown in one column only gets `0.0000` in the other; without a comparison no `comparison` or `change` key;
  - balance sheet: current and prior result with and without a fiscal year (`null` current); `total_equity`; a corrupt difference returned as `is_balanced = false` with the exact difference;
  - provisional: none, all closed, one soft-closed, one open;
  - exactness: `99999999999999.9999` + `0.0001` on one account is `100000000000000.0000`; three such accounts under one header; a wide difference and change; no exponent; `-0.0000` never produced (negated zero, `x − x`, a driver string `-0.0000`).
  - **M4:** sign from the stored `normal_balance` instead of the type: the corrupt-row case goes red. **M5:** a header's figure summed over all its descendants instead of those in the section: the two-section header row goes red.
  - Targeted: that file, `$F/Statements/StatementInputTest.php`; then lint, stan, deptrac. **Chunk B ends.**

### Chunk C: the reads (ends green; about 3 h)

- [x] **Step C1: chart and calendar reads.** *(R2.4; AC-3 read half, AC-13, AC-14, AC-44 year half.)* `AccountRows::everyAccountUnlocked`, `PeriodRows::periodsTouchingUnlocked`, `PeriodRows::yearCoveringUnlocked`. Cases added to `$F/Statements/StatementReadsTest.php` (new file): every row incl. soft-deleted and inactive, in `code, id` order, one statement; periods touching one day, a range across two years, two disjoint ranges in one statement, a gap (no period) → empty; the year containing a date whatever its status, none past the last year; `cashCompiled` text has no lock clause.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php $F/Accounts/DatabaseChartOfAccountsTest.php $F/Periods/DatabasePeriodGateTest.php`.
- [x] **Step C2: `StatementReads` position and profit sums.** *(R2.1, R2.2; AC-1, AC-2, AC-10, AC-37 read half, AC-4 stand-in half.)* Cases in `StatementReadsTest.php` on small hand-posted ledgers (`jrnPost`, `jrnReverse`, `stmDraft`):
  - a draft never counted; a reversed original and its reversal both counted, each on its date; a future-dated entry counted only when `upTo` reaches it; split boundaries inclusive and exclusive exactly as R2.1;
  - branch: line branch wins over entry branch, entry branch used when the line has none, a line with neither in no branch's sums, an unknown well-formed id gives `[]`;
  - profit sums: a `year_close` entry and its reversal excluded, a `period_close` entry counted, two overlapping ranges each counted once per column;
  - decimal honesty (Ruling 3 item 2);
  - one statement per call, containing `group by`; `cashCompiled` text: `sum(`, no `cast(`, no `for update`, no `lock in share mode`;
  - `EXPLAIN QUERY PLAN` (stand-in only, stated): the profit sums name an index of `journal_entries` or `journal_lines`, never `SCAN journal_lines` alone with no index (engine plan E-1 is `[ENGINE]`).
  - **M6:** drop the draft condition: the draft row goes red. **M7:** branch as `l.branch_id = ?` only: the entry-branch row goes red. **M8:** exclude `year_close` but not its reversal: the reversal row goes red. **M9:** read a sum with `(string)` instead of `Amounts::fromStored`: the honesty row goes red.
  - Targeted: that file, `tests/Feature/QaJournalSourceRulesTest.php tests/Feature/QaCashSourceRulesTest.php`.
- [x] **Step C3: `StatementReads::ledgerPageUnlocked`.** *(R2.3; AC-28 order, AC-29 keyset, AC-30, AC-31.)* Cases: order `entry_date, number, line_no`; two lines of one entry on the account are two rows; the cursor's three tie levels (same date different number, same number different line); a cursor before `from`, inside, at the last row, after `to`; `before_*` equal to the sum of the rows up to the cursor; empty page returns the sums and no row; one statement (`stmStatements` count 1); the compiled text on both grammars has both derived tables, `limit`, no lock clause; selected columns exactly AC-27's (no `posted_by`, `payload_fingerprint`, `posted_at`, `customer_id`, `supplier_id`, `employee_id`, `product_id`, `location_id`, `department_id`: one positive `toBe` on the sorted column list, never a negated multi-needle `toContain`); `EXPLAIN QUERY PLAN` names the `(account_id, entry_id)` index (stand-in only).
  - **M10:** `>=` for `>` in the last tie level of `<after-cursor>`: the paging row repeats a line and goes red.
  - Targeted: that file, `tests/Feature/QaJournalSourceRulesTest.php`; then lint, stan, deptrac. **Chunk C ends.**

### Chunk D: the four slices (ends green; about 6 h; SP-2 to SP-6, SP-8 ruled before this chunk)

- [x] **Step D0: the sample-ledger fixture.** `statement-fixture.php` (Ruling 7). `$F/Statements/SampleLedgerTest.php`: ten entries numbered `JE-000001` to `JE-000010` in order, JE-000005 `reversed` with `reversed_by_id` JE-000008, JE-000008 `reversal_of_id` JE-000005 and its rent line on B1, P01 `closed` and P02 `open`, every entry balanced, and the spec's hand-checked totals read **directly** from the tables in the test (not through a report): debits = credits = 21000.0000 up to 2026-01-31 and 22000.0000 up to 2026-02-28.
  - Targeted: that file.
- [x] **Step D1: `GetTrialBalance`.** *(AC-1 to AC-11, AC-14 to AC-23, AC-47 rows, AC-56.)* Slice; section 8 rows 4, 5. `$F/Features/GetTrialBalance/GetTrialBalanceTest.php` on the sample ledger: AC-18's rows and totals as at 2026-02-28 compared whole (`toArray()` against a literal), with and without `include_zero`; AC-19 as at 2026-01-31; AC-20's period rows and totals compared whole; AC-21, AC-22; AC-11 B1 as at 2026-02-28; AC-1 (a draft fixture changes nothing; JE-000005 counted on 01-31); AC-3 `provisional` false, true, null (2027-01-15); AC-14 (6200 deactivated: every figure byte-identical; a soft-deleted account with lines, raw, still listed with `deleted = true`); AC-17 and AC-7 refusal orders (one row per adjacent pair, each earlier fault beats the next); AC-6 lesson (no key + a malformed body: `not_permitted`, zero Finance statements); AC-16 and AC-23 statement count 3 on the sample and after 40 more accounts and 60 more entries, `paged = false`; AC-5 two calls give identical `json_encode`.
  - **M11:** chart read before the journal statement with an account created and posted to in between (a `StatementReads` subclass that creates it before returning): the row is missing and the totals disagree; goes red (SP-1 ordering).
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D2: `GetGeneralLedger`.** *(AC-24 to AC-32, AC-55 ledger half.)* Slice; section 8 rows 4, 5. Test: AC-28's three worked ledgers compared whole (cash February, sales January to February, rent January to February with JE-000005 `reversed` and JE-000008's `reversal_of_id`); AC-29 page size 2 gives 2, 2, 1 rows with continuous running balances and the concatenation equals one page of 200; a cursor naming no row; AC-30 (an account with no line in range, and B2 on rent); AC-25 `account_not_found`, `account_not_postable` for a header (zero journal statements), inactive and soft-deleted accepted with their flags; AC-26 header keys on every page; AC-27 keys exactly; AC-55 (a line with a customer and an employee dimension: neither appears; the response holds no poster id and no fingerprint); AC-24 and AC-7 orders; AC-31 statement count 3, journal statement count 1.
  - **M12:** running balance from the page's own rows only (ignore `before_*`): the page-two row goes red. **M13:** account checks after the page read: the header case shows a journal statement and goes red.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D3: `GetProfitAndLoss`.** *(AC-33 to AC-40.)* Slice; section 8 rows 4, 5. Test: AC-36's three periods compared whole; AC-38 February against January compared whole, and without a comparison no `comparison` or `change` key; AC-35 (6100 absent in February, present in January); AC-37 with `stmYearClose` posted on 2026-12-31 and then reversed: every profit and loss figure unchanged by either, while the trial balance moves; AC-39; AC-10 and AC-40 B1 January and February, B2 February; a header whose children fall in two sections (a `cogs` account added under 6000): the header appears in both with its part; an `other_income` and a no-subtype revenue account fall in `revenue`; a no-subtype expense falls in `operating_expenses`; assets never appear; AC-33 pair and order rules; statement count 3 with and without a comparison.
  - **M14:** drop the reversal half of the `year_close` exclusion: the reversed-closing case goes red.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`.
- [x] **Step D4: `GetBalanceSheet`.** *(AC-41 to AC-47.)* Slice; section 8 rows 4, 5. Test: AC-44's three dates compared whole (2026-02-28, 2026-01-31, 2027-01-15); AC-45; AC-47's four dates (rent inside `current_year_result` and the trial balance's rent row); AC-46 with `stmYearClose` on 2026-12-31: 3200 shows the amount, the result lines exclude it, `total_equity` and `difference` identical with and without the entry, at 2026-12-31 and 2027-01-15; AC-43 with `stmCorruptLine`: `is_balanced = false`, the exact difference, nothing written; AC-41 and AC-11: `branch_id` with any value (a valid id, null, `'x'`) is `branch_filter_not_supported` before an invalid `as_at`, after an unknown key; statement count 4.
  - **M15:** split the result at the period start instead of the year start: the 2026-02-28 current-year row goes red. **M16:** leave the result lines out of `total_equity`: every date goes red.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/VerticalSliceLayoutTest.php`; then lint, stan, deptrac. **Chunk D ends.**

### Chunk E: cross-checks, permissions and tenancy (ends green; about 3 h)

- [x] **Step E1: `StatementInvariantsTest`.** *(AC-48 to AC-52, AC-46 equation, AC-32.)*
  - AC-48: the unfiltered trial balance balanced as at every month end of 2026 and at 2026-01-14; period mode for January, February and the year.
  - AC-49: the balance sheet balanced at the same dates and 2026-12-31; each account's natural figure equals the trial balance net; `total_assets` = Σ asset nets.
  - AC-50: the two worked pairs, and the identity on (2026-02-15, 2026-12-31) with and without the `year_close` fixture; the equity movement is computed in the test from the general ledger of each equity account over the range, excluding `year_close` entries and their reversals by their `source_type` and `reversal_of_id` as returned.
  - AC-51: cash 16299.2500 as at 2026-02-28 from the period trial balance, the general ledger, the balance sheet and `FinancialAccounts::balance` of a financial account mapped to 1100 (`CashSeed::financialAccount`), the same string; TB movement equals GL totals; 4100 in February equals the profit and loss figure.
  - AC-32: every account of the sample, ranges January, February and the year, page sizes 1, 2 and 200, with and without B1: concatenated rows, totals and closing equal the trial balance's.
  - AC-52: a separate world (`expWorld()`): a transfer between two cash accounts, a bank deposit, an expense paid in March and reversed in April, through their handlers; the four reports count each entry, AC-48 to AC-50 hold, the expense is in March's profit and loss and its reversal in April's.
  - Targeted: that file, `$F/Features/PayExpense/PayExpenseTest.php`.
- [x] **Step E2: `StatementAuthorizationMatrixTest`.** *(AC-6, AC-53, AC-60.)* The `ExpenseAuthorizationMatrixTest` shape over the four operations: no key, every other Finance key (read from `KEYS` dynamically), a null actor, a non-ULID actor, a soft-deleted holder: `not_permitted`, zero Finance statements, no `TransactionBeginning`, whatever the body (an unknown key, a bad date, a branch on the balance sheet); the holder of exactly `finance.reports.view` gets past on every operation; a reports-only holder is refused `ListJournalEntries`, `GetJournalEntry`, `ListAccounts`, `GetAccount`, `ListFiscalPeriods`, `ListFinancialAccounts`, `ListExpenses`; `Authorize::allows` for each key alone answers only itself where either side is the reports key. Two tenants (`AccessTenantFixture` twice): the sample in one, a different ledger in the other; each tenant's four reports carry only its own rows, accounts and fiscal year; no statement of any report names a database or schema (the statement log has no `.` qualified table and no `information_schema`).
  - **M17:** `Authorize` after the unknown-key check in one handler: the matrix row with an unknown key goes red.
  - Targeted: that file, `$F/Features/ExpenseAuthorizationMatrixTest.php $F/Features/JournalAuthorizationMatrixTest.php`; then lint, stan, deptrac. **Chunk E ends.**

### Chunk F: scans, engine, documents, close-out (about 3 h)

- [x] **Step F1: `QaStatementSourceRulesTest` (host, new).** *(AC-5, AC-55 construction, AC-57, AC-58, AC-59, AC-60 construction.)* Code only (`SourceRules::codeOnly`), helpers `qaStmt*`. **It names what it scans:** the task's files are `packages/finance/src/Statements/*`, the four slice directories and `packages/finance/src/Journal/StatementReads.php`, plus the three new methods located by name in `AccountRows.php` and `PeriodRows.php`; (d) and (e) also scan `packages/*/src`, `modules/*/src`, `modules/host/app`. Anti-vacuity per rule: the scanned set is non-empty and holds a named file. Each rule has a planted-file control in a fresh temporary directory, deleted after:
  - (a) no write verb (`insert`, `update`, `delete`, `upsert`, `truncate`, `increment`, `decrement`, raw `insert into`, `update`, `delete from`), no `lockForUpdate(`, `sharedLock(`, `for update`, `lock in share mode`, no `transaction(`, `beginTransaction(` in the task's files and the three method bodies;
  - (b) only `Journal/StatementReads.php` among the task's files names `journal_entries` or `journal_lines`; `Statements/*` and the slices name no table at all (no `table(`, `from(`, `join(` with a string literal); `StatementReads` names no `accounts`, `fiscal_years` or `fiscal_periods` and no `->accounts->`;
  - (c) no `float`, `(float)`, `floatval`, `round(`, `floor(`, `ceil(`, `number_format(`, `intdiv(`, `fdiv(`, `array_sum(`, and no arithmetic operator directly on a variable or property named like a figure (`debit`, `credit`, `balance`, `total`, `net`, `opening`, `closing`, `movement`, `result`, `difference`, `change`, `figure`) in the task's files (string literals blanked);
  - (d) no other package's table (`branches`, `employees`, `customers`, `suppliers`, `audit_logs`) and no `AuditTrail` in the task's files;
  - (e) no file outside `packages/finance/src` names `Flexipos\Finance\Statements`, `StatementReads` or a report slice;
  - (f) no `Cache::`, `now(`, `RunnerClock`, `Carbon`, `date(`, `time(`, `microtime(`, `random_`, `Str::ulid`, `uniqid(` in the task's files (AC-5: no generation time, no random value);
  - (g) the `QA_BTX_DATABASE_PATTERN` rule (no database, schema or tenant named);
  - (h) each handler's first statement in `handle` is the `->authorize->require(` call with `FinancePermissions::REPORTS_VIEW`, located by `strpos` order against the first `StatementInput::` call (a positive order assertion, never a negated multi-needle `toContain`);
  - AC-57 is not a scan: F4's hand-back records `git diff --stat main -- modules/host/database modules/host/.env.example` as empty.
  - Red-first controls: a planted `round(`, a planted `$a->debit - $b->debit`, a planted `sharedLock()`, a planted `table('journal_lines')` in `Statements/`, a planted `now()`, a planted `Authorize` call after an input call.
  - Targeted: that file, `tests/Feature/QaFinanceSourceRulesTest.php tests/Feature/QaJournalSourceRulesTest.php tests/Feature/QaCashSourceRulesTest.php tests/Feature/QaExpenseSourceRulesTest.php tests/Feature/QaAssertionShapeGuardTest.php tests/Feature/QaVocabularyRenameSweepTest.php tests/Feature/ToolchainGroupCoverageTest.php tests/Feature/VerticalSliceLayoutTest.php`; then deptrac.
- [x] **Step F2: engine cases appended to `FinanceSchemaEngineTest.php`.** *(AC-63 E-1 to E-6.)* Under ENGINE_HOLD **nothing connects** to a MySQL or MariaDB engine: only the existing "refuses to reach the engine at all while the hold is set" case runs. Each new case is titled `[ENGINE] T-049 …`, uses the file's `financeEngine*` helpers and its one database `flexipos_t8test_t032_tenant` (created and dropped by exact name through `EngineDatabase`, never a `LIKE` sweep), and ends `->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)')`. It is reported NOT VERIFIED and never as passed:
  - E-1: `EXPLAIN` of the trial balance as at, a year's profit and loss and the balance sheet: one grouped statement, the entries date index used for a bounded range, no full sort of `journal_lines`;
  - E-2: `EXPLAIN` of the general ledger statement: `journal_lines` through `(account_id, entry_id)`, the page bounded by `limit`;
  - E-3: one session holds an uncommitted two-line posting while the other reads each report: the figures exclude it wholly; after commit they include it wholly; a ledger page and its `before_*` sums from one statement agree with a posting committed between two pages only on the next page;
  - E-4: `99999999999999.9999` and `0.0001` on one account (and three such accounts) summed by the engine come back exact and in full through each report;
  - E-5: the timing harness for three million lines (built by a set-based insert, foreign-key checks off), recording the four timings against 5 s and 1 s; a miss opens the projection task, it does not fail;
  - E-6: `JE-000009` before `JE-000010` and an upper-case number compared on the column's collation as the stand-in does.
  - Targeted: that file (only the hold-refusal case runs).
- [x] **Step F3: documents** (`architect`). `docs/database.md` and `docs/architecture.md` Finance row, against the built code (describe; never quote retired vocabulary); a "Built as" section 9a in this plan with every deviation.
  - Targeted: `tests/Feature/QaVocabularyRenameSweepTest.php tests/Feature/QaDocumentationAccuracyTest.php`.
- [ ] **Step F4: close-out.** The lead schedules the single full `composer check` from `modules/host`; every `[ENGINE]` clause is reported NOT VERIFIED (AC-63). QA records the stand-in timing of the four reports on the largest ledger it builds, stated as stand-in (AC-58).

**Count: 18 steps in 6 chunks** (A: 2, B: 2, C: 3, D: 5, E: 2, F: 4).

## Test strategy

- **Unit (pure):** `StatementCodesTest`, `StatementInputTest`, `StatementAssemblyTest`: every rule that needs no database, every refusal dataset, the PHP half of every exactness clause.
- **Integration (stand-in, `AccessTenantFixture`, one fixture world per file):** `StatementReadsTest` (each read alone, its one statement, its compiled engine text, its stand-in plan), `SampleLedgerTest`, the four slice tests (every worked example compared whole through `toArray()`), `StatementInvariantsTest`, `StatementAuthorizationMatrixTest`.
- **Static (host):** `QaStatementSourceRulesTest`, the rows added to `QaFinanceSourceRulesTest`; the unchanged `QaJournalSourceRulesTest` and `QaCashSourceRulesTest` over the new `Journal/` file; deptrac.
- **Engine:** six held cases in `FinanceSchemaEngineTest.php`, skipped under the hold, NOT VERIFIED.
- **Mutations:** M1 to M17, each in its step. **Test cost:** pure datasets where possible; one sample ledger per test (the fixture is about 25 handler calls); a chunk adding more than 10 % to the measured `test` step stops and reports to `lead`.
- **Assertion shape:** every "absent" check is a positive `toBe` on an exact list or a single-needle `not->toContain`; never a negated multi-needle `toContain` (`QaAssertionShapeGuardTest`).

| ACs | Proved by (file; step) |
|---|---|
| 1 | `StatementReadsTest` (C2), `GetTrialBalanceTest` (D1), `GetGeneralLedgerTest` (D2) |
| 2 | `StatementReadsTest` (C2), `GetTrialBalanceTest` (D1), `GetBalanceSheetTest` (D4, AC-47 dates) |
| 3 | `StatementAssemblyTest` (B2), `StatementReadsTest` (C1), every slice test (D1 to D4) |
| 4 | `StatementAssemblyTest` (B2, PHP half), `StatementReadsTest` (C2, stand-in honesty), `FinanceSchemaEngineTest` E-4 `[ENGINE]` |
| 5 | slice tests (twice, identical `json_encode`; `stmState` unchanged), `QaStatementSourceRulesTest` (a), (f) |
| 6 | `StatementAuthorizationMatrixTest` (E2), each slice test's lesson-5 case |
| 7 | `StatementInputTest` (B1), the four slice tests' order datasets (D1 to D4) |
| 8, 9 | `StatementInputTest` (B1), slice tests |
| 10 | `StatementReadsTest` (C2), `GetTrialBalanceTest`, `GetGeneralLedgerTest`, `GetProfitAndLossTest` |
| 11 | `StatementAssemblyTest`, `GetTrialBalanceTest` (B1 example), `GetBalanceSheetTest` (refusal) |
| 12 | `StatementAssemblyTest` (B2), every slice test |
| 13 | `StatementAssemblyTest` (B2), `GetProfitAndLossTest`, `GetBalanceSheetTest` (re-parented account, D3, D4) |
| 14, 15 | `StatementAssemblyTest` (B2), `GetTrialBalanceTest` (deactivated 6200, raw deleted account) |
| 16 | `StatementReadsTest` (C2, C3 one statement each), slice tests (counts 3 or 4, constant), `FinanceSchemaEngineTest` E-3 `[ENGINE]` |
| 17 to 23 | `GetTrialBalanceTest` (D1) |
| 24 to 31 | `GetGeneralLedgerTest` (D2), `StatementReadsTest` (C3) |
| 32 | `StatementInvariantsTest` (E1) |
| 33 to 40 | `GetProfitAndLossTest` (D3) |
| 41 to 47 | `GetBalanceSheetTest` (D4) |
| 48 to 52 | `StatementInvariantsTest` (E1) |
| 53 | every slice test (no `TransactionBeginning`, no audit row, `stmState` unchanged), `StatementAuthorizationMatrixTest`, `QaStatementSourceRulesTest` (a) |
| 54 | `FinanceAuthorizeTest` (A1, section 8 row 3) |
| 55 | `StatementInputTest` (B1, sentinel), `StatementReadsTest` (C3 columns), `GetGeneralLedgerTest` (D2) |
| 56 | every slice test (`toArray()` compared whole, key lists exact) |
| 57 | F4 hand-back (`git diff --stat` empty under `modules/host/database`), `QaStatementSourceRulesTest` (a) |
| 58 | `QaStatementSourceRulesTest` (b), QA timing (F4), `FinanceSchemaEngineTest` E-5 `[ENGINE]` |
| 59 | `QaStatementSourceRulesTest` (a) to (g), `QaJournalSourceRulesTest` AC-63 (unchanged) |
| 60 | `StatementAuthorizationMatrixTest` (two tenants), `QaStatementSourceRulesTest` (g) |
| 61 | section 8 |
| 62 | `StatementCodesTest` (A1) |
| 63 | `FinanceSchemaEngineTest` (F2), F4 report |

## Risks & rollback

1. **The isolation of one answer is engine behaviour** (AC-16, E-3): the stand-in cannot show that one statement sees one snapshot, nor that a committing posting is wholly in or out. The construction (one journal statement per report; the ledger's page and sums in one statement) is proven on the stand-in by the statement counter; the isolation is NOT VERIFIED.
2. **Every as-at figure scans the journal since inception** (D-1): a tenant with millions of lines may be slow. E-5 records the trigger; a miss opens FP-502 or a statements projection, it does not fail this task. The profit and loss reads only its ranges; the period trial balance still reads every line up to `to`, because its opening needs all earlier lines. NOT VERIFIED.
3. **The general ledger's single statement** uses a derived table with `order by … limit` inside a left join. Supported by SQLite, MySQL 8.4 and MariaDB 10.4 as far as the plan can read; its plan on the engine (E-2) and its row order on MariaDB (guaranteed by the outer `order by`) are NOT VERIFIED.
4. **Number order** (SP-7): string order of `number` within one date is right only while every number has six digits. Unreachable for a shop in practice; a follow-up for `lead`.
5. **The chart is read after the journal, not with it** (SP-1): a re-parent committing between the two places a row under its new parent with figures from the moment before; no figure or total changes (re-parenting never moves a line between types). A retype cannot happen to an account with postings.
6. **Stand-in divergence:** no locks; `DECIMAL` as a binary number (15 significant digits; the wide sums are `[ENGINE]`); binary string comparison where the engine's collation may fold case (every id and the cursor number are folded before use).
7. **Header subtotals with a corrupt chart** (a header carrying lines, an orphan): handled defensively (Ruling 5) and never drop a line; only reachable by raw fixtures.

**Rollback:** the task adds code only. Reverting the branch removes the slices, the key declaration and the four codes; a tenant that synchronised the key keeps one unused `permissions` row (the registry sync's own behaviour for a removed key). No data, schema or stored figure is touched.

## 8. Edits to existing files and predicted red (complete at `39e530d`)

Every edit adds T-049 rows to an exact list or adds a case (AC-61). None removes, skips or loosens an assertion. Anything red that is not here: stop and report to `architect`.

| # | File | Pinned today | Goes red because | Edit | Step |
|---|---|---|---|---|---|
| 1 | `packages/finance/src/Exceptions/FinanceRefusal.php` | 91 cases, no count pin | — | + 4 cases with docblocks under a T-049 heading | A1 |
| 2 | `packages/finance/src/Registry/FinancePermissions.php` | 23 keys | — | + `REPORTS_VIEW`, appended to `KEYS` and to `declarations()` (group `reports`, not branch-scoped); class docblock mentions T-049 | A1 |
| 3 | `packages/finance/tests/Support/FinanceAuthorizeTest.php:48-81`, `:83-113` | 23 keys, two lists | + 1 key | title "twenty-four"; declaration list + `'finance.reports.view'` after `'finance.expenses.reverse'`; sorted list + `'finance.reports.view'` after `'finance.periods.view'` (last); one new case "declares the reports key under the reports group and seeds it into no role (T-049 AC-54)" | A1 |
| 4 | `modules/host/tests/Feature/QaFinanceSourceRulesTest.php:58-68` `QA_FINANCE_READ_SLICES` | 18 read slices | the scope case fails on an unclassified slice | under a `// T-049 (plan section 8 row 4): the four statements, each added in the step that creates it.` comment: `GetTrialBalance` (D1), `GetGeneralLedger` (D2), `GetProfitAndLoss` (D3), `GetBalanceSheet` (D4) | D1 to D4 |
| 5 | same file, `QA_FINANCE_UNLOCKED_CALLERS` (:80-178) | 43 files | each new handler calls `*Unlocked` methods | each with a one-line reason comment ("the report's reads, plain by design, no lock and no transaction (T-049 AC-53)"), measured from the built file: `Features/GetTrialBalance/GetTrialBalanceHandler.php` ⇒ `positionSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked`; `Features/GetGeneralLedger/GetGeneralLedgerHandler.php` ⇒ `byIdUnlocked`, `ledgerPageUnlocked`, `periodsTouchingUnlocked`; `Features/GetProfitAndLoss/GetProfitAndLossHandler.php` ⇒ `profitSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked`; `Features/GetBalanceSheet/GetBalanceSheetHandler.php` ⇒ `yearCoveringUnlocked`, `positionSumsUnlocked`, `everyAccountUnlocked`, `periodsTouchingUnlocked`. `Journal/StatementReads.php` calls no `*Unlocked` method of another object (its private helpers are not named `*Unlocked`), so it needs no row | D1 to D4 |
| 6 | `packages/finance/src/Accounts/AccountRows.php`, `packages/finance/src/Periods/PeriodRows.php` | — | (not red: `QaFinanceSourceRulesTest` AC-21, AC-50 skips `*Unlocked` methods) | + 1 and + 2 methods under "Plain reads: the read slices only" | C1 |
| 7 | `modules/host/tests/Engine/FinanceSchemaEngineTest.php` | 10 cases | (not red: skipped under the hold) | + 6 `[ENGINE] T-049` cases appended, a header paragraph for them | F2 |
| 8 | `docs/database.md`, `docs/architecture.md` | as built T-046 | — | step F3 | F3 |

**Expected green with no edit** (run in the named steps): `QaJournalSourceRulesTest` (the new file is in `Journal/`, names no `accounts`, calls no chart method, has no float; `count($journal) > 12` still holds), `QaCashSourceRulesTest` (its scope is `Cash/`, `Journal/LedgerReads.php` and its slices; neither changes), `QaExpenseSourceRulesTest`, `QaBankTransactionSourceRulesTest`, every authorization matrix (they read `KEYS` dynamically; the new key opens none of their operations), `QaExpensePermissionsTest`, `ExpenseStatusTest` (no case-count pin), `FinanceEnumsTest`, `JournalContractsTest`, `FinanceShapesTest`, `AuditCatalogueTest` (no audit action added), `QaAccessHttpSurfaceTest`, `VerticalSliceLayoutTest` (each slice has its mirrored test in the same step), `ToolchainGroupCoverageTest` (no new spawn), `QaAssertionShapeGuardTest`, `QaVocabularyRenameSweepTest`, every schema and migration test (no migration).

**Scans the new files must satisfy** (not edited): `QaFinanceSourceRulesTest` AC-60 (no `table('accounts'|'fiscal_years'|'fiscal_periods')` outside the rows classes: the new reads are in them), the no-route rule, FP-435 (`\z`, never `$/`); `QaJournalSourceRulesTest` AC-5 (no journal write), AC-63, "postable is the only account read in Journal/", the no-float rule.

## 9. Follow-ups for `lead` (not built here)

- **FU-1:** the cash flow statement (D-24), needing the owner's account classification.
- **FU-2:** the projection decision (FP-502 or a statements projection), opened by an E-5 measurement only.
- **FU-3:** an order key for the general ledger that does not depend on the number's string width (SP-7).
- **FU-4:** any index an engine plan shows is needed (expand-only, AC-57).
- **FU-5:** the year-end closing entry task; this task's reports already handle it (AC-37, AC-46).

## 9a. Built as (step F3, `architect`, read against commits `93dc73b..9b071f7`)

Read in the code under `packages/finance/src` and the named tests; nothing below was run by `architect`. Mutation outcomes are as `dev` reported them, not re-run here. Every `[ENGINE]` clause (E-1 to E-6) is NOT VERIFIED: under ENGINE_HOLD the six T-049 cases in `FinanceSchemaEngineTest.php` are skipped and only the hold-refusal case runs.

**What matches the plan.** The four slices, each `Authorize::require(…, FinancePermissions::REPORTS_VIEW)` first and then the Ruling 4 order; `Journal/StatementReads` with `positionSumsUnlocked`, `profitSumsUnlocked` and `ledgerPageUnlocked` in the R2.1 to R2.3 shapes (the ledger as `fromSub` plus `leftJoinSub` on `1 = 1`, the draft condition in one shared `lines()` builder, the closing source type bound from `JournalSourceType::YearClose`); `AccountRows::everyAccountUnlocked`, `PeriodRows::periodsTouchingUnlocked`, `PeriodRows::yearCoveringUnlocked`; the four refusal codes under their T-049 heading; the key in group `reports`, not branch-scoped, last in `KEYS`; statement order journal, chart, calendar (the balance sheet's year read first). The result keys are the D-34 and D-35 shapes: the trial balance always carries `as_at`, `from`, `to`, `branch_id`, `include_zero`, `paged` (literal false), `provisional`, `rows`, the mode's totals, `difference`, `is_balanced`; the general ledger `account`, `from`, `to`, `branch_id`, the four balances, `provisional`, `rows` and the three cursor keys; `normal_balance` in the ledger header is derived from the type (D-37). No migration, route, contract, config, provider or audit change.

**Deviations and facts the plan did not state.**

1. **Six more pure classes in `Statements/`** than the file table lists: `ChartAccount` (a typed copy of a chart row, so no database row passes the handler; carries `type`, `subtype`, `depth`, `isPostable`, `isActive`, `deleted`, and **no** stored normal-balance label), `Sections` (the six section predicates of Ruling 5 as constants plus `includes`), and one assembler per report, `TrialBalanceAssembler`, `ProfitAndLossAssembler`, `BalanceSheetAssembler`, `LedgerAssembler`. The handlers stay thin: validate, read in the fixed order, hand typed accounts and string sums to the assembler, wrap the result. Accepted: it is the plan's own Ruling 1 layer (pure, no table, no read), only split finer; deptrac and `QaStatementSourceRulesTest` scan `Statements/*` as a whole, so the extra files are inside every rule's scope.
2. **D0's figures are trial balance column totals.** 21000.0000 and 22000.0000 are the sums of the trial balance's debit and credit **columns** (per-account nets placed on one side), as AC-18 and AC-20 use them; the gross sums of line debits up to those dates are 25500.5000 and 37701.7500. `SampleLedgerTest` asserts the column totals, computed in the test from per-account nets read directly from the tables. The plan's D0 wording ("debits = credits") was loose; the spec's sample-ledger paragraph has the same wording (routed to `ba` below).
3. **A reversal entry's `source_id` is the original entry's id, and its lines keep the original's line numbers** (existing T-033 behaviour of `PostingService::reverse`, not changed here). The general ledger shows both as stored: JE-000008's row carries `source_type` reversal, `source_id` = JE-000005's id, `reversal_of_id` = the same id, and each of its lines keeps the original's line number (its cash line is line 2 in the cash ledger). Neither AC-27 nor this plan said so; the worked ledgers in `GetGeneralLedgerTest` pin it.
4. **Unknown keys reuse `Cash/BodyKeys::only`** through `StatementInput::keys`, as fact 8 planned. Its refusal names the submitted **key names** (never values) in the message and in `context.fields`, field = the first. That is what AC-8 requires ("naming every offending key"), but it is caller-supplied text, which AC-55's last sentence does not literally allow. Built as is; the sentinel test of B1 sends the sentinel as values, not as key names. Routed to `ba` below.
5. **The year-close fixture reads the profit and loss through the handler.** `stmYearClose` calls `stmProfit` (the `GetProfitAndLoss` handler, as the viewer) from 1 January to the closing date, then posts one `year_close` entry through `PostingService` closing every non-zero postable revenue and expense row against 3200. Ruling 7 said "computed by the test from the profit and loss it reads first"; this is that reading, made explicit. Consequence: the AC-37 and AC-46 cases depend on the profit and loss slice being right, which `GetProfitAndLossTest` proves separately against the spec's literals.
6. **Mutations M4 and M5 as built.** M4 as worded ("sign from the stored `normal_balance`") cannot be expressed: `NaturalSign::of` is keyed by `AccountType` only and `ChartAccount` carries no stored label, so there is nothing to switch to. `dev` mutated `NaturalSign`'s credit branch instead (the AC-12 sign cases go red). The guarantee M4 aimed at holds by construction, and D-37's header label comes from the same type. M5 was reworded: summing **every** descendant into a header regardless of section, which the two-section header case (a `cogs` child and an operating child under one header) catches. In the built `ChartTree::walk` a header's figure is its own lines when in the section plus each shown child's subtree figure; a child outside the section contributes only its in-section descendants.
7. **General ledger page rows carry only AC-27's columns.** The one statement returns the six aggregate sums on every row; `ledgerPageUnlocked` splits them into `sums` (read once, from the first row) and copies only the fourteen AC-27 columns into each page row; `GeneralLedgerRow` adds `running_balance` (fifteen keys out). An empty page is the single aggregate row with null page columns, returned as `rows = []` with the sums kept.

**Other built details worth knowing.** A deleted account is admitted by `include_zero` only when the journal read returned it (`ChartTree::admits`, D-32). A journal account id missing from the chart read throws `RuntimeException` (`ChartTree::requireKnown`), never drops a row. In the trial balance an account with lines whose net is zero is hidden unless `include_zero` admits it. The balance sheet's result lines use the equity sign (credit minus debit) over revenue and expense accounts; with no fiscal year containing the date the split is null, `fiscal_year_id` and `current_year_result` are null and `prior_years_result` holds everything up to the date.

**Documents written at F3.** `docs/database.md` section 6.10 gains an "As built (T-049)" block (the reports read the journal directly, `account_balances` still not built, the existing indexes the reads use, `[ENGINE]` status); `docs/architecture.md` section 3 Finance row gains an "As built (T-049)" sentence group (four reports, the key, nothing stored). Neither rewrites a closed task's text.

**Spec points for `ba`** (wording only; the code is right either way):
- The sample-ledger paragraph's "debits … and credits …" totals are trial balance column totals, not sums of line debits (item 2).
- AC-27 (or AC-28's worked rent ledger) could state that a reversal's `source_id` is the original entry's id and its lines keep their line numbers (item 3).
- AC-55's "never free text" needs a carve-out for the offending key names AC-8 requires to be named (item 4).

## Questions for the human

None. The spec problems SP-1 to SP-8 go to `ba` through the lead; each has a conservative reading built into the plan, and none blocks chunks A to C.
