# Plan: T-031 Stock levels and the append-only stock ledger

Spec: `docs/specs/T-031-stock-ledger.md`, revision 2 (AC-1 to AC-77, groups A to I). Decisions: `docs/decisions/T-031-stock-ledger.md` (D-1 to D-49). Backlog: FP-250. Branch `ai/T-031-stock-ledger`. Revision 1 was planned at `96cbf18`; this revision is reconciled at `71e4ed9`. Gate directory: `modules/host`.
Design authority: `docs/database.md` §6.5 (the movement table, the key, the formula, the invariants, notes 1 to 12), §11, §12.1, §12.2. The T-027 plan's Rulings 1, 5, 12 to 14 and the T-028 plan's Rulings 3, 6, 11 and 12 carry over unless restated here. Every Critical and Warning class in `docs/reviews/T-028-customers.md` is ruled out by construction in section 0.4.

**Revision 2** (revision 1 was committed as `c80ef82`). Reconciled against the **real diff** of `71e4ed9` (spec revision 2, AC-1 to AC-77; decisions D-32 to D-49), not its summary. Written **spec-ahead**. No code is written from it until step 0 has run.

What revision 2 of the spec did with this plan's findings. Every resolution matches the reading this plan proposed, so **no step's design changed**. What changed here is references, the gate's scope and wording, and five test additions (N-1 to N-4 below).

| Finding | Now lives in | Decision |
|---|---|---|
| F-1 (FP-179) | **AC-77**, Open question 1 | **D-32** (corrects D-21) |
| F-2 (replay fingerprint) | **AC-42**, **AC-43** | **D-33** (corrects D-12) |
| F-3 (stored `unit_cost`) | **AC-75**, AC-2, AC-10 | D-34 |
| F-4 (nullable `avg_cost`) | AC-1, AC-10, AC-42 | D-35 |
| F-5 (key-only probe) | **AC-50** (reworded) | D-36 |
| F-6 (customers scan) | | **D-48** (lead sign-off; widens no customers exemption) |
| F-7 (stand-in decimals) | NFR "Stand-in limitation" | D-37 |
| F-8 (sign and zero rules) | AC-21 | D-38 |
| F-9 (`invalid_flag`) | reason list, **AC-73** | D-39 |
| F-10 (VARCHAR enum) | AC-2 | D-40 |
| F-11 (indexes, widths, UTF-8) | AC-2, AC-4, AC-22 | D-41 |
| F-12 (canonical ULID) | AC-14 | D-42 |
| F-13 (no audit row) | **AC-76** | D-43 |
| F-14 (replay before eligibility) | **AC-74** | D-44 |
| F-15 (guarded corrections) | AC-41 | D-45 |
| F-16 (stranding) | Out of scope | D-49 |
| F-17 (pagination) | AC-62, AC-63 | D-47 |
| F-18, F-19, F-20 (order, schedule, placement) | AC-56, Assumptions, Open question 5 (answered) | D-46 |
| F-21 (`stock.view`) | AC-9 (unchanged) | D-23 (unchanged) |

**New points from the reconciliation (N-1 to N-5).** None of them blocks work, and the plan applies each one.
- **N-1 (a test addition).** AC-56 now also requires a test where **the clock is set back**. Step 11 adds it, and step 0b verifies how `RunnerClock` can step backwards (`advanceSeconds(-n)` on a fixed clock).
- **N-2 (gate wording, a lead ruling is wanted).** What counts as owner attribution:
  - AC-77 and D-32 require the FP-179 ruling to be "attributed to the owner", but name no record that carries the attribution.
  - The plan's reading: the backlog row, an owner decision file in `docs/`, or a `docs/decisions` entry, **explicitly naming the owner as the source of the ruling, with a date**.
  - An unattributed statement by `ba`, `architect` or `lead` is not evidence. The spec itself names only `ba` and `architect`; this plan adds `lead` as the safer reading.
- **N-3 (clarification, not a conflict).** Gated is not the same as dependent:
  - AC-77 gates only the `stock_movements` DDL.
  - Steps 9 to 11 and 13 to 18 are **not gated**, but their tests read or write that table, so they **depend on step 4 by construction**.
  - Steps 0 to 3, 5's precision row for `stock_levels`, Chunk B and step 12 (the permission) can all run while the gate is closed.
- **N-4 (a test addition).** AC-76 is a new observable. Steps 10 and 11 assert that the `audit_logs` row count is unchanged across a replay and across a 50-command batch.
- **N-5 (a guard on the D-48 edit).** "Widens no customers exemption" is made checkable:
  - the existing exemption map and the `Ledger`/`Loyalty` skip stay byte-identical;
  - the new exclusion is a separate per-token directory list;
  - it is matched on a realpath prefix **ending in a directory separator**, so a sibling such as `packages/inventory-x/src` is not excluded too.

**Branch baseline (read this first).** This branch was cut from `main` at `4ece505`. That tree stops at T-013: there is no `packages/access`, `catalog`, `organization` or `customers`, and none of the T-009 to T-028 tenant migrations the work depends on (`locations`, `products`, `units`, `employees`). Every contract below was read on the `build-56f213` worktree, at the T-028 tip **`20ad316`** (`ai/T-028-customers`, DONE). The merge base of this branch and that tip is `e1c4602`, so the rebase replays two commits (`4ece505` T-013 and `96cbf18`, this task's spec) onto `20ad316`. Step 0 does that rebase, and nothing else starts before it.

**Two hard gates.**
1. **The rebase (step 0).** In this environment `git checkout`, `merge` and `rebase` need the user's permission. `lead` must get it **at task start**, not at the end.
2. **FP-179 (gate G-179, immediately before step 4; AC-77, D-32).** The backlog orders FP-179 "before FP-250 builds the ledger", and it is unresolved. D-21's original "need not block" argument has been withdrawn (D-32). **Step 4, which creates `stock_movements`, does not start until FP-179 is resolved or the owner explicitly waives the ordering.** Only that DDL step is gated. The evidence the dev must find is set out at the gate.

---

## 0. Verification, findings and rulings

### 0.1 The spec's premises, read in source (at `20ad316`)

| Spec claim | Verdict | Evidence |
|---|---|---|
| `locations` has `allow_negative_stock`, `is_active`, `deleted_at` | **Holds** | `2026_10_22_000502_create_locations_table.php`: `allow_negative_stock` default false, `is_active` default true, `deleted_at` DATETIME(3) NULL, `type` VARCHAR(30) |
| `products` has `track_stock`, `tracking_mode`, `stock_unit_id`, `cost_price` | **Holds** | `…002704_create_products_table.php`: `track_stock` default true, `tracking_mode` VARCHAR(30) default `quantity` (enum `Flexipos\Catalog\Products\TrackingMode`), `cost_price` DECIMAL(18,4) default 0, FK `stock_unit_id`, `deleted_at`, `is_active` |
| The stock unit's precision is readable | **Holds** | `…002701_create_units_table.php`: `precision` TINYINT UNSIGNED default 4. `QaCatalogSourceRulesTest` polices `unit_conversions`, `base_unit_id` and factor multiplication outside `Catalog/Units`. Reading `units.precision` is not one of those |
| Q-11 is enforced by T-027 | **Holds, precision 0 only** | `SnapshotCalculator` step 4 refuses `fractional_base_quantity` only when the stock unit's `precision` is 0. AC-20 follows that exactly |
| `employees` has `deleted_at` | **Holds** | `…000304_create_employees_table.php` |
| The T-028 writer shape (one writer, locked read, replay key, locking re-read) | **Holds** | `packages/customers/src/Ledger/CreditLedgerWriter.php`: a plain pre-check, `lockForUpdate()` on the customer, insert, update, and a `lockForUpdate()` re-read in the `UniqueConstraintViolationException` catch |
| "There is no permission key for stock" | **Holds** | Only `packages/organization` and `packages/access` declare keys. Catalog and customers declare none, so T-031 is the first business package with an HTTP surface since T-014 |
| Generated stored columns in a unique key have precedent | **Holds, and a helper exists** | `Kernel\Schema\Support\IdentifierColumn::sentinel($table, $column, $sentinel)` emits `COALESCE(col, '-')` stored, in `ascii`/`ascii_bin`. That is §6.5's `batch_key`/`serial_key` exactly |
| Per-tenant fleet commands and scheduling exist | **Holds** | `idempotency:prune` and `audit:archive` iterate `TenantFleet::servingTenantIds()` through `Tenancy::run()`, count failures and keep going. Each is scheduled in its provider's `booted()` callback with `withoutOverlapping()`, "inheriting FP-319 (no scheduler runs in production yet)" |
| "Closed enum" for `type` | **Conflicts with a shipped rule (F-10)** | `SourceRules` AC-35(b) refuses a native `enum` in any tenant migration. Enumerations are VARCHAR(30) backed by an application enum |
| Nothing else in the tree uses `balance_after` | **False (F-6)** | `QaCustomersSourceRulesTest` lists `balance_after` among its maintained-column tokens and scans **every** `packages/*/src`, `modules/*/src` and `modules/host/app`. The first inventory file that names `stock_movements.balance_after` turns it red |

### 0.2 Findings

*These are revision 1's record and cite revision-1 AC wording. All of F-1 to F-21 are now resolved in `71e4ed9`; the table at the head of this plan maps each one. Every "Amend" below has been done.*

**Serious** findings are F-1, F-2, F-6 and F-7. F-1 blocks step 4. F-2 would make the writer fail legitimate offline retries if built literally. F-6 turns the gate red on day one. F-7 decides whether the stand-in tests mean anything. The rest are wording, gaps or resolutions. Each finding states the reading this plan applies. **"Amend"** marks the ones that needed a spec or decision edit.

- **F-1 (serious, blocking step 4): the FP-179 ordering is not waived.**
  - D-21 builds the key as §6.5 designs it and leaves `stock_movements` unpartitioned. That is sound **on its own terms**: adding `created_at` to the idempotency key would let a replay at a later millisecond write a second row.
  - But the backlog row says FP-179 must be settled first, and the possible resolutions include changes to **this table's** primary key. For example, `(id, created_at)` as the primary key plus a separate replay table is a plausible answer. Rebuilding a primary key on an append-only ledger later is exactly the costly path FP-179 exists to avoid.
  - **Plan:** gate G-179 before step 4 (see Chunk A). Steps 0 to 3 and the whole of Chunk B touch no `stock_movements` DDL and may proceed while the gate is closed.
  - **Amend:** none from `ba`. This needs an owner decision.
- **F-2 (serious, amend AC-42 and AC-43): the replay fingerprint cannot include a cost the writer chooses.**
  - AC-42 compares "location, quantity, cost, value, `reference_type`, `reference_id`".
  - For every **writer-costed** movement (all outbound types, and a `sale_refund`/`sale_void` with no cost), `unit_cost` and `value` come from `avg_cost` under the lock. Two things follow:
    - a retry after any other movement has moved the average computes a different value, so a literal reading turns every such retry into a `replay_conflict`. That is the T-028 W-1 failure mode reached by a different road: the offline-sync retry is refused;
    - the caller's quoted price (`unit_cost`, `cost_quantity`) is not stored anywhere (AC-2 has no column for it), so "different cost" can only be judged from stored columns.
  - **Plan:** the fingerprint is `location_id`, signed `quantity`, `reference_type` and `reference_id`, **plus the stored `value` only for caller-valued commands**. Caller-valued means quoted price, per stock unit with a cost supplied, or explicit value. `employee_id`, `notes` and `already_happened` are not part of it, and the contract docblock says so (the T-028 `LoyaltyWriter` suggestion).
  - Consequence, stated in the docblock: two quoted-price commands that differ in `(unit_cost, cost_quantity)` but give the same money and quantity are a replay, because their ledger effect is identical.
- **F-3 (amend AC-10 and AC-21): what `stock_movements.unit_cost` stores is not specified.**
  - §6.5 declares the column "per stock unit", but a quoted price is per **line** unit.
  - **Plan:**
    - outbound: the `avg_cost` used;
    - per stock unit: the supplied `unit_cost`;
    - quoted price and explicit value: `ROUND(|value| / |quantity|, 4)`. For AC-25 that is 48000/288 = 166.6667;
    - value-only `correction`: `NULL`, because there is no divisor. So `unit_cost` is nullable.
  - The line-unit price is never stored in that column: two readings of one column name is the 24× error §6.5 warns about.
  - A derived `unit_cost` outside `DECIMAL(18,4)` (a tiny quantity carrying a large value) is refused `value_out_of_range`.
- **F-4 (amend AC-1, AC-10 and AC-42): `avg_cost` needs a "no last value" state.**
  - D-7 falls back to `products.cost_price` "where there is no last value".
  - **Plan:**
    - `avg_cost` is nullable, and `NULL` until the first derivation or fallback;
    - the read API returns `null` for it;
    - a replayed posting returns `avgCost = null`, because the original row did not store the level's average and the current one is not "the original" (AC-42 lists id, cost, value and balance only).
- **F-5 (amend AC-50's wording): "no code path reads `stock_levels` without a lock" conflicts with AC-52.**
  - A deadlock-free first write needs to know whether the row exists before taking the lock. Under REPEATABLE READ, a `FOR UPDATE` on a missing key takes a gap lock, and two first writers then deadlock on their inserts. InnoDB kills one whole transaction, which is the caller's sale.
  - **Plan:** one plain **key-only probe** (`id`, `location_id`, `product_id`; never a figure), then insert the missing rows, then lock every pair. The writer reads no quantity, value or cost from an unlocked row, and step 9's shape test asserts that.
  - **Amend:** change AC-50 to "no figure on `stock_levels` is read without a lock".
- **F-6 (serious, edits a qa-accountable T-028 file): `QaCustomersSourceRulesTest` claims `balance_after` across the whole tree.**
  - `stock_movements.balance_after` is a §6.5 column. Its only writer is this task's writer, and its readers are this task's reads and invariants.
  - **Plan (step 1):** exclude `packages/inventory/src` from the customers scan **for the `balance_after` token only**. The customers scan keeps policing the token everywhere else, and its other three tokens everywhere, `packages/inventory/src` included. A control plants `balance_after` in a scratch `packages/organization/src` file and proves it is still reported. `QaInventorySourceRulesTest` (step 17) takes over `balance_after` inside inventory.
  - Host controllers stay free of the token by construction (Ruling 8), so `modules/host/app` needs no exclusion.
  - **`lead` signs off** on editing a qa-accountable instrument.
- **F-7 (serious for test honesty): the SQLite stand-in does not store `DECIMAL(18,4)` faithfully.**
  - Laravel maps `decimal` to `numeric` on SQLite. NUMERIC affinity stores `166.6667` as a REAL, and PDO SQLite on PHP 8.2 returns it as a PHP `float`.
  - Above about 15 significant digits a value is lossy (`99999999999999.9999` reads back as `1.0E+14`), and `SUM()` is a float sum.
  - **Plan (Ruling 3):**
    - one boundary function, `Support\Decimal::fromColumn(mixed, string $driver)`, is the only place a float is accepted, and **only when the driver is `sqlite`**. On any other driver a float throws `LogicException`;
    - stand-in fixtures use values of 12 significant digits or fewer, or integer values (exact in NUMERIC);
    - the 14-integer-digit edges of AC-17 and AC-23 are proven pure (step 8), end to end with integer-valued seeds (step 9), and on the engine (step 18).
  - The NFR "no float in any path" therefore has exactly one named exception, and step 17's scan enforces it.
- **F-8 (amend AC-21): sign and zero rules for `value` and `cost_quantity`.**
  - **Explicit value on `production_in` and `production_out`:** an unsigned magnitude, zero allowed (a by-product of no value). The stored sign follows the direction.
  - **Explicit value on `correction`:** signed. On a value-only correction it must be non-zero (AC-19).
  - **`cost_quantity` on quoted price:** unsigned, **zero allowed** (a receipt made only of free goods moves quantity at no money).
  - **`cost_quantity` on per stock unit:** must equal `|quantity|`, otherwise `invalid_cost`. The spec names no reason for the mismatch.
  - In every case: at most 4 places and 14 integer digits, never rounded; a breach is `invalid_cost`.
- **F-9 (amend the closed reason list): there is no reason for a malformed `already_happened`.**
  - **Plan:** a non-boolean `already_happened` is refused with a 24th reason, `invalid_flag`.
  - Malformed ids map to the existing reasons: `location_id` to `location_not_live`, `product_id` to `product_not_found`, `employee_id` to `unknown_employee`.
- **F-10 (wording, AC-2): "closed enum" means VARCHAR(30) plus `Contracts\Inventory\MovementType`, the 18 cases.**
  - No engine `CHECK`: adding a value later would be a validating table rebuild on a large ledger, which is the cost AC-35(b) exists to avoid.
  - Closure is enforced by the one writer (`MovementType::tryFrom`, which is case-sensitive) and the step 17 scan.
- **F-11 (completeness, AC-2 and AC-4): build §6.5's full column and index set.**
  - **Indexes:** §6.5 lists five non-unique indexes, and AC-4 names three of them. This plan builds all five, adding `(batch_id)` and `(product_id)`. Adding an index to a large append-only table later costs more than an index on an empty one, and FP-252's foreign key on `batch_id` needs it.
  - **Column widths:**
    - `reference_type` is VARCHAR(40) (§6.5, not T-028's 50);
    - `notes` is VARCHAR(500), so the 500-character bound (D-24) is also the column. It is counted with `mb_strlen`, and **invalid UTF-8 is refused `invalid_notes`**. Strict MySQL rejects invalid UTF-8 with a 500, which is the T-028 W-6 class.
- **F-12 (wording, AC-14): what a canonical ULID is.**
  - **Plan:** `\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z`. A first character of 8 or above overflows the 48-bit timestamp, so it is not a ULID.
  - The anchors are `\A…\z`, never `^…$`, because `$` matches before a trailing newline. The T-028 parser relies on `BigDecimal` to reject `"5\n"`, and this plan does not rely on that.
  - Laravel's `Str::isUlid` accepts lower case, so it is not used.
- **F-13 (confirm): no `audit_logs` row per movement.**
  - T-028 wrote one audit row per ledger entry. The spec is silent here.
  - The stock ledger is itself append-only, attributed (`employee_id`) and timestamped, and a 50-line sale writing 50 audit rows would break the bounded-query NFR.
  - **Plan:** none. Adding one later is additive.
- **F-14 (state in the spec): a replay is decided before eligibility.**
  - Retrying an applied command whose product has since been soft-deleted, or whose location has been deactivated, returns `replayed = true` and does not refuse. It already happened, and refusing it would make a retry loop forever.
  - Order (Ruling 6): shape, then `duplicate_in_batch`, then the replay pre-check, then the lookups, then the lock and the arithmetic.
- **F-15 (confirm, AC-41): only a value-only correction is exempt from `insufficient_stock`.**
  - A `correction` that carries a negative quantity, and a `production_out`, remove stock and are guarded like any outbound movement. AC-41 says as much by naming only the value-only case. This plan makes it explicit and tests it.
- **F-16 (follow-up, not built): shipped code can strand stock today.**
  - T-014's `ChangeLocationStatus` can deactivate a location that holds stock, and D-11 then refuses every movement there, the count that would empty it included (FP-251 owns that guard).
  - Catalog's `UpdateProduct` can set `track_stock = false` or change `tracking_mode` on a product with stock, and every later refund is then refused `product_not_stocked`.
  - Both go to `lead` as follow-ups (section 10). Neither is built here (D-1).
- **F-17 (resolution, AC-62 and AC-63): pagination.**
  - **Page size** follows the project convention (`Kernel\Audit\PageSize::clamp`, `AccessInput::pageSize`). A missing, malformed, zero or negative size gives the default, and above the maximum gives the maximum. It is never refused.
  - **Cursors name a row and never a value:**
    - levels: `after_id`, a `stock_levels.id`, resolved server-side to its `(location_id, product_id)`;
    - movements: `before_id`, a `stock_movements.id`, resolved to its `(created_at, id)`.
  - A well-formed cursor that names no row is refused `validation`. A cursor at the last row gives an empty page.
  - **No read accepts a date**, so T-028's rollover-date class (`2026-02-30`) has no entry point.
- **F-18 (resolution of open question 4): write order is made reproducible by a clamped `created_at`.**
  - Under the level lock, `created_at = max(clock_now, level.last_movement_at + 1 ms)`.
  - Writers of one pair are serialised by that lock, so `created_at` is **strictly increasing per pair**, and `(created_at, id)` order equals write order without ever consulting `id`.
  - A burst runs ahead of the wall clock by at most 1 ms per movement in the same millisecond, and a clock that steps backwards cannot reorder a pair.
  - Rejected:
    - a monotonic ULID generator: it is monotonic within one process only;
    - a per-pair sequence column: AC-2's column list is exact.
- **F-19 (resolution of open question 6): the nightly check is scheduled.**
  - It runs `dailyAt('02:30')->withoutOverlapping()` in `InventoryServiceProvider::boot()`, the `audit:archive` precedent, and inherits FP-319: no scheduler runs in production yet, so until FP-319 lands it runs only when invoked.
  - The 500-pair default lives in `modules/host/config/inventory.php` as `invariants.sample_pairs`, beside `page_size` 50 and `max_page_size` 100. That is the `customers.php` precedent: no package ships its own config.
  - Step 0 checks `schedule:list` for a clash at that time.
- **F-20 (resolution): placement.**
  - A new path package `packages/inventory` (`flexipos/inventory`, `Flexipos\Inventory\`). `docs/architecture.md` §2's Inventory module owns "stock levels, the stock ledger".
  - The published contract is `Flexipos\Contracts\Inventory\*`.
  - Finance owns the reconciliation of `SUM(total_value)` and the future `journal_entry_id`. Nothing here touches Finance. T-032 (chart of accounts, in parallel) adds `products.inventory_account_id`, which this task does not read.
- **F-21 (resolution): the permission key.**
  - `stock.view`: module `inventory`, group `stock`, description "Read stock levels, values and the movement history.", `isBranchScoped = false`.
  - It matches `PermissionDeclaration::KEY_PATTERN` and the `<group>.view` spelling of `branches.view` and `locations.view`. It is declared as the constant `InventoryPermissions::STOCK_VIEW` and used only through it.

### 0.3 Answers to `ba`'s open questions that fall to the architect

Question numbers are revision 1's. Revision 2 renumbered them: FP-179 is now Open question 1, and old questions 4 and 6 are answered as question 5.

| Q | Answer | Now |
|---|---|---|
| 4 (AC-56 ordering) | F-18: the clamped `created_at`, under the lock | AC-56, D-46 |
| 5 (FP-179) | F-1: **not waived.** Gate G-179 | AC-77, D-32, Open question 1 |
| 6 (schedule, 500 default) | F-19 | D-46 |
| Placement | F-20 | D-46 |
| Key spelling | F-21: `stock.view` | AC-9 |
| Query budget (NFR) | Ruling 6.6 | NFR "the architect sets the budget" |

### 0.4 The T-028 review classes, ruled out by construction

| T-028 class | How T-031 cannot repeat it |
|---|---|
| **R-1:** a replay that silently does nothing when it should refuse; caller-forgeable keys | No HTTP write route (D-3, AC-58). No internal-only `reference_type` exists for a caller to pre-seed: T-031 has no internal callers at all. `reference_type` is a **closed pairing** per type (D-13). Every posting carries `replayed`, and the contract docblock says a caller must check it (AC-49). A mismatched replay is `replay_conflict` (AC-43, F-2) |
| **Case-insensitive collation bypass of a reserved value** | `type` is parsed by `MovementType::tryFrom` (case-sensitive) and `reference_type` is compared with `===` against the pairing map **before any SQL**, so only canonical lower-case text is ever stored. Every id column is `ascii_bin` (`IdentifierColumn`), and lower-case ids are refused, never folded (AC-14). A dataset in step 7 refuses `SALE`, `Sale`, `sale ` (trailing space: MariaDB's PAD SPACE collations would equate it), `sale\n`, a full-width `ｓａｌｅ`, and the same variants of `reference_type` |
| **W-1:** a plain re-read in the backstop cannot see the winner | The backstop re-read is a **locking** read. `sharedLock()` is used, not `lockForUpdate()`: InnoDB leaves a shared lock on the duplicate record, and two losers upgrading S to X would deadlock each other. Tested through a stale pre-check seam plus a SQL-shape assertion (step 10), and two-connection on the engine (step 18) |
| **W-2:** an engine test that cannot run or proves nothing | No `insertGetId` on a ULID key. Ids are built first. Connection B **calls `StockLedgerWriter` itself** (step 18) |
| **W-3:** an exemption that cannot tell a read from a write; too narrow a scan | There is **no per-file exemption** except the writer. The rules are shape-based over `packages/*/src`, `modules/*/src` and `modules/host/app`, each with a planted control (Ruling 9) |
| **W-4:** a read with no lock | Products, locations and employees are read **with `sharedLock()`** inside the writer's transaction, so a concurrent soft-delete or deactivation serialises with the movement. Levels are read `FOR UPDATE` (Ruling 6) |
| **W-5:** edits of a dead record | Soft-deleted or non-stocked products, and dead or inactive locations, are refused (AC-15, AC-16). Unknown and soft-deleted employees are refused (AC-22) |
| **W-6:** values reaching the database unvalidated | Every input is bounded before any query: quantity and money at 4 places and 14 integer digits (AC-17), ids by regex (F-12), notes at 500 characters and valid UTF-8 (F-11). Results are range-checked before the insert (AC-23, F-3). **No caller-supplied date exists** (D-17), and `created_at` in a command is `unknown_field`. A command carrying `created_at: "2026-02-30 00:00:00.000"` is a named dataset row in step 7 |
| **The `(float)` suggestion** | No float anywhere except `Decimal::fromColumn` on SQLite (F-7). Enforced by step 17 |

### 0.5 Rulings

**Ruling 1: placement and boundary.**
- `packages/inventory`, reached from outside only through `Flexipos\Contracts\Inventory\*`.
- Deptrac follows the T-027/T-028 shape: `Package_Inventory: [Package_Kernel, Package_Contracts]`, and the tests layer adds `Package_Inventory` and `Package_Access`.
- `HostApp` and `HostTests` gain the layers. `Module_Demo` is **not** granted `Package_Inventory`.
- `Support/` (`TenantConnection`, `Identifier`, `Decimal`, `Pager`) is the **ninth copy** (FP-331).

**Ruling 2: the published contract** (`packages/contracts/src/Inventory/`, plain PHP, 6 files).

| Symbol | Shape |
|---|---|
| `StockLedger` | `post(StockMovementCommand $c): StockPosting` and `postBatch(list<StockMovementCommand> $cs): list<StockPosting>` (input order; an empty list returns `[]`). Both throw `StockLedgerRefused`. The docblock states: the **only** way to change `stock_levels`; quantities are base (stock unit) only; it joins the caller's open transaction on the tenant connection and never commits or rolls it back; lock order (levels before `customers`, §12.1); the replay fingerprint (AC-42, D-33); **check `replayed`** (AC-49); no audit row is written (AC-76) |
| `StockMovementCommand` | final, private constructor, `static fromArray(array $fields): self`. It refuses a non-string key and any key outside the 13 (`location_id`, `product_id`, `type`, `quantity`, `unit_cost`, `cost_quantity`, `value`, `reference_type`, `reference_id`, `reference_line_id`, `employee_id`, `notes`, `already_happened`) as `unknown_field`, naming it (AC-11). Every property is `mixed`, so a float or a wrong type becomes a **named refusal** in the writer and never a `TypeError` |
| `MovementType` | backed enum, exactly §6.5's 18 values |
| `StockPosting` | readonly: `movementId`, `locationId`, `productId`, `MovementType $type`, `quantity`, `?unitCost`, `value`, `balanceAfter`, `?avgCost` (canonical 4-place strings), `bool $replayed` |
| `StockRefusal` | the 23 spec reasons plus `invalid_flag` (F-9) |
| `StockLedgerRefused` | `RuntimeException` with `StockRefusal $reason`, `?string $field`, `?int $commandIndex`, `?string $existingMovementId` (`replay_conflict` only), `?string $onHand` (`insufficient_stock` only). No other row's data |

**Ruling 3: decimals** (`Support\Decimal`, `brick/math` `BigDecimal`).
1. **Input:** an `int` with `abs ≤ 99999999999999`, or a string matching `\A-?\d{1,14}(\.\d{1,4})?\z` (signed) or `\A\d{1,14}(\.\d{1,4})?\z` (unsigned). Anything else is refused and never rounded, including a float, `1e3`, `1,000`, `+5`, `""`, `"5\n"`, 5 places and 15 integer digits.
2. **Arithmetic:** exact. Rounding happens only where §6.5 rounds: `money_in`, `line_cost`, the derived `avg_cost` and the derived `unit_cost`. Each rounds to scale 4 with `RoundingMode::HalfUp`, applied to the **magnitude** before the sign. Everything else goes to scale 4 with `Unnecessary`, so an accidental need to round throws.
3. **Range:** every stored figure is at most `99999999999999.9999` in magnitude. A result outside it is `quantity_out_of_range` or `value_out_of_range`.
4. **Output:** a canonical 4-place string. Zero is `0.0000`, never `-0.0000`.
5. **From the database:** `fromColumn(mixed, string $driver)` as F-7. Ints and strings go through 1, with a corrupt stored value throwing `LogicException`, never a refusal. A float is accepted only on `sqlite`, via `sprintf('%.4F')`.

**Ruling 4: the type table** (`Ledger\TypeRules`, pure; the single statement of §6.5's table in code).

| Types | Reference type | Direction of the quantity supplied | Cost shape |
|---|---|---|---|
| `opening`, `grn` | `stock_adjustment`, `grn` | magnitude > 0, inbound | quoted (`unit_cost`, `cost_quantity`) |
| `sale_refund`, `sale_void` | `sale` | magnitude, inbound | per stock unit, **or none** (then `avg_cost`) |
| `transfer_in` | `stock_transfer` | magnitude, inbound | per stock unit (required) |
| `production_in` | `stock_production` | magnitude, inbound | explicit `value` ≥ 0 |
| `sale`, `purchase_return`, `wastage`, `expiry`, `transfer_out` | `sale`, `purchase_return`, `stock_adjustment` ×2, `stock_transfer` | magnitude, outbound | **none** (`avg_cost`) |
| `production_out` | `stock_production` | magnitude, outbound | explicit `value` ≥ 0 |
| `adjustment` | `stock_adjustment` | signed, non-zero | positive: quoted. Negative: none |
| `count` | `stock_count` | signed, non-zero | positive: per stock unit. Negative: none |
| `correction` | `stock_adjustment` | signed; zero only with a non-zero `value` | explicit signed `value` |
| `grn_return` | | | refused `type_has_no_document` |
| `reservation`, `reservation_release` | | | refused `type_not_supported` |

`excludedFromOnHand()` returns exactly `[Reservation, ReservationRelease]`. Both invariants read it, so the exclusion has one home (AC-66 to AC-69).

**Ruling 5: the arithmetic** (`Ledger\LevelArithmetic`, pure).
- `apply(LevelState $locked, ValidatedMovement $m, string $fallbackCost, bool $mayGoNegative): MovementOutcome`.
- `LevelState` holds `onHand`, `totalValue`, `?avgCost`, `?lastMovementAt`.
- **Inbound:**
  - `money_in` is `ROUND(unit_cost × cost_quantity, 4)` for quoted, `ROUND(unit_cost × |q|, 4)` for per stock unit, `value` for explicit, and `ROUND(|q| × cost, 4)` for no cost. That cost is `avgCost`, or `fallbackCost` when it is `NULL`;
  - `total += money_in`, `onHand += |q|`.
- **Outbound:**
  - the cost is `avgCost`, or `fallbackCost` when `NULL`, in which case it is also written as the level's `avg_cost` (AC-30);
  - `line_cost` is `ROUND(|q| × cost, 4)`, or `value` for `production_out` and a quantity-carrying correction;
  - `total -= line_cost`, `onHand -= |q|`.
- **Value-only:** `total += value`, and on-hand is unchanged.
- **Guard:** the new on-hand is below 0, the movement removes stock, and `mayGoNegative` is false, so the outcome is `insufficient_stock`, naming the locked on-hand. `mayGoNegative` is `location.allow_negative_stock || already_happened`. Equal to zero is accepted.
- **Derivation:** if the new on-hand is above 0 **and** `total / onHand` is above 0, then `avgCost = ROUND(total / onHand, 4)`. Otherwise it holds (D-7). **There is no write-off and no tolerance test** (D-8).
- **Ranges:** each figure is checked (Ruling 3.3).
- `fold(list<MovementOutcome>)` gives the running balances. It exists **only** as the invariant tests' oracle, and no handler calls it.

**Ruling 6: the writer** (`Ledger\StockLedgerWriter::post(Connection, list<StockMovementCommand>): list<StockPosting>`, the only code that writes either table).
1. **Pure, before any query.** `Ledger\CommandValidator` turns each command into a `ValidatedMovement` or a refusal carrying its index. The check order is fixed so tests can pin the first reason:
   - type;
   - reference type;
   - references;
   - quantity form;
   - direction and zero;
   - cost shape;
   - `already_happened`;
   - notes.

   Then `duplicate_in_batch` on the full key (AC-46). This order, and the order of 2 and 3 below, is **AC-74's order of decision**.
2. **Inside `$connection->transaction()`** (a savepoint when the caller already has one; AC-54), the **replay pre-check**: one plain read, `whereIn('reference_line_id', …)`, matched on the full key in PHP. A fingerprint match (AC-42, D-33) gives that command's posting with `replayed = true` and `avgCost = null`. It then **takes no further part**: no lookup, no level row, no update. A mismatch gives `replay_conflict` (AC-43).
3. **Lookups for the rest, with `sharedLock()`, one query each:**
   - `products` joined to `units` on `stock_unit_id` (eligibility, `precision`, `cost_price`);
   - `locations`;
   - `employees`, only if any command names one.

   This raises `product_not_found`, `product_not_stocked`, `tracking_not_supported`, `fractional_base_quantity`, `location_not_live` and `unknown_employee`.
4. **Levels, for the distinct pairs of the non-replayed commands, sorted ascending with `strcmp` on `(location_id, product_id)`.** That is byte order, which matches `ascii_bin` and SQLite's BINARY collation.
   - One key-only probe (F-5).
   - For each missing pair, in order: `INSERT` a zero row, and **catch `UniqueConstraintViolationException`** (a concurrent first writer won). Never `insertOrIgnore`: MySQL's `IGNORE` also downgrades foreign-key and truncation errors to warnings.
   - For each pair, in order: `SELECT * … FOR UPDATE`. **Every figure used from here on comes from these locked rows** (AC-50).
5. **For each command, in input order:**
   - `LevelArithmetic::apply` on the pair's in-memory locked state;
   - `created_at = max(now, lastMovementAt + 1 ms)` (F-18);
   - `INSERT` the movement, with its id from an injected `MovementIds` (default `Str::ulid()`);
   - on `UniqueConstraintViolationException`, re-read by the full key with **`sharedLock()`** and resolve by AC-42 and AC-43. A replay **does not advance** the pair's state;
   - otherwise advance the state.
6. **One `UPDATE` per touched pair**, `WHERE id = :level_id`: `quantity_on_hand`, `total_value`, `avg_cost`, `last_movement_at`, `last_counted_at` (only when a `count` was written; AC-39) and `updated_at`. `quantity_reserved` and `quantity_incoming` are never written.

   **Query budget** (asserted exactly by step 11): with N commands, K distinct pairs, M of them first-ever, and B backstop hits, there are at most `4 + M + 2K + N + B` statements inside the transaction. That counts:
   - the replay pre-check;
   - 3 lookups;
   - the probe;
   - M inserts;
   - K locks;
   - N inserts;
   - K updates;
   - B re-reads.

   Nothing in the writer is per command except the movement insert.
7. Any refusal in steps 2 to 6 throws inside the closure, so the savepoint or transaction rolls back, including a zero row inserted in step 4 (AC-24).

**Ruling 7: reads** (three slices, `Features/{GetStockLevel, ListStockLevels, ListStockMovements}`).
- **Get:** by `(location_id, product_id)`. A missing pair is not found, never zeros (AC-61).
- **Levels list:** filters `location_id`, `product_id`, `negative_only` (`true` or `false` exactly). Order `(location_id, product_id)`. Cursor `after_id` (F-17).
- **Movements list:** filters `location_id`, `product_id`, `type` (one of the 18), and `reference_type` with `reference_id`. `reference_type` must be a value of the pairing map, and a `reference_id` without a `reference_type` is refused. Order `created_at DESC, id DESC`. Cursor `before_id`.
- A malformed id or filter value is refused `validation`.
- Views (`Support\LevelView`, `Support\MovementView`) project rows through a **constant column list**. Decimals use `Decimal::fromColumn` and come out as 4-place strings. `avg_cost` and `unit_cost` may be `null`.
- The movement view omits `batch_id`, `serial_id`, the generated keys and the `[SYNC]` columns. No unit appears anywhere.
- No read writes.

**Ruling 8: HTTP** (the T-014 `packages/organization/routes/api.php` shape). `packages/inventory/routes/api.php`, mounted by the provider: `Route::middleware(['api', RequireTenantToken::class])->prefix('api/v1/inventory')`.
- `GET /stock-levels` gives `inventory.stock-levels.list`.
- `GET /stock-levels/{location}/{product}` gives `inventory.stock-levels.get`.
- `GET /stock-movements` gives `inventory.stock-movements.list`.

Each route carries `RequireTenantPermission::class.':'.InventoryPermissions::STOCK_VIEW`. There are **no** `POST`, `PUT`, `PATCH` or `DELETE` routes (AC-58).
- The controllers (`modules/host/app/Http/Controllers/Inventory/`) pass the handler's already-projected arrays through unchanged, and never name a maintained column (F-6, Ruling 9).
- `App\Http\Responses\InventoryRefusals` maps read refusals to 404 and 422. It follows `OrganizationRefusals`, plus whatever `ErrorCatalogue` registration step 0 finds the shipped surfaces use.

**Ruling 9: the source rules** (step 17, `QaInventorySourceRulesTest`). The scan set is `packages/*/src`, `modules/*/src` and `modules/host/app` (`modules/host/database` is excluded by path). All checks go through `SourceRules::codeOnly`.
- **(a) Ownership:** outside `packages/inventory/src`, no file names `stock_levels` or `stock_movements`.
- **(b) Append-only (AC-57):**
  - no file chains `table('stock_movements')` into `update`, `delete`, `upsert`, `updateOrInsert`, `truncate`, `increment`, `decrement`, `forceDelete`, `insertOrIgnore` or `insertUsing`;
  - no string literal contains `UPDATE`, `DELETE FROM`, `REPLACE INTO`, `TRUNCATE`, `INSERT … ON DUPLICATE` or `ALTER TABLE` followed by `stock_movements`;
  - this holds **in every file, the writer included**.
- **(c) One writer (AC-59):** outside `Ledger/StockLedgerWriter.php`, **no file that names either table contains any write verb at all**. This is file-level co-occurrence, which is conservative and blind to how the statement is split across lines.
- **(d) Maintained tokens** (`quantity_on_hand`, `total_value`, `avg_cost`, `last_movement_at`, `last_counted_at`, and `balance_after` for inventory):
  - outside the writer, each occurrence must be a **property read** (`->token`), a `where(`/`orderBy(`/`orderByDesc(` first argument, or an element of the `LevelView::COLUMNS`/`MovementView::COLUMNS` constant lists (exact shape);
  - everything else is flagged: an array key (`'token' =>`), an `increment` or `decrement` argument, a raw SQL string, a `->token =` assignment.
- **(e) No float:** no `(float)`, `floatval(`, `float` type declaration or float literal in `packages/inventory/src`, except `Decimal::fromColumn`.
- **(f) No surface beyond reads:** no `Cache::`, `dispatch(`, `ShouldQueue`, `HookGateway` or `outbox` in the package; the route file declares `get` only.
- **(g) Contracts purity:** `packages/contracts/src/Inventory` imports nothing outside contracts and PHP core.

Each rule has a red-first control on a scratch file. The controls include a **write inside a copy of a read-exempt shape** (`'quantity_on_hand' =>` inside a file using `LevelView::COLUMNS`), the W-3 proof, and a scratch file in `packages/organization/src`, which proves the scan reads beyond this package.

**Ruling 10: the nightly check** (`Features/CheckStockInvariants`, read-only).
- **Check 1 and check V:**
  - one grouped `SUM(quantity), SUM(value)` over `stock_movements`, `WHERE type NOT IN (TypeRules::excludedFromOnHand())`, grouped by pair;
  - one pass over `stock_levels`;
  - both compared in PHP with `BigDecimal::compareTo`, **exactly**.
  - A level with non-zero on-hand and no movements, and movements with no level, are findings.
- **Check 2:**
  - the pairs are the explicit list (`--pair=LOC:PROD`, repeatable), `--all-pairs`, or a sample of `invariants.sample_pairs` (500);
  - the sample is levels ordered by `id`, starting at a random ULID and wrapping (one query, no `ORDER BY RAND()`);
  - for each pair, the **whole history** is streamed in `(created_at, id)` order with the exclusion, keeping a running `BigDecimal` sum;
  - the first row where the sum differs from `balance_after` is one finding, naming that movement's id.
- **`stranded_value`:** on-hand 0 and value not 0. Informational, and it never fails the run (AC-71).
- **Not run:** each tenant's result lists the four checks it did not run, with their owners (AC-72).
- **Command:** `stock:check-invariants {--tenant=*} {--pair=*} {--all-pairs}`.
  - It runs every serving tenant in turn through `Tenancy::run`. A tenant that throws is a `check_error` finding (exception class only), and the run continues.
  - Output is one JSON document per tenant.
  - It exits non-zero on any failing finding or `check_error`.
- **Read-only:** proven by a query listener that sees only `select` statements, plus unchanged row checksums (AC-65).

**Ruling 11: test cost.** This is the T-028 Ruling 12 shape:
- pure dataset tests carry most cases;
- one fixture-backed file per slice;
- the package's own tests run within each step, and `composer check` runs at each chunk boundary;
- **if a chunk adds more than 10 % to the `test` step, stop and report to `lead`** (FP-328).

**Ruling 12: the vocabulary sweep.** Before step 2, `dev` checks every name this task adds against `QaVocabularyRenameSweepTest`'s retired spellings: the 18 enum values, the package, namespace, layer, config, command, route and permission names. Enum values are referenced as `MovementType::Case`, never as dataset keys. Every plan or doc edit **describes** the retired vocabulary rather than quoting it (memory note: the gate sweeps the working tree).

---

## 1. Approach summary

1. A new `packages/inventory` holds two tenant tables, built column for column from §6.5: `stock_levels` and `stock_movements`. `stock_movements` carries the inert `batch_id`/`serial_id`, the two generated `'-'` keys and the full five-column idempotency key, with no unit column anywhere.
2. **One writer** is reached only through `Contracts\Inventory\StockLedger`. It validates purely, decides replays first, shared-locks the referenced rows, locks levels in ascending pair order, computes from locked values only, inserts, and updates each level once.
3. A pure `TypeRules` table and a pure `LevelArithmetic` are the only places that choose a quantity, a cost or a sign. `total_value` is the accumulator, and `avg_cost` is derived from it.
4. A replay with the same fingerprint returns the original with `replayed = true`. Any other reuse of the key is `replay_conflict`. The race backstop re-reads with a locking read.
5. Write order per pair is made strictly monotonic by clamping `created_at` under the lock.
6. Three read endpoints sit behind `stock.view`, keyset-paged, with decimals as 4-place strings.
7. A scheduled, read-only `stock:check-invariants` runs invariant 1, check V, sampled invariant 2 and `stranded_value` per tenant, and says what it did not run.
8. Shape-based source scans prove append-only and one writer across the whole tree. An engine test holds the concurrency proofs for the day `ENGINE_HOLD` lifts.

## 2. Alternatives rejected

- **`created_at` in the idempotency key** (the FP-179 "fix"): a replay at a later millisecond becomes a new row (D-21).
- **A per-pair sequence column, or a monotonic in-process ULID** for AC-56: AC-2's columns are exact, and an in-process generator is not monotonic across processes (F-18).
- **`SELECT … FOR UPDATE` before inserting a missing level:** the gap lock deadlocks two first writers (F-5).
- **`INSERT … ON DUPLICATE KEY UPDATE` or `upsert` to create the level:** a known deadlock source with two unique indexes, and an insert attempt on every write.
- **`insertOrIgnore`:** it hides FK and truncation errors (W-6 class).
- **A typed command DTO:** a float or an unknown field would surface as a `TypeError`, not the named refusal AC-11 and AC-17 require (Ruling 2).
- **An engine `CHECK` for the type enum:** a validating rebuild to add a value (F-10).
- **One audit row per movement:** F-13.
- **SQL `SUM` compared in SQL** for the invariants: it is float on the stand-in (F-7). The sums are read back and compared in PHP.
- **A `modules/inventory` leaf module:** Sales, Purchasing and Production all call the writer (T-027 Ruling 1's reasoning).

## 3. Files to change / create

`dev` writes every file. `Qa*` files are `qa`-accountable.

### `packages/contracts/src/Inventory/` (new)
The 6 files of Ruling 2.

### `packages/inventory` (all new)

| Path | What |
|---|---|
| `composer.json` | `flexipos/inventory` 0.1.0, requiring `flexipos/contracts` and `brick/math: ^0.14` |
| `routes/api.php` | Ruling 8 |
| `src/InventoryServiceProvider.php` | binds `StockLedger` to `Ledger\ContractStockLedger`; implements `DeclaresPermissions`; loads routes; registers and schedules the command (F-19) |
| `src/Ledger/{StockLedgerWriter,CommandValidator,ValidatedMovement,TypeRules,CostShape,LevelArithmetic,LevelState,MovementOutcome,MovementClock,MovementIds,ContractStockLedger}.php` | Rulings 4 to 6 |
| `src/Features/{GetStockLevel,ListStockLevels,ListStockMovements}/…` | Ruling 7 |
| `src/Features/CheckStockInvariants/{CheckStockInvariants,CheckStockInvariantsHandler,CheckStockInvariantsCommand,TenantInvariantReport,InvariantFinding,PairSample}.php` | Ruling 10 |
| `src/Support/{TenantConnection,Identifier,Decimal,Pager,Page,LevelView,MovementView}.php` | Rulings 3, 7; FP-331 |
| `src/Registry/InventoryPermissions.php` | F-21 |
| `src/Exceptions/{InventoryRefused,InventoryRefusal}.php` | read-side `validation`, `not_found` |
| `tests/Support/{InventorySeed.php,inventory-fixture.php}` | raw-insert seeds: unit (precision 0 and 3), products (each eligibility case), locations (allow and forbid negative, inactive, deleted), employee |
| `tests/…` | one mirrored file per class or slice, as listed in each step |

### `modules/host`

| Path | What |
|---|---|
| `config/inventory.php` | `page_size` 50, `max_page_size` 100, `invariants.sample_pairs` 500 |
| `database/migrations-tenant/<prefix>01_create_stock_levels_table.php`, `<prefix>02_create_stock_movements_table.php` | `@phase expand`, no `down()`. The prefix is chosen in step 0 so it sorts after every tenant migration on the rebased tip (provisionally `2026_11_15_0031`) |
| `app/Http/Controllers/Inventory/{GetStockLevelController,ListStockLevelsController,ListStockMovementsController}.php` | Ruling 8 |
| `app/Http/Responses/InventoryRefusals.php` | Ruling 8 |
| `tests/Feature/QaInventorySourceRulesTest.php` | step 17 |
| `tests/Feature/InventoryHttpTest.php` | step 14 |
| `tests/Feature/InventoryInvariantsCommandTest.php` | step 16 |
| `tests/Engine/InventorySchemaEngineTest.php` | step 18 |

## 4. Data / API changes

**Schema:** two tenant tables. No master change, and no existing table is altered.

| Table | Columns as built | Keys and indexes |
|---|---|---|
| `stock_levels` | `id`, `location_id`, `product_id` (ULIDs); `quantity_on_hand` DECIMAL(18,4) default 0; `quantity_reserved` DECIMAL(18,4) default 0; `quantity_incoming` DECIMAL(18,4) default 0; `total_value` DECIMAL(18,4) default 0; `avg_cost` DECIMAL(18,4) **NULL** (F-4); `last_movement_at` DATETIME(3) NULL; `last_counted_at` DATETIME(3) NULL; `created_at`, `updated_at` DATETIME(3) | unique (`location_id`, `product_id`); index (`product_id`); FKs `location_id` to `locations`, `product_id` to `products` (RESTRICT) |
| `stock_movements` | `id`; **[SYNC]**: `origin` VARCHAR(30) default `online`, `terminal_id` and `device_id` (ULID NULL, no FK), `client_seq` BIGINT NULL, `client_created_at` DATETIME(3) NULL, `sync_status` VARCHAR(30) default `synced`, `synced_at` DATETIME(3) NULL; `location_id`, `product_id`; `batch_id`, `serial_id` (ULID NULL, **no FK**, D-2); `type` VARCHAR(30); `quantity` DECIMAL(18,4); `unit_cost` DECIMAL(18,4) **NULL** (F-3); `value` DECIMAL(18,4); `balance_after` DECIMAL(18,4); `reference_type` VARCHAR(40); `reference_id` ULID; `reference_line_id` ULID **NOT NULL**; `batch_key`, `serial_key` via `IdentifierColumn::sentinel`; `employee_id` ULID NULL; `notes` VARCHAR(500) NULL; `created_at` DATETIME(3). **No** `updated_at`, `deleted_at` or `journal_entry_id` | **unique (`reference_line_id`, `product_id`, `type`, `batch_key`, `serial_key`)**; indexes (`reference_type`, `reference_id`), (`location_id`, `product_id`, `created_at`), (`created_at`), (`batch_id`), (`product_id`) (F-11); FKs `location_id`, `product_id`, `employee_id` (RESTRICT); none on `batch_id`, `serial_id` or the reference pair |

Notes on the schema:
- **5 foreign keys**, all owned by newly created tables, so `SourceRules` AC-34 holds.
- **Precision map** for `TenantDecimalPrecisionTest`: every one of the 9 decimal columns is (18,4). There is no new pair.
- `APP_REQUIRED_SCHEMA_VERSION` goes from the rebased value to that value + 2 (51 → 53 if T-028 is the tip). The catalogue is republished with `schema:publish --write-fixture`, never hand-merged.

**Contracts:** Ruling 2. **HTTP:** three `GET` routes (Ruling 8); `docs/api/openapi.v1.json` is regenerated with `api:openapi --output`. **Console:** `stock:check-invariants`, scheduled daily. **Config:** `inventory.php`. **Permission:** `stock.view`. **Events, outbox, cache, hooks, jobs:** none (D-27). **Dependencies:** the path package only; `brick/math` is already locked, and the `composer.lock` diff may add only the path package entry.

## 5. Implementation steps

These rules carry over from T-027 to T-030 unchanged:
- red-first, with a fixture or by leaving something out, and never by stubbing a guard to allow;
- the **red-list rule** after steps 1, 3, 4, 5, 12 and 14 (record the red list, compare it with section 8, and stop on anything that section does not name);
- no child processes;
- unique test basenames;
- list foreign `php.exe` processes before each gate run.

Mutations are run once, reverted, and recorded in `dev`'s hand-back with the red-then-green counts.

### Chunk A: reconciliation, plumbing, schema, static instruments

- [ ] **Step 0: rebase, reconcile, baseline.** *(No AC. Every part stops on a difference.)*
  - **0a. Rebase.**
    - With the user's permission obtained by `lead`, rebase this branch onto the newest **DONE** tip of the integration line that contains `20ad316` (T-028). If T-029, T-030 or T-032 have landed on that line by then, use the tip that includes them.
    - Resolve `docs/backlog.md` by keeping both sides' rows.
    - `git log --oneline` must show this task's spec commit on top, and the tree must contain `packages/{access,catalog,organization,customers}`.
    - Then `composer install`.
  - **0b. Reconciliation table** (in the hand-back). For every symbol below, compare what ships with what this plan writes. **Stop and report to `architect` on any difference that changes a step.** Renames are fixed in place.
    - **Kernel:**
      - `RunnerClock` (`fixedAt`, `now`, `timestamp`, `PRECISION = 'Y-m-d H:i:s.v'`);
      - `IdentifierColumn::{primary,required,nullable,sentinel}`;
      - `SourceRules::{inspect,codeOnly}` and AC-35(b);
      - `Kernel\Audit\PageSize::clamp`;
      - `Tenancy::run`;
      - `TenantFleet::servingTenantIds`.
    - **Access:**
      - `DeclaresPermissions`;
      - `PermissionDeclaration` (5 arguments, `KEY_PATTERN`);
      - `PermissionRegistry` and the sync command;
      - host `RequireTenantToken`, `RequireTenantPermission`, `AccessInput::pageSize`;
      - whether the owner role receives new keys on sync.
    - **Organization:** the `locations` columns; the route-file shape; `OrganizationRefusals`.
    - **Catalog:**
      - the `products` and `units` columns;
      - `Products\TrackingMode` cases (`quantity` must be one);
      - `SnapshotCalculator`'s Q-11 rule;
      - every token in `QaCatalogSourceRulesTest`.
    - **Customers:**
      - `CreditLedgerWriter`;
      - `QaCustomersSourceRulesTest`'s token list, scan set and exemption mechanism (F-6);
      - every other `Qa*SourceRulesTest`'s token list, checked against the tokens this plan uses: `cost_price`, `precision`, `track_stock`, `tracking_mode`, `allow_negative_stock`, the maintained columns.
    - **API:**
      - `ErrorCatalogue` and `DeclaresErrorCodes` (do read refusals need declared codes?);
      - `OpenApiCompletenessTest` and the `api:openapi` options;
      - the route sweeps (`QaRouteCrossTenantSweepTest` and the `Qa*HttpSurfaceTest` files) and what a new route requires of them.
    - **Testing:**
      - `EngineDatabase`, `EngineOnHold`, `ENGINE_HOLD`;
      - the tenant fixture T-028 used (`AccessTenantFixture` or its successor);
      - `schedule:list` for the 02:30 slot.
    - **Host literals:**
      - `APP_REQUIRED_SCHEMA_VERSION`;
      - the `tenantTreeTables()` count;
      - `MigrationTreeDisciplineTest`'s literal;
      - `TenantBaselineBuildsTest`'s FK inventory;
      - `QaToolchainRegistryCoverageTest`'s package list;
      - the last tenant migration filename (it sets the prefix).
  - **0c. Baseline.** `composer check`: record passed, failed and skipped, the `test` seconds, and the process list. The reference is T-028's QA round 3: **13 failed (pre-existing) / 38 skipped / 3483 passed, `test` 1178.84 s**. A different failed set is a stop.
  - **0d. FP-179 status.** Record the backlog row's text and whether any owner decision about it exists (see G-179). This only records; it does not decide.
  - **0e. Build from spec revision 2.** That is `71e4ed9`: AC-1 to AC-77, D-1 to D-49. Never build from the first draft (`96cbf18`) and never from this plan's paraphrase. Where an AC was reworded, the AC text wins.
  - **0f. `RunnerClock` can step backwards (N-1).** Confirm that `advanceSeconds(-n)` on a fixed clock moves it back. If it cannot, step 11 builds a second fixed clock at an earlier instant. That is a test-side change only; no kernel edit.
- [ ] **Step 1: package plumbing, and the F-6 scan scoping.** *(Groundwork; AC-59's instrument.)*
  - `composer.json`, an empty provider, `config/inventory.php`, the deptrac, PHPStan and `providers.php` edits (after `CustomersServiceProvider`), host `require` and `autoload-dev`, `composer update flexipos/inventory` (never `--lock`), `composer validate --no-check-publish`, and `'inventory'` in `QaToolchainRegistryCoverageTest`.
  - **`InventoryProviderTest`:** the provider is loaded and `BigDecimal` autoloads.
  - **Negative control:** a scratch class in `modules/demo/src` importing `Flexipos\Inventory\Ledger\StockLedgerWriter` fails deptrac, and one importing `Flexipos\Contracts\Inventory\StockLedger` passes. Delete both.
  - **F-6, approved in D-48:** in `QaCustomersSourceRulesTest`, exclude `packages/inventory/src` for `balance_after` only.
    - **The edit widens no customers exemption (N-5).** `QA_CUSTOMERS_MAINTAINED_COLUMN_EXEMPT` and the `Ledger`/`Loyalty` skip stay byte-identical; the diff shows only additions.
    - The exclusion is a **new, separate** per-token directory list (`balance_after` maps to `packages/inventory/src`). It is matched on the realpath prefix **with a trailing directory separator**.
    - **Control 1:** a scratch `packages/inventory/src/Scratch.php` containing `'balance_after' => 1` is not reported by the customers scan.
    - **Control 2:** the same file containing `'credit_balance' => 1`, `'loyalty_points' => 1` or `'loyalty_tier' => 1` **is** reported, for each of the three tokens.
    - **Control 3:** a scratch `packages/organization/src/Scratch.php` containing `'balance_after' => 1` **is** reported.
    - **Control 4:** a file at a path under `packages/inventory-x/src`, containing `'balance_after' => 1`, **is** reported (the prefix guard). It is passed in memory through the offenders function's `$files` argument, so no directory is created.
    - Delete the three scratch files. The lead's sign-off is recorded in D-48.
- [ ] **Step 2: contracts.** *(Groundwork for AC-10 to AC-12 and AC-49.)*
  - Ruling 2's 6 files, after Ruling 12's sweep.
  - **`InventoryEnumsTest`:** `MovementType` is exactly the 18 values; `StockRefusal` is exactly the 24.
  - **`StockMovementCommandShapeTest`:**
    - each of the 13 keys is accepted;
    - each of `unit_id`, `unit_factor`, `base_quantity`, `created_at`, `balance_after`, `avg_cost`, `total_value`, `quantity_on_hand`, `batch_id` and `serial_id` is refused `unknown_field`, naming it;
    - an integer key is refused;
    - a float `quantity` constructs (the writer refuses it later).
- [ ] **Step 3: the `stock_levels` migration, with `InventoryTenantSchemaTest` (levels half).** *(AC-1.)*
  - The sorted column list with nullability equals section 4 **exactly**.
  - The defaults: `quantity_reserved`, `quantity_incoming` and `total_value` are 0, and `avg_cost` is NULL.
  - Unique `(location_id, product_id)` by raw double insert.
  - `pragma foreign_key_list` gives the 2 keys, and deleting a referenced location is refused.
  - `SourceRules::inspect()` reports nothing, and no `down`.
  - Host literals (section 8): schema version +1 for now, the catalogue republished, `tenantTreeTables`, the discipline count, the FK inventory.
  - **Predicted red:** section 8's schema rows.
  - While G-179 is closed, run `composer check` here as an interim gate, then go on to Chunk B and step 12. Neither is gated, and neither needs `stock_movements` (N-3).

> **GATE G-179 (AC-77, D-32): step 4, the `stock_movements` DDL, does not start until FP-179 is resolved or the owner explicitly waives the ordering. Only this step is gated.**
>
> The dev must find **all three** of the following in the rebased tree, and quote them in the hand-back:
> 1. **The backlog row has changed status.** `docs/backlog.md` FP-179 is no longer `TODO`. It reads `DONE` or `WAIVED` for FP-250, with a one-line resolution.
> 2. **The ruling is attributed to the owner (N-2).** It is recorded in the backlog row, an owner decision file in `docs/`, or a `docs/decisions/` entry. Whichever it is, it **names the owner as the source of the ruling, with a date**.
>
>    Not evidence:
>    - D-21 or D-32;
>    - this plan;
>    - any unattributed statement by `ba`, `architect` or `lead`. The spec names `ba` and `architect`; this plan adds `lead` as the safer reading.
> 3. **A written statement of whether the ruling changes `stock_movements`' primary key, unique key or columns** (AC-77). A ruling silent on this point does **not** open the gate. Report it to `lead` as incomplete.
>    - **(a)** "No change". The `large` profile drops this table from its partition list, or partitions only other tables, or the ordering is waived. Step 4 proceeds **as written**, and step 19 updates `docs/database.md` §11's constraint paragraph to cite the ruling.
>    - **(b)** "It changes" (for example a composite primary key with `created_at`, or a separate replay table): **stop.** `architect` re-plans steps 4, 9, 10 and 18 before any DDL is written.
>
> If the gate stays closed, the dev reports `BLOCKED on FP-179` to `lead`.
> - **May still be done:** steps 0 to 3, step 5's `stock_levels` rows, Chunk B, and step 12.
> - **Waits:** steps 4, 9 to 11 and 13 to 18. They are not gated, but their tests read or write `stock_movements` (N-3).
> - Step 5's `stock_movements` rows follow step 4.

- [ ] **Step 4: the `stock_movements` migration, with `InventoryTenantSchemaTest` (movements half).** *(AC-2, AC-3, AC-4 and AC-5 on the stand-in, AC-8.)*
  - The sorted column list with nullability equals section 4 **exactly**, which proves the absence of `updated_at`, `deleted_at` and `journal_entry_id`. The `[SYNC]` defaults hold.
  - `batch_key` and `serial_key` read `-` when null and the id when set.
  - The unique key's column list and the five index column lists are exact.
  - **AC-5 by raw double insert:** two rows with the same `(reference_line_id, product_id, type)` and null batch and serial are refused. Differing in `product_id`, in `type`, or in `reference_line_id` is accepted. On the stand-in this is the generated column's behaviour. The **engine** proof is step 18.
  - The FK set equals the 3, and **no** FK exists on `batch_id`, `serial_id` or the reference pair.
  - **AC-8:**
    - `SourceRules` reports nothing, and the file is additive;
    - migrating twice is a no-op;
    - **none** of `batches`, `serials`, `stock_batch_levels`, `stock_reservations`, `stock_adjustments`, `stock_adjustment_items`, `stock_counts`, `stock_count_items`, `stock_transfers`, `stock_transfer_items`, `stock_productions`, `stock_production_items` or `stock_conflicts` exists.
  - Host literals: schema version +1 (now +2), republish, counts, FK inventory +3.
- [ ] **Step 5: static instruments.** *(AC-6, AC-7.)* If G-179 is closed, add the `stock_levels` rows of both maps now and the `stock_movements` rows straight after step 4. The two halves are recorded separately in the hand-back.
  - `TenantDecimalPrecisionTest`: add the 9-column (18,4) map under a T-031 comment. The allow-list stays at four pairs. **Red-first:** a fixture `decimal('quantity', 18, 2)` is reported.
  - `UomColumnSetsTest` gains §6.5's **unitless roster**: `stock_movements`, `stock_levels`, `stock_batch_levels`, `batches`, `stock_reservations`, `purchase_price_history`, `journal_lines`. Each one present must carry no `unit_id`, no column ending `_unit_id`, no `unit_factor`, and no column beginning `base_`. Anti-vacuity: at least the two T-031 tables are present. **Red-first:** a scratch migration adding `unit_id` to `stock_levels` is reported.
  - **Gate: `composer check` (end of chunk A).**

### Chunk B: the arithmetic core (pure; may run while G-179 is closed)

- [ ] **Step 6: `Support\Decimal` and `Support\Identifier`.** *(AC-14, AC-17; F-7, F-12.)*
  - **`DecimalTest`, one dataset row each:**
    - accepted: `5`, `"5"`, `"0.0001"`, `"99999999999999.9999"`, `"-3"` (signed);
    - refused: `5.0` (float), `"1e3"`, `"1,000"`, `"+5"`, `""`, `"5\n"`, `"1.00001"`, `"100000000000000"` (15 digits), the int `100000000000000`, `"-0"` (unsigned).
    - `canonical` gives `0.0000`, never `-0.0000`.
    - `fromColumn`: a float on `mysql` throws; a float on `sqlite` is accepted; a corrupt string throws `LogicException`.
  - **`IdentifierTest`:**
    - a canonical ULID is accepted;
    - refused, **never folded**: lower case, 25 and 27 characters, `I`, `L`, `O` and `U`, a first character `8`, a trailing `\n`, an empty string.
  - **Mutations:**
    - **D1:** `$` for `\z`. The `"5\n"` row goes red;
    - **D2:** drop the 14-digit cap. The 15-digit rows go red;
    - **I1:** `strtoupper` before matching. The lower-case row goes red.
- [ ] **Step 7: `TypeRules` and `CommandValidator`.** *(AC-11 to AC-14, AC-18, AC-19, AC-21, AC-22's notes half; F-8, F-9, F-12; section 0.4's collation and date rows.)*
  - AC-12: `reservation` and `reservation_release` give `type_not_supported`; `grn_return` gives `type_has_no_document`; `"SALE"`, `"Sale"`, `"sale "`, `"sale\n"`, the full-width form and `""` each give `type_not_supported`.
  - **AC-13:** for each of the 15 accepted types, every **other** `reference_type` of the map, plus each case and space variant of its own, gives `reference_type_mismatch`. Its own exact value is accepted.
  - **AC-18 and AC-19:**
    - for each fixed-direction type, a negative magnitude gives `wrong_direction` and 0 gives `zero_quantity`;
    - `adjustment` and `count` take either sign, and 0 gives `zero_quantity`;
    - `correction` with quantity 0 and value 250 is accepted, value 0 gives `zero_quantity`, and a signed non-zero quantity is accepted;
    - the signed delta is negative for every outbound type.
  - **AC-21 and F-8:**
    - each type's missing required cost gives `cost_required`;
    - **each** of `sale`, `purchase_return`, `wastage`, `expiry`, `transfer_out`, a decreasing `adjustment` and a negative `count`, carrying `unit_cost`, `cost_quantity` or `value`, gives `cost_not_accepted`;
    - `unit_cost` on an explicit-value type gives `cost_not_accepted`;
    - a negative, non-numeric, 5-place or 15-digit cost gives `invalid_cost`;
    - a per-stock-unit `cost_quantity` ≠ `|quantity|` gives `invalid_cost`;
    - quoted `cost_quantity` 0 is accepted;
    - a negative production `value` gives `invalid_cost`;
    - a costless `sale_refund` is accepted.
  - AC-22 and F-11: notes are trimmed; 500 characters are accepted and 501 give `invalid_notes` (multibyte counted as one); invalid UTF-8 gives `invalid_notes`; a blank string is stored NULL.
  - **AC-73 (F-9):** `already_happened` of `"true"`, `"false"`, `1`, `0` or `null` (when supplied) gives `invalid_flag`. Only `true` and `false` are accepted. `"false"` is a named row, because a truthy string would bypass the guard (D-39).
  - **Order:** a command that is both `reference_type_mismatch` and `invalid_quantity` reports `reference_type_mismatch` (Ruling 6.1).
  - **Mutations:**
    - **T1:** swap `sale` and `grn` in the pairing map. AC-13 rows go red;
    - **T2:** drop `cost_not_accepted`, silently ignoring the cost. Those rows go red;
    - **T3:** `strtolower` the type. The case rows go red.
- [ ] **Step 8: `LevelArithmetic`.** *(AC-23, AC-25 to AC-37, AC-40 and AC-41 in pure form; D-7, D-8.)* Exact expected strings, one dataset row each:
  - AC-25: 288 / 48000.0000 / 166.6667, with the movement's `unit_cost` 166.6667 (F-3);
  - AC-26: 100.0000, not 99.9999;
  - AC-27: 388 / 63000.0000 / 162.3711;
  - AC-28: cost 500.0001;
  - AC-29: avg re-derived above zero, held at and below zero;
  - AC-30: fallback 100, -5 and -500;
  - AC-31: 5 / 500 / 100;
  - AC-32: 0 / 500 / 100, with no write-off outcome;
  - AC-33: on-hand 5 with value -400 holds the last avg, and the next outbound uses it;
  - AC-34: ±250 value-only;
  - AC-35: mirror 4800, and costless at avg;
  - AC-36: +24 at 10 gives 240, and a negative count is costed at avg;
  - AC-37: 1000.0000 exactly, both ways;
  - AC-40 and AC-41: the guard truth table (forbid or allow × already-happened × in, out or value-only), with on-hand 0 after accepted;
  - **F-15:** a negative-quantity correction and `production_out` are guarded;
  - AC-23: on-hand `99999999999999.0000` + 1 gives `quantity_out_of_range`, and the value side gives `value_out_of_range`;
  - `fold` over a 20-step sequence.
  - **Mutations:**
    - **A1:** money in from a rounded per-unit cost. AC-26 goes red;
    - **A2:** free quantity priced. AC-25 goes red;
    - **A3:** reset `total_value` at ≤ 0. AC-31 goes red;
    - **A4:** derive when `total` ≤ 0. AC-33 goes red;
    - **A5:** write off at exactly zero. AC-32 goes red;
    - **A6:** `<=` for `<` in the guard. The zero-after row goes red;
    - **A7:** round the signed value instead of the magnitude. A -x.xxxx5 row goes red.
  - **Gate: `composer check` (end of chunk B).**

### Chunk C: the writer (not gated, but depends on step 4; N-3)

- [ ] **Step 9: `StockLedgerWriter` for single commands, and `ContractStockLedger`.** *(AC-10, AC-15, AC-16, AC-20, AC-22, AC-23, AC-24, AC-25 to AC-41 end to end, AC-50's stand-in half, AC-53, AC-54.)*
  - **AC-10:** the posting fields; one row; the level created and updated; `replayed = false`.
  - **AC-15 and AC-16:**
    - each product case (missing, soft-deleted, `track_stock` false, `batch`, `serial`, `none`) gives its reason;
    - an inactive product is accepted;
    - a missing, deleted or inactive location gives `location_not_live`;
    - each location `type` is accepted.
  - **AC-20:** 1.5 on a precision-0 stock unit gives `fractional_base_quantity`, and the same on precision 3 is accepted.
  - **AC-22:** an unknown or soft-deleted employee gives `unknown_employee`.
  - **AC-73 end to end:** an `invalid_flag` command writes nothing.
  - **AC-75:** the stored `unit_cost` is checked for each branch:
    - a `sale` stores the `avg_cost` used;
    - a `transfer_in` stores the supplied cost;
    - AC-25's `grn` stores `166.6667`;
    - a `production_in` of 7 for 1000 stores `142.8571`;
    - a value-only `correction` stores `NULL`;
    - a derived figure that does not fit (quantity `0.0001`, value `99999999999.0000`) is refused `value_out_of_range` and writes nothing.
  - **AC-24, for every refusal reason reachable after a query:** both tables' row counts are unchanged, **no level row exists for a first-ever pair**, and every column of an existing level, `updated_at` and `last_movement_at` included, is byte-identical.
  - **AC-25 to AC-41 end to end**, the step 8 rows through the contract. AC-38: a `transfer_out` and a `transfer_in` on two locations, each with its own key.
  - **AC-39:** `last_movement_at` equals `created_at`; `last_counted_at` is set only by `count`; reserved and incoming are untouched.
  - **AC-53:** a test seam makes the level `UPDATE` throw, and the movement is gone too.
  - **AC-54:**
    - inside an outer `transaction()` that the caller rolls back, nothing remains;
    - inside one that commits, both remain;
    - the writer issues no `commit` or `rollBack` on the outer level (transaction-level listener);
    - standing alone, it commits.
  - **AC-50, stand-in half (SQL shape):**
    - the writer's level query compiles with `for update` on a MySQL-grammar connection;
    - the query listener shows no statement selecting a non-key column from `stock_levels` before the locked select (F-5);
    - the lookups compile with `lock in share mode` (W-4).
  - **Mutations:**
    - **W1:** skip the level `UPDATE`. AC-10 and AC-25 go red;
    - **W2:** read the level's figures with a plain `first()` before locking. The shape test goes red;
    - **W3:** create the zero row outside the closure. AC-24 goes red;
    - **W4:** drop `whereNull('deleted_at')` on locations. AC-16 goes red.
- [ ] **Step 10: replay and the backstop.** *(AC-42 to AC-45, AC-47's stand-in half, AC-49, AC-74, AC-76's replay half; D-33, D-44.)*
  - **AC-76:** the `audit_logs` row count is unchanged across a write and across its replay.
  - **AC-74, the full list:** an applied `sale` is retried after each of the following, and each retry gives `replayed = true`:
    - the product is soft-deleted;
    - the product is set `track_stock = false`;
    - `tracking_mode` is changed;
    - the location is deactivated;
    - the location is soft-deleted.

    **Control:** a **non-replay** command against the same ineligible product or location is refused as AC-15 and AC-16 state.
  - **AC-42:** the identical command twice gives one row, the original id, cost, value and balance, `replayed = true`, the level byte-identical, and `avgCost` null (F-4).
  - **AC-43:** a different location, quantity, caller value, `reference_type` or `reference_id` each gives `replay_conflict`, naming the existing id, with nothing written.
  - **F-2:**
    - **a `sale`, then another `sale` that moves the average, then a retry of the first gives `replayed = true`, not a conflict;**
    - a quoted `grn` retried with a different `(unit_cost, cost_quantity)` of the same money is a replay, and with different money is a conflict.
  - AC-44: two `grn` lines of one product on one document are both written, and the level holds the sum.
  - AC-45: a null batch and serial still replay.
  - **AC-43, the writer-costed case:** a `sale` whose key exists, with the same location, quantity and references, but whose average has since moved, is a replay and not a conflict (the F-2 row above).
  - **AC-47 (stand-in):**
    - seed the winning row by raw insert, and replace the pre-check through its seam with one that returns nothing;
    - the call returns `replayed = true`;
    - the backstop query compiles with `lock in share mode` on MySQL grammar.
  - **AC-49:** a second caller's identical payload replays; the docblock text is asserted present.
  - **Mutations:**
    - **R1:** return the original without comparing. AC-43 goes red;
    - **R2:** include `value` in a writer-costed fingerprint. The F-2 retry row goes red;
    - **R3:** a plain re-read in the backstop. The shape row goes red;
    - **R4:** remove both the pre-check and the catch. AC-45 goes red.
- [ ] **Step 11: batches, lock order, ordering and the query budget.** *(AC-46, AC-48, AC-55's stand-in half, AC-56, the bounded-queries NFR.)*
  - **AC-46:** one line and one type with two products writes both. The same product twice gives `duplicate_in_batch`, before any query (listener: zero statements).
  - **AC-48:** a 3-command batch with one pre-applied command gives `replayed` flags `[false, true, false]`, and the others are written.
  - **AC-55:**
    - all-or-nothing: the third command refused means nothing from the first two remains;
    - the listener shows the level locks in ascending `(location_id, product_id)` order for input given in descending order.
  - **AC-56:**
    - with `RunnerClock::fixedAt(…)` and a `MovementIds` seam issuing **descending** ids, five movements on one pair read back in write order by `(created_at, id)`;
    - their `created_at` values are t, t+1 ms, … t+4 ms;
    - invariant 2 (step 15) reports nothing on them;
    - **set back (N-1):** write at t, move the clock back 5 s, write two more. They are stored at t+1 ms and t+2 ms and read back in write order.
  - **AC-76:** a 50-command batch adds zero `audit_logs` rows. The budget test's statement list also contains no `audit_logs` insert.
  - **Budget:** `4 + M + 2K + N + B` asserted **exactly** for three shapes: 50 commands on 50 existing pairs (one location, one employee); 50 commands on 1 pair; 10 first-ever pairs.
  - **`StockLedgerInvariantTest`:** a fixed 40-command mixed sequence over 3 pairs, through the **contract**. After every write, `quantity_on_hand` equals the last `balance_after`, equals `LevelArithmetic::fold`, equals `SUM(quantity)`; and `total_value` equals `SUM(value)`.
  - **Mutations:**
    - **B1:** lock in input order. The order row goes red;
    - **B2:** look the product up per command. The budget row goes red;
    - **C1:** remove the clamp. AC-56 goes red.
  - **Gate: `composer check` (end of chunk C).**

### Chunk D: reads, permission, HTTP

- [ ] **Step 12: `stock.view`.** *(AC-9. Not gated, and needs no stock table, so it may be done while G-179 is closed.)*
  - `InventoryPermissions`, and the provider implements `DeclaresPermissions`.
  - After the registry syncs, the key exists with module `inventory`, group `stock`, `is_branch_scoped = false`.
  - Any key-list literal found in step 0b is updated (section 8).
- [ ] **Step 13: the three read slices.** *(AC-60 to AC-63.)*
  - **AC-60:**
    - the field set, with decimals as 4-place strings;
    - after the step 11 sequence, `quantity_on_hand` equals the latest non-excluded movement's `balance_after`.
  - AC-61: a never-moved pair is not found.
  - **AC-62:**
    - each filter on its own and combined;
    - `negative_only=true` returns only negative rows;
    - order `(location_id, product_id)`;
    - `negative_only=yes`, a malformed id, and an unknown `after_id` each give `validation`;
    - a cursor at the last row gives an empty page;
    - page sizes 0, -1, `abc`, max + 1 and the maximum, each clamped per F-17;
    - 3 rows at size 2 give 2 rows plus a cursor, then 1 row and no cursor.
  - **AC-63:**
    - newest first, with ties in one millisecond broken by `id` descending;
    - each filter;
    - an unknown `type` gives `validation`;
    - `reference_id` without `reference_type` gives `validation`;
    - an unmapped `reference_type` gives `validation`.
  - No unit key appears in any response (asserted by key list), and no read writes (listener: selects only).
- [ ] **Step 14: HTTP.** *(AC-58, AC-64; the HTTP half of AC-60 to AC-63.)*
  - The routes and controllers, `InventoryRefusals`, and the regenerated `docs/api/openapi.v1.json`.
  - **`InventoryHttpTest`:**
    - 401 without a token, 403 without `stock.view`, 200 with it;
    - a not-found pair is 404, and a validation error is 422.
  - **AC-58:** the route list under `api/v1/inventory` holds exactly the three `GET`s, and no route of any method names `stock-levels` or `stock-movements` other than those.
  - The cross-tenant sweep (`QaRouteCrossTenantSweepTest`) covers them with no new file (architecture §10). This is confirmed, not assumed.
  - **Predicted red:** the OpenAPI completeness test until regeneration, and any surface test step 0b listed.
  - **Gate: `composer check` (end of chunk D).**

### Chunk E: the nightly invariants

- [ ] **Step 15: `CheckStockInvariantsHandler`.** *(AC-66 to AC-72, AC-69's ordering; Ruling 10.)* Fixtures are built **through the writer**, then corrupted by raw SQL in the test.
  - **AC-66:** a clean database gives no findings. A level drifted by 1, a level with on-hand and no movements, and movements with no level each give one finding, with expected and actual values.
  - **AC-67:** a raw `reservation` row (quantity 5, value 0) gives no finding. **Mutation V1** (remove the exclusion) gives one finding.
  - **AC-68:** `total_value` drifted by 0.0001 is reported. **Mutation V3** (a 0.0001 tolerance) goes red.
  - **AC-69:**
    - two rows' `created_at` swapped is reported, naming the first divergent id;
    - an edited `balance_after` is reported;
    - the AC-56 same-millisecond fixture is not reported;
    - an explicit pair list, `all`, and a sample of 2 out of 5 pairs (seeded start) each check whole histories;
    - the default is read from `inventory.invariants.sample_pairs`.
  - **AC-70, the controls:**
    - each check is pointed at an **empty** set, and at a **different table** through a test seam that swaps the table name, and must report its corrupted fixture as missing or failing, never clean;
    - **Mutation V2** (check 1 sums an always-empty subquery) goes red.
  - **AC-71:** `stranded_value` is listed and is informational. **Mutation V4** (it counts as failing) goes red.
  - **AC-72:** the four not-run checks are listed, each with its owner.
- [ ] **Step 16: `stock:check-invariants` and the schedule.** *(AC-65; D-31, F-19.)*
  - **`InventoryInvariantsCommandTest`**, over three tenants (the `ThreeTenantFixture` shape or the T-028 equivalent):
    - one tenant is clean, one is drifted, and one throws (its database is unreachable through a seam);
    - all three are reported, one JSON document each;
    - the exit code is non-zero;
    - the clean tenant alone exits 0;
    - `--tenant`, `--pair` and `--all-pairs` work.
  - **Read-only:** across the run, the listener sees only `select` statements, and a checksum of both tables in every tenant is unchanged.
  - **Mutation V5:** stop at the first failing tenant. The third tenant's report goes missing, and the test goes red.
  - **Schedule:** the event exists, daily at 02:30, `withoutOverlapping` (read back from `Schedule`).
  - **Gate: `composer check` (end of chunk E).**

### Chunk F: scans, engine, documents, close-out

- [ ] **Step 17: `QaInventorySourceRulesTest`.** *(AC-57, AC-59; F-7; Ruling 9.)* Every rule (a) to (g), each with its red-first control:
  - a scratch `->table('stock_movements')->update(` in `packages/organization/src`;
  - the same as a raw `"UPDATE stock_movements SET"` string;
  - an `updateOrInsert` and a `truncate`;
  - `'quantity_on_hand' => 1` planted inside a copy of a file that legitimately uses `LevelView::COLUMNS` (**the W-3 proof**);
  - `->increment('total_value')`;
  - a `(float)` cast in `packages/inventory/src`;
  - a `post(` route in the route file.

  Delete them all. A **reach control** asserts that the scan set includes `modules/host/app` and at least one file from every `packages/*/src`.
- [ ] **Step 18: `InventorySchemaEngineTest`** (database `flexipos_t8test_t031_tenant`, created and dropped **by exact name** through `EngineDatabase`, never a `LIKE` sweep). Under the hold, only the "refuses to reach the engine" case runs. Written for G-1:
  - `information_schema`: the decimals, generated columns, keys and indexes match section 4;
  - **AC-5:** the duplicate with null batch and serial is refused by the engine;
  - **AC-51:** connection A holds `FOR UPDATE` on a level; connection B, with `innodb_lock_wait_timeout = 1`, **calls the writer** and times out, writing nothing; after A commits, B's retry has `balance_after` and cost including A's write;
  - **AC-52:** two connections make the first write for one new pair. Both commit; there is one level, both movements, the combined figures, and no exception reaches either caller;
  - **AC-47:** two identical commands race. Both return a posting, one with `replayed = true`, and neither returns `replay_conflict`;
  - **AC-55:** two batches over overlapping pairs in opposite orders both complete;
  - an 18-digit round trip (`99999999999999.9999`) is exact;
  - migrating twice is a no-op.

  Ids are built before the inserts (W-2). These stay **NOT VERIFIED** while `ENGINE_HOLD` is set.
- [ ] **Step 19: documents.** Each describes, never quotes, retired vocabulary.
  - **`docs/database.md` §6.5, "As built (T-031)":**
    - the stored `unit_cost` (F-3);
    - nullable `avg_cost` (F-4);
    - the replay fingerprint (F-2);
    - the clamped `created_at` (F-18);
    - the key-only probe and the lock order (F-5, Ruling 6);
    - VARCHAR enum closure (F-10);
    - the extra indexes (F-11);
    - the stand-in decimal note (F-7);
    - the checks built and not built.
  - **§11:** cite the FP-179 outcome found at G-179.
  - Follow-up notes for `lead` (section 10).
- [ ] **Step 20: final gate.** `composer check`, with counts and `test` seconds compared with step 0c, then `composer test:fast` once. The hand-back lists every `[ENGINE]` clause as NOT VERIFIED. *(Every AC except the `[ENGINE]` clauses.)*

## 6. Test strategy

- **Unit (pure):** `DecimalTest`, `IdentifierTest`, `TypeRules` and `CommandValidator` datasets, `LevelArithmetic` datasets, the contract shape and enum tests. These carry most of the cases.
- **Integration (SQLite stand-in):**
  - `InventoryTenantSchemaTest`;
  - the writer, replay and batch tests;
  - `StockLedgerInvariantTest` (the fold oracle);
  - the three read slices;
  - the invariants handler and command;
  - `InventoryHttpTest`.
- **Static (host):** `QaInventorySourceRulesTest`, `TenantDecimalPrecisionTest`, `UomColumnSetsTest`, deptrac with the demo negative control, and the scoped `QaCustomersSourceRulesTest`.
- **Engine:** `InventorySchemaEngineTest`, skipped under the hold.
- **Mutations:** D1, D2, I1, T1 to T3, A1 to A7, W1 to W4, R1 to R4, B1, B2, C1 and V1 to V5.

| ACs | Proved by |
|---|---|
| 1 | step 3 |
| 2, 3, 4, 8 | step 4 (4 and 5 also step 18) |
| 5 | step 4 stand-in; **[ENGINE]** step 18 |
| 6, 7 | step 5 (6 also step 18) |
| 9 | step 12 |
| 10, 15, 16, 20, 38, 39, 53, 54 | step 9 |
| 11 | steps 2 and 7 |
| 12, 13, 14, 18, 19, 21 | step 7 (end to end in step 9) |
| 17 | step 6 |
| 22 | steps 7 and 9 |
| 23, 24 | steps 8 and 9 (24 also 10 and 11) |
| 25 to 37, 40, 41 | steps 8 and 9 |
| 42 to 45, 49 | step 10 |
| 46, 48 | step 11 |
| 47 | step 10 stand-in; **[ENGINE]** step 18 |
| 50 | step 9 (shape); **[ENGINE]** step 18 |
| 51, 52 | **[ENGINE]** step 18 |
| 55 | step 11 (order); **[ENGINE]** step 18 (deadlock freedom) |
| 56 | steps 11 and 15 |
| 57, 59 | step 17 |
| 58 | steps 14 and 17 |
| 60 to 63 | steps 13 and 14 |
| 64 | step 14 |
| 65 | step 16 |
| 66 to 72 | step 15 |
| 73 | steps 7 and 9 |
| 74 | step 10 |
| 75 | steps 8 and 9 |
| 76 | steps 10 and 11 |
| 77 | gate G-179 (evidence quoted in the hand-back), and step 19 (§11) |

## 7. Risks & rollback

1. **FP-179 (highest, scheduling).** Step 4 onward waits on an owner decision. If the decision changes the primary or unique key, steps 4, 9, 10 and 18 are re-planned. The mitigation is that steps 0 to 3 and Chunk B proceed meanwhile.
2. **Rebase and parallel tasks.** T-029, T-030 and T-032 each add tenant migrations and bump `APP_REQUIRED_SCHEMA_VERSION`. Recompute at step 0, choose the filename prefix then, and republish the catalogue (never hand-merge). If another task lands after this branch's migrations, the later rebase renumbers by republishing, not by editing history.
3. **Gate time.** T-028 closed at a 1178.84 s `test` step. Around 260 cases are added, mostly pure. Measure at every chunk boundary, and stop above 10 % (Ruling 11).
4. **Stand-in and engine divergence.** On SQLite, `lockForUpdate()` and `sharedLock()` compile to nothing, NUMERIC is lossy (F-7), and collation is BINARY. No stand-in test can catch a writer that reads before it locks, which is why Ruling 6 fixes the order in code and step 9 asserts the SQL shape. The real proofs are step 18's.
5. **Editing a qa-accountable T-028 instrument (F-6, D-48).** The exclusion is narrowed by token and by directory, with four controls. The existing exemptions stay byte-identical (N-5). The lead's sign-off is recorded in D-48.
6. **Deadlocks the design does not remove.** Three or more concurrent first writers of one brand-new pair can still deadlock in the duplicate-key S-to-X upgrade. This is rare, it is an InnoDB property, and step 18 measures the two-writer case. FP-234 must expect `40001` and `1213` like any InnoDB client.
7. **`created_at` drift.** The clamp can run ahead of the wall clock under a burst on one pair: 1 ms per movement in the same millisecond. It is documented in §6.5 "As built". Nothing reads `created_at` as a business date.
8. **Stranding through shipped code (F-16).** A location deactivated or a product un-stocked while holding stock blocks its own correction. This is a follow-up, not built.
9. **FP-319.** The schedule exists but no production scheduler runs it yet.

**Rollback:** every file is new except section 8's edits. The migrations are forward-only and no tenant outside this branch has run them, so rollback is to abandon the branch.

## 8. Edits to existing files (the predicted-red list)

| File | Edit | Step |
|---|---|---|
| `modules/host/composer.json`, `composer.lock` | `require`, `autoload-dev`; the path package entry | 1 |
| `modules/host/deptrac.yaml`, `phpstan.neon.dist`, `bootstrap/providers.php` | Ruling 1 | 1 |
| `modules/host/config/inventory.php` *(new)* | F-19 | 1 |
| `tests/Feature/QaToolchainRegistryCoverageTest.php` | `'inventory'` | 1 |
| `tests/Feature/QaCustomersSourceRulesTest.php` | F-6 scoping, additions only (D-48, N-5) | 1 |
| `database/catalogue/tenant_schema_versions.json` | republished | 3, 4 |
| `.env.example` | `APP_REQUIRED_SCHEMA_VERSION` +2 | 3, 4 |
| `tests/Helpers.php` `tenantTreeTables()` | the two names, under a T-031 comment | 3, 4 |
| `tests/Feature/MigrationTreeDisciplineTest.php` | the count +2 | 3, 4 |
| `tests/Feature/TenantBaselineBuildsTest.php` | FK inventory +5 | 3, 4 |
| `tests/Feature/QaAccessCloseOutSweepsTest.php`, `QaAccessSchemaShapeTest.php` | a `$t031` list | 3, 4 |
| `SchemaCataloguePublishTest` | fixed by the republish | 3, 4 |
| `tests/Feature/TenantDecimalPrecisionTest.php` | the T-031 map | 5 |
| `tests/Feature/UomColumnSetsTest.php` | the unitless roster | 5 |
| any permission key-list literal found in step 0b | `stock.view` | 12 |
| `docs/api/openapi.v1.json` | regenerated | 14 |
| any HTTP surface test found in step 0b | the three routes | 14 |
| `docs/database.md` | step 19 | 19 |

Anything red that is not in this table means stop and report to `architect`.

## 9. Spec amendments

**Revision 1's list is done.** `71e4ed9` applied every item, the stale "Assumptions" line about server time included (it now says the time is clamped per pair). The mapping is the table at the head of this plan.

**Open from revision 2, for `lead`:**
- **N-2:** say where an owner attribution for FP-179 must be recorded, and whether a `lead`-recorded note naming the owner and a date is enough. The plan accepts one if it names the owner and a date, and refuses an unattributed one.

N-1, N-3, N-4 and N-5 need no spec edit.

## 10. Follow-ups for `lead` (backlog rows or notes, not built here)

- **FP-179:** the owner decision; G-179 states the evidence required.
- **FP-251:**
  - refuse deactivating a location that holds stock (D-11, F-16);
  - the same question for a soft-deleted location.
- **Catalog (new row):** refuse `track_stock = false` or a `tracking_mode` change on a product with any movement (F-16); Q-10 is untouched (D-25).
- **FP-252:** the `batch_id` and `serial_id` foreign keys as a **contract** migration (the indexes already exist, F-11); batch and serial input to the writer; the batch-sum check.
- **FP-253:**
  - the zero-stock write-off and its approval (D-8);
  - `last_counted_at` for a no-difference count (D-26);
  - a negative count line stores the posting's returned cost (D-6);
  - short transfers (§6.5 note 9).
- **FP-233/FP-234:**
  - call `StockLedger::postBatch` inside the sale transaction, **before** locking `customers` (§12.1);
  - convert units before the call;
  - pass `already_happened` for an offline sale and open the `stock_conflicts` row itself;
  - check `replayed`;
  - store each posting's `unitCost` as `sale_items.unit_cost`;
  - expect `40001` and `1213` (risk 6).
- **FP-254:** `quantity_incoming`; invariant 3; the `grn` quoted-price call with `cost_quantity` = the paid line quantity.
- **Reservations owner:** lift the two refusals (D-4); the reserved-against-reservations check.
- **Finance:** `journal_entry_id` as expand plus contract; the `SUM(total_value)` reconciliation check.
- **FP-319:** a production scheduler, so the nightly check actually runs.
- **FP-331:** the ninth copy of the support helpers.

## Questions for the human

1. **Blocking step 4 only** (spec Open question 1, AC-77): FP-179. Does the owner (a) drop `stock_movements` from the `large` profile, (b) choose another partitioning that leaves this table's keys as designed, (c) explicitly waive the "before FP-250" ordering, or (d) change this table's keys? With (a) to (c), step 4 proceeds as written. With (d), it is re-planned.
2. **Not blocking**, carried from the spec for the owner: weighted average for 1.0 (Q-3); holding the last cost when the derived average would be non-positive (D-7); whether `tracking_mode = none` with `track_stock = true` should be possible (D-10).
3. **For `lead`:** obtain the user's permission for the step 0 rebase at task start. Rule on N-2. The F-6 sign-off is already recorded in D-48.
