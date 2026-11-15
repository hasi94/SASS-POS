# T-031: Stock levels and the append-only stock ledger

Backlog: FP-250, "Stock levels and the append-only stock ledger" (Phase 2, Inventory), **widened by T-006**: the new ledger idempotency key, the base-only boundary, the weighted-average formula and the nightly quantity invariants. Decisions D-1 to D-31 are in `docs/decisions/T-031-stock-ledger.md`. **No BLOCKING questions**: this is autonomous work and every open design question was decided and logged there.

Design source: `docs/database.md` §6.5 (the movement table, the idempotency key, "Valuation, and the formula", "Three nightly quantity invariants", notes 1 to 12), §3.2, §11. This spec assumes the tree the architect works from contains T-006 to T-028 (the working branch's `main` is stale), in particular `locations` (T-014, `packages/organization`), `products` (T-027, `packages/catalog`), `employees` (T-010) and the unit code in `packages/catalog` (`UnitResolver`, `SnapshotCalculator`).

## Problem / goal

FlexiPOS can describe a product and a location but cannot say how much of one is at the other. Nothing records a stock movement, nothing holds a quantity or a cost, and nothing can answer "what is on hand" or "what is it worth".

The design is already complete and unusually exact. Stock is kept at a **location**, in the product's **stock unit** only. Every change is a row in an **append-only ledger**, and a **maintained level** row (quantity, reserved, incoming, a value accumulator and a derived average cost) is changed only in the same transaction as the ledger row that explains it. A weighted-average cost is derived from the accumulator. A unique **idempotency key** makes a retried write harmless. Nightly checks compare the cache with its source.

This task builds that mechanism and nothing around it: the two tables, the one writer that is the only code allowed to touch them, read features over them, and the nightly checks that can be run from those two tables alone. Every later stock-moving task (sale, adjustment, transfer, receipt, production) calls this writer; none may reimplement it.

The spec is written against the failure modes of the last ledger task, T-028 (review R-1, W-1 to W-6), so each is ruled out by an acceptance criterion rather than left to be found again: a replay that silently does nothing when it should refuse, a read-then-write with no lock, a replay re-read that cannot see the winner on a real engine, an edit of a dead record, a decimal or a date reaching the database unvalidated, and an exemption in a source scan that cannot tell a read from a write.

## Users affected

- **Developers of the modules that move stock** (Sales FP-233/FP-234, Adjustments/Transfers FP-253, Purchasing FP-254, Production): they call one writer and get a cost and a balance back.
- **Shop owners, managers and storekeepers** (read-only in this task): they can see what is on hand at a location, what it is worth, and the history behind it. They have no screen that changes stock yet.
- **The platform operator**: a nightly check that says whether any tenant's stock figures have drifted from their own ledger.
- **QA and the architect**: a fixed contract and worked numbers to test against.

## Current behaviour

No stock table exists in the tenant database. `locations` exists with `allow_negative_stock`, `is_active` and `deleted_at`, and `products` exists with `track_stock`, `tracking_mode`, `stock_unit_id` and `cost_price`. `UnitResolver::snapshot()` can turn a typed quantity in any unit into a base quantity, and `products.stock_unit_id` is immutable from a product's first save (T-027 D-6). There is no permission key for stock. The sale, adjustment, transfer, receipt and production documents do not exist.

## User stories

- As a developer of a stock-moving document, I want one writer that accepts a base quantity and returns the cost and balance it produced, so that no document reimplements valuation or the idempotency key.
- As a developer of the sale transaction, I want the writer to join my transaction and to refuse a decrement that would take stock below zero where the location forbids it, so that overselling is decided at the lock and not before it.
- As a shop owner, I want to see on-hand quantity and stock value per location and the full movement history behind them, so that I can trust a count.
- As an operator, I want a nightly check that compares each maintained figure with the ledger it is derived from, so that a conversion or write bug is found before a stock-take finds it.
- As an auditor, I want the ledger never to be edited or deleted, so that a correction is always a new row.

## Acceptance criteria

Refusals below use these machine reasons: `unknown_field`, `type_not_supported`, `type_has_no_document`, `reference_type_mismatch`, `invalid_reference`, `product_not_found`, `product_not_stocked`, `tracking_not_supported`, `location_not_live`, `invalid_quantity`, `zero_quantity`, `wrong_direction`, `fractional_base_quantity`, `cost_required`, `cost_not_accepted`, `invalid_cost`, `quantity_out_of_range`, `value_out_of_range`, `insufficient_stock`, `replay_conflict`, `duplicate_in_batch`, `unknown_employee`, `invalid_notes`. **Every refusal writes nothing at all**: no ledger row, no level row (not even a new empty one), no change to an existing level (AC-24).

### A. Schema and boundary

- AC-1: Given a tenant database after migration, When the columns of `stock_levels` are listed, Then they are exactly `id`, `location_id`, `product_id`, `quantity_on_hand`, `quantity_reserved`, `quantity_incoming`, `total_value`, `avg_cost`, `last_movement_at`, `last_counted_at`, `created_at`, `updated_at`; `(location_id, product_id)` is unique; `location_id` and `product_id` are foreign keys onto `locations` and `products` with `RESTRICT`; `quantity_reserved`, `quantity_incoming` and `total_value` default to zero.
- AC-2: Given the same database, When the columns of `stock_movements` are listed, Then they are exactly `id`, `location_id`, `product_id`, `batch_id`, `serial_id`, `type`, `quantity`, `unit_cost`, `value`, `balance_after`, `reference_type`, `reference_id`, `reference_line_id`, `batch_key`, `serial_key`, `employee_id`, `notes`, `created_at`, plus the inert `[SYNC]` columns (`origin` default `online`, `terminal_id`, `device_id`, `client_seq`, `client_created_at`, `sync_status` default `synced`, `synced_at`); there is **no** `updated_at`, **no** `deleted_at`, **no** `journal_entry_id`; `type` is a closed enum of exactly the 18 values in the design; `reference_line_id` is `NOT NULL`.
- AC-3: Given the `stock_movements` foreign keys, Then `location_id`, `product_id` and `employee_id` are foreign keys with `RESTRICT`, and there is **no** foreign key on `batch_id`, `serial_id`, or on the `(reference_type, reference_id)` pair.
- AC-4: Given `batch_key` and `serial_key`, Then each is a generated stored column equal to the corresponding id or the literal `'-'` when null, and the table has a unique key on exactly `(reference_line_id, product_id, type, batch_key, serial_key)`; there is also a non-unique index on `(reference_type, reference_id)`, one on `(location_id, product_id, created_at)`, and one on `(created_at)`. [ENGINE for the unique-key and generated-column behaviour; the column and index lists are checked on the stand-in.]
- AC-5: Given two inserts that carry the same `(reference_line_id, product_id, type)` and both a null batch and a null serial, When the second is made directly against the table, Then the engine rejects it (the null-distinct hole of the old key is closed). [ENGINE]
- AC-6: Given every quantity, cost and value column of both tables, Then each is `DECIMAL(18,4)` and the existing decimal-precision static test passes unchanged.
- AC-7: Given the columns of both tables, Then neither has a `unit_id`, `unit_factor`, `base_quantity` or any other unit column; a static test asserts the absence by name and fails when one is added.
- AC-8: Given this task's migrations, Then they run through the per-tenant runner against every tenant database, are additive only, and a second run is a no-op; and **no other stock table is created**: `batches`, `serials`, `stock_batch_levels`, `stock_reservations`, `stock_adjustments`, `stock_adjustment_items`, `stock_counts`, `stock_transfers`, `stock_productions`, `stock_conflicts` and their item tables do not exist after this task.
- AC-9: Given the permission registry, When it is synced, Then it contains the key `stock.view`, not branch-scoped.

### B. The write contract: what the writer accepts and refuses

The writer is reached **only** through a published in-process contract (D-3); there is no HTTP write route (AC-58).

- AC-10: Given a command with a location, a product, a type, a quantity moved **in the product's stock unit**, the cost shape for its type, a `reference_type`, a `reference_id`, a `reference_line_id` and optionally `employee_id`, `notes` and `already_happened`, When it is valid, Then one `stock_movements` row is written, the level is created if absent and updated, and the result returns the movement `id`, the signed `quantity`, the `unit_cost` used, the signed `value`, the `balance_after`, the level's new `avg_cost`, and `replayed = false`.
- AC-11: Given a command that carries any field outside that list (for example `unit_id`, `unit_factor`, `base_quantity`, `created_at`, `balance_after`, `avg_cost`, `total_value`, `quantity_on_hand`, `batch_id`, `serial_id`), When it is submitted, Then it is refused in full as `unknown_field` naming the field, and nothing is written.
- AC-12: Given a command whose type is `reservation` or `reservation_release`, When submitted, Then it is refused `type_not_supported`; given `grn_return`, Then `type_has_no_document`; given a string that is not one of the 18 values, Then `type_not_supported`.
- AC-13: Given each of the 15 accepted types, When submitted with a `reference_type` other than the one the design pairs with it (D-13), Then it is refused `reference_type_mismatch`; with the right one, Then it is accepted.
- AC-14: Given a `reference_id` or `reference_line_id` that is empty, not 26 characters, contains a character outside the Crockford alphabet, or is **lower case**, When submitted, Then it is refused `invalid_reference` and **not** folded to upper case.
- AC-15: Given a product that does not exist, is soft-deleted, has `track_stock = false`, or has a `tracking_mode` other than `quantity`, When submitted, Then it is refused `product_not_found`, `product_not_found`, `product_not_stocked` and `tracking_not_supported` respectively; a product that is `is_active = false` but otherwise eligible is accepted.
- AC-16: Given a location that does not exist, is soft-deleted, or has `is_active = false`, When submitted, Then it is refused `location_not_live`; a location of any `type` that is live is accepted.
- AC-17: Given a quantity, Then it is accepted as an integer or a plain decimal string only; a float, an exponent form, a thousands separator, a leading `+`, an empty string, more than four decimal places, or more than 14 integer digits is refused `invalid_quantity` and is **never rounded**.
- AC-18: Given the direction of each type, Then the quantity is supplied as a **magnitude** (greater than zero) for every fixed-direction type (inbound: `opening`, `sale_refund`, `sale_void`, `grn`, `transfer_in`, `production_in`; outbound: `sale`, `purchase_return`, `wastage`, `expiry`, `transfer_out`, `production_out`) and **signed and non-zero** for `adjustment` and `count`; a negative or zero magnitude is refused `wrong_direction` or `zero_quantity`; the stored ledger `quantity` is negative for every outbound movement and positive for every inbound one.
- AC-19: Given a `correction`, Then it is accepted with quantity zero only when it carries a non-zero explicit `value`; a `correction` with quantity zero and value zero is refused `zero_quantity`; a `correction` that carries a quantity is signed and non-zero. Every other type with a zero quantity is refused `zero_quantity`, including a `count` with a difference of zero.
- AC-20: Given a product whose stock unit has `precision = 0`, When a quantity with a non-zero fractional part is submitted, Then it is refused `fractional_base_quantity` (Q-11 enforced again at the ledger); the same quantity on a product whose stock unit has precision 3 is accepted.
- AC-21: Given the cost shapes of D-5, Then: **quoted price** (`opening`, `grn`, increasing `adjustment`) requires `unit_cost` and `cost_quantity`; **per stock unit** (`sale_refund`, `sale_void`, positive `count`, `transfer_in`) requires `unit_cost` and a `cost_quantity` equal to the quantity moved; **explicit value** (`production_in`, `production_out`, `correction`) requires `value` and accepts no `unit_cost`; `sale_refund` and `sale_void` may omit cost entirely. A missing required cost is refused `cost_required`; a cost supplied to a type that never takes one, including **any cost on `sale`, `purchase_return`, `wastage`, `expiry`, `transfer_out`, a decreasing `adjustment` or a negative `count`**, is refused `cost_not_accepted`; a negative cost, a non-numeric cost, or one outside `DECIMAL(18,4)` is refused `invalid_cost`.
- AC-22: Given `employee_id`, When supplied, Then it must be an existing, non-soft-deleted employee or it is refused `unknown_employee`; given `notes`, Then they are trimmed and refused `invalid_notes` above 500 characters, never truncated.
- AC-23: Given a result that would take `quantity_on_hand` or `total_value` outside `DECIMAL(18,4)`, When submitted, Then it is refused `quantity_out_of_range` or `value_out_of_range` and nothing is written.
- AC-24: Given **any** refusal in this section, Then the row counts of both tables are unchanged, no level row has been created for a first-ever `(location, product)`, and every existing level column including `updated_at` and `last_movement_at` is unchanged.

### C. Quantities, valuation and the weighted-average formula

All arithmetic uses arbitrary-precision decimals, never a float, and rounds money half-up to four places (D-16). `avg_cost` is **derived** from `total_value` and never accumulated.

- AC-25: Given no stock for a product at a location, When a `grn` of quantity moved **288** (240 base plus 48 free) with `unit_cost` 4800 and `cost_quantity` 10 is written, Then the level reads `quantity_on_hand` 288.0000, `total_value` 48000.0000, `avg_cost` 166.6667; the movement has `quantity` 288.0000 and `value` 48000.0000, and `balance_after` 288.0000. The free quantity moves quantity and not value.
- AC-26: Given a `grn` of quantity moved 3 with `unit_cost` 100 and `cost_quantity` 1, When written from empty, Then `total_value` is exactly 100.0000 (**not** 99.9999): money in is computed from the money and never by re-multiplying a rounded per-unit cost.
- AC-27: Given a level with `quantity_on_hand` 100 and `total_value` 15000.0000 (average 150), When AC-25's receipt is written, Then the level reads `quantity_on_hand` 388, `total_value` 63000.0000, `avg_cost` 162.3711.
- AC-28: Given a level with a positive `avg_cost`, When an outbound movement of quantity magnitude q is written, Then the movement's `unit_cost` is the `avg_cost` read **under the row lock**, `value` is `-ROUND(q x avg_cost, 4)`, `total_value` falls by exactly that figure, `quantity_on_hand` falls by q, and the result returns the cost used. With `avg_cost` 166.6667 and q 3, Then the cost is 500.0001 and `total_value` falls by 500.0001.
- AC-29: Given an outbound movement that brings `quantity_on_hand` above zero, Then `avg_cost` is re-derived as `total_value / quantity_on_hand` rounded half-up to four places; Given it brings on-hand to zero or below, Then `avg_cost` **holds its last value** and `total_value` still changes by the line cost.
- AC-30: Given a first movement for a pair that is **outbound**, When the product's `cost_price` is 100 and the location permits negative stock (or `already_happened` is true), Then the movement is costed at 100 (the fallback to `products.cost_price`), the level is created with `avg_cost` 100, and a sale of 5 leaves `quantity_on_hand` -5.0000 and `total_value` -500.0000.
- AC-31: Given AC-30's state (on-hand -5, `total_value` -500), When a `grn` of quantity moved 10 with `unit_cost` 100 and `cost_quantity` 10 is written, Then the level reads `quantity_on_hand` 5, `total_value` 500.0000, `avg_cost` 100.0000: `total_value` accumulated through the negative balance and was **not** reset.
- AC-32: Given receive 10 at 100 (`total_value` 1000), then an `already_happened` sale of 15 (costed at 100, `total_value` -500, on-hand -5), then a `grn` of 5 at 200 (money 1000), Then on-hand is exactly 0, `total_value` is 500.0000, `avg_cost` is 100.0000, and **no write-off movement has been written** (D-8); the nightly check lists this level as `stranded_value` (AC-71).
- AC-33: Given a level whose derived average would not be positive (on-hand positive, `total_value` zero or negative), Then `avg_cost` holds its last value rather than storing the derived figure, and the same rule applies to the next outbound cost (D-7).
- AC-34: Given a `correction` with quantity zero and `value` +250.0000 (or -250.0000), Then `quantity_on_hand` is unchanged, `total_value` changes by exactly that signed value, the movement's `quantity` is 0.0000, its `value` is the signed value, its `balance_after` equals the unchanged on-hand, and `avg_cost` is re-derived by AC-29's rule.
- AC-35: Given a `sale` of 24 base units at `avg_cost` 200 (value -4800), When a `sale_refund` of 24 with `unit_cost` 200 and `cost_quantity` 24 is written, Then `total_value` rises by exactly 4800.0000 (the refund mirrors the sale); and a `sale_refund` or `sale_void` with **no** cost supplied is costed at the level's current `avg_cost` times the quantity.
- AC-36: Given a `count` with a quantity moved (the difference) of +24 and `unit_cost` 10 per stock unit with `cost_quantity` 24, Then `quantity_on_hand` rises by 24 and `total_value` by 240.0000; given a negative `count`, Then it is costed at `avg_cost` as any outbound (AC-28).
- AC-37: Given a `production_in` with quantity 7 and explicit `value` 1000.0000, Then `total_value` rises by exactly 1000.0000 although 7 times any per-unit figure would differ by a rounding residue; given a `production_out` with an explicit `value`, Then `total_value` falls by exactly that value and the quantity falls by the magnitude.
- AC-38: Given a `transfer_in` of 10 at the sending cost, Then it adds quantity and value as a per-stock-unit inbound (AC-21), and given the matching `transfer_out`, Then the two movements are written independently against two locations, each with its own idempotency key.
- AC-39: Given any successful write, Then `last_movement_at` equals the movement's `created_at`; `last_counted_at` is set only by a `count` movement and untouched by every other type; and `quantity_reserved` and `quantity_incoming` are **never** changed by this task's writer.
- AC-40: Given an outbound movement that would take `quantity_on_hand` below zero at a location whose `allow_negative_stock` is false and `already_happened` is not true, When submitted, Then it is refused `insufficient_stock` naming the on-hand figure read under the lock, and nothing is written; at a location that allows negative stock, or with `already_happened = true`, the movement is written and on-hand goes negative.
- AC-41: Given an inbound movement or a value-only `correction` at any location, Then `insufficient_stock` is never raised.

### D. Idempotency and replay

- AC-42: Given a command whose key `(reference_line_id, product_id, type, batch_key, serial_key)` already exists with the same location, quantity, cost, value, `reference_type` and `reference_id`, When it is submitted again, Then no row is written, no level column changes, and the result carries the **original** movement's `id`, `unit_cost`, `value` and `balance_after` with `replayed = true`.
- AC-43: Given the same key but a different location, quantity, cost, value, `reference_type` or `reference_id`, When submitted, Then it is refused `replay_conflict` naming the existing movement's `id`, and nothing is written (a replay is never a silent drop of different data).
- AC-44: Given a goods-receipt-shaped case, When two lines of one product on one document (2 cases and 3 loose singles) arrive as two commands with two different `reference_line_id` values and the same `reference_id` and `type`, Then both are written and the level holds the sum.
- AC-45: Given a quantity-tracked movement (null batch and serial), When the identical command is submitted twice, Then exactly one row exists afterwards (replay protection holds where the batch is null).
- AC-46: Given one `reference_line_id` and one `type` but two different `product_id` values (a composite's components), When submitted, Then both movements are written; given the same product twice in one batch with the same type and line, Then the **whole batch** is refused `duplicate_in_batch` before anything is written.
- AC-47: Given two identical commands that race and both miss the pre-check, When the loser's insert hits the unique key, Then it re-reads the winning row **with a locking read** and returns `replayed = true`, **not** `replay_conflict` (T-028 W-1). [ENGINE for the two-connection race; the stand-in test forces the unique violation after a stale snapshot and asserts the locking re-read is used.]
- AC-48: Given a replayed write inside a batch, Then the other commands of the batch are unaffected and the batch result carries `replayed` per command; a caller can therefore tell which commands were already applied.
- AC-49: Given a movement whose key was written earlier by a different caller with the **same** payload, Then the later call is a replay and returns `replayed = true`; the contract documents that a caller treating a replay as "my document is applied" **must** check the flag and must not infer it (T-028 R-1).

### E. Locking, atomicity and ordering

- AC-50: Given a write, Then the level row is read **with a row lock before any quantity or cost on it is read**, and the guard, the cost, the new balances and the stored `balance_after` all derive from the locked values; no code path in the writer reads `stock_levels` without a lock.
- AC-51: Given two writers working on one `(location, product)` at once, When the second waits for the first, Then after the first commits the second's `balance_after` and cost include the first's effect. [ENGINE]
- AC-52: Given two first-ever writes for one new `(location, product)` at once, Then exactly one level row exists afterwards, both movements are written, and the level equals their combined effect (no unique-violation reaching the caller). [ENGINE]
- AC-53: Given a failure after the ledger insert and before the level update (or the reverse), Then neither survives: the movement insert and the level update are one atomic unit.
- AC-54: Given the writer is called inside an open transaction owned by the caller, Then it joins it, never commits or rolls it back, and if the caller rolls back, both the movement and the level change vanish; called with no open transaction, it opens and commits its own.
- AC-55: Given a batch, Then it is **all-or-nothing**, and levels are locked in ascending `(location_id, product_id)` order irrespective of the order of the commands; two overlapping batches submitted in opposite orders both complete without deadlock. [ENGINE for the concurrency; the ordering is asserted on the stand-in.]
- AC-56: Given several movements for one pair written within the same millisecond (clock frozen in the test), When their `(created_at, id)` order is read back, Then it is the order they were written in, so the nightly check does not misreport them (D-17).

### F. Append-only, one writer, no public write

- AC-57: Given the whole source tree (`packages/*/src`, `modules/*/src`, `modules/host/app`), Then no code updates, deletes, upserts, `updateOrInsert`s or truncates `stock_movements` (including raw SQL strings); a control proves the scan actually reads those directories, and a planted `update` on `stock_movements` in a fixture file makes the test red.
- AC-58: Given the registered HTTP routes, Then no `POST`, `PUT`, `PATCH` or `DELETE` route targets stock levels or movements; there is no feature that edits or removes a movement, and a correction is a new row.
- AC-59: Given the same source set, Then the only code that writes `quantity_on_hand`, `total_value`, `avg_cost`, `last_movement_at` or `last_counted_at` is the one writer; any exemption accepts property reads only and **still flags** the same name used in a write form (array key in an insert or update, `increment`, raw SQL), with a control proving the exemption cannot hide a write (T-028 W-3).

### G. Reads

All lists paginate from their first version, with a page size clamped to a configured maximum; decimals are returned as strings with exactly four decimal places; no unit appears anywhere in a response.

- AC-60: Given an authenticated caller holding `stock.view`, When they read one level by `(location_id, product_id)`, Then they get `quantity_on_hand`, `quantity_reserved`, `quantity_incoming`, `total_value`, `avg_cost`, `last_movement_at`, `last_counted_at`; and `quantity_on_hand` equals the `balance_after` of that pair's latest on-hand movement.
- AC-61: Given a pair that has never had a movement, When read, Then the response is not-found; it is **not** a row of zeros.
- AC-62: Given the levels list, When filtered by `location_id`, by `product_id`, or by `negative_only = true`, Then only matching levels are returned in a stable order (`location_id`, then `product_id`); an unknown or malformed filter value is refused `validation`; a page past the end is an empty page, not an error; a page size of 0, below 0 or above the maximum is refused or clamped as the project's list convention states, and is covered by a test.
- AC-63: Given the movements list, When filtered by `location_id`, `product_id`, `type`, or `reference_type` with `reference_id`, Then only matching rows are returned newest first (`created_at` then `id` descending); an unknown `type`, a malformed id, or a `reference_id` without a `reference_type` is refused `validation`.
- AC-64: Given a caller without `stock.view`, Then every read is refused 403; given no authentication, 401; and no read writes anything.

### H. Nightly quantity invariants

All checks are **read-only**, compare **exactly** (no tolerance), and run against **every tenant database in turn** (D-31).

- AC-65: Given a run, Then it returns for each tenant a structured finding list (check name, `location_id`, `product_id`, expected, actual, and for check 2 the first divergent movement `id`), exits non-zero when any tenant has a failing finding, a failing tenant does not stop the others from being checked, and it never inserts, updates or deletes any row in any tenant.
- AC-66: Given **invariant 1**, Then for every `(location, product)` the level's `quantity_on_hand` equals the sum of `stock_movements.quantity` over every type **except** `reservation` and `reservation_release`; a level with non-zero on-hand and no movements, and a movement with no level, are findings; a clean database reports none.
- AC-67: Given a test that inserts a `reservation` row (with a non-zero quantity) directly into the ledger for a pair, Then invariant 1 reports **no** finding for that pair (the exclusion is real), and when the exclusion is removed the same test reports one.
- AC-68: Given **check V**, Then for every pair the level's `total_value` equals the sum of the ledger's signed `value` over the same set of types; drifting `total_value` by 0.0001 in a fixture is reported.
- AC-69: Given **invariant 2**, Then for each sampled pair the running sum of `quantity` (same exclusion, in `(created_at, id)` order) equals each row's `balance_after`; a fixture with two rows swapped out of order, or a `balance_after` edited, is reported naming the first divergent movement; several movements in one millisecond (AC-56) are **not** reported; the sample defaults to 500 pairs, is configurable, can be given an explicit list of pairs or "all", and each sampled pair is checked over its whole history.
- AC-70: Given each of checks 1, V and 2, Then it has a **control**: a deliberately corrupted fixture on the real tables makes it fail, a clean fixture makes it pass, and each control proves the check read the tables it names (a check that scans the wrong table or an empty set must fail its own control).
- AC-71: Given a level with `quantity_on_hand` 0 and `total_value` not 0, Then the run lists it as `stranded_value` as an **informational** finding that does **not** set a failing exit status.
- AC-72: Given the run's output, Then it states, per tenant, which documented checks it did **not** run and who owns them: receipt-conversion invariant 3 (FP-254), `SUM(stock_batch_levels) = stock_levels` (FP-252), reserved quantity against open reservations (the reservations owner), and the reconciliation of `SUM(total_value)` to the inventory account (Finance).

## Out of scope

Each is named as a **forward dependency**; no placeholder column or table is built for any of them.

- **FP-251**: creating or managing warehouses and locations beyond what T-014 built, and refusing a location's deactivation while it holds stock (flagged: D-11 makes that refusal necessary).
- **FP-252**: `batches`, `serials`, `stock_batch_levels`, batch and serial movements, expiry, FEFO. The ledger carries inert `batch_id` and `serial_id` columns and the final key (D-2); FP-252 adds their foreign keys.
- **FP-253**: stock adjustments, counts, transfers (including instalment receipts and the `qty_variance` question), opening-stock entry screens, reorder alerts and `stock.low`, `stock_conflicts`, and **raising the zero-stock write-off** and its approval path (D-8). T-031 provides the `correction` movement they will post through.
- **FP-233 / FP-234**: the sale document, the in-sale decrement, the conversion-before-lock sequencing, offline sale replay and its conflict record. T-031 provides the writer, the lock, the guard and `already_happened`.
- **FP-254**: purchasing, `quantity_incoming` maintenance, receipt conversion (invariant 3) and a supplier return.
- **Reservations and productions**: `stock_reservations`, `stock_productions` and their tables; the two reservation movement types and `grn_return` are refused (D-4).
- **Finance**: posting, the journal link, the reconciliation of `SUM(total_value)` to an inventory account, and the approval threshold for a write-off.
- **FIFO costing** (§16 Q-3) and any valuation other than weighted average.
- **Unit conversion in any form.** The writer accepts base quantities only; converting a typed quantity is the document line's job (T-027 `UnitResolver`).
- Relaxing `products.stock_unit_id` immutability (Q-10, D-25), and the `large` partitioning profile (FP-179, D-21).
- Any screen, report, export, domain event or outbox message.

## Non-functional requirements

- **Correctness over speed, in this order**: lock, then read, then compute, then write; the cost and the guard are computed from locked values only.
- **No float** in any quantity or money path, in source or in a test fixture.
- **Bounded queries.** A batch of N commands must not issue a per-command product, location or employee lookup beyond a constant number of queries per distinct product, location and employee; the per-pair lock, insert and update are the only per-command cost (FP-426 measured the cost of ignoring this at 250 queries for 50 lines). The architect sets the exact budget.
- **Security**: no write route, no secret, no cross-tenant path; reads go through the tenant connection built from server configuration and never name a database. A refusal message states the reason and the offending field, never another row's data beyond the existing movement `id` in `replay_conflict`.
- **Portability**: behaviour is identical on MySQL 8.4 and MariaDB 10.4 (generated stored columns in a unique key are already precedent in this design).
- **Engine honesty**: AC-4 and AC-5 (unique key behaviour), AC-47, AC-51, AC-52 and AC-55 (real concurrency) are [ENGINE]-fenced and reported **NOT VERIFIED** until the engine gate lifts, as T-028 D-15; everything else is proven on the stand-in.

## Open questions

No question blocks the start of work. These are for the owner or the architect and none stops T-031.

1. **Owner:** confirm weighted average (not FIFO) is the 1.0 valuation (§16 Q-3). Built as designed; it is already the design's assumption. [not blocking]
2. **Owner:** is a **negative derived `avg_cost`** (on-hand positive while `total_value` is zero or negative) a case the shop can ever reach, and is holding the last cost the right treatment? D-7 chooses to hold; the design is silent. [not blocking]
3. **Owner:** `tracking_mode = none` with `track_stock = true` is refused for now (D-10) because nothing says what it means. Is it a legitimate untracked-quantity mode, or should it be impossible? [not blocking]
4. **Architect:** how is the write order of one pair made reproducible when two ULIDs share a millisecond (D-17, AC-56)? A monotonic id, a per-pair sequence or a clamped timestamp are all candidates; the spec requires only the observable. [not blocking]
5. **Architect / lead:** FP-179 is ordered "before FP-250 builds the ledger" in the backlog and is not resolved; D-21 builds the key as designed and leaves the `large` profile unsolved because adding `created_at` to the key would defeat replay protection. The lead should confirm the ordering is waived. [not blocking]
6. **Architect:** is the nightly check also put on the scheduler, and where does the 500-pair default live (D-20, D-31)? [not blocking]
7. **FP-253 owner:** a count with no difference writes no movement (D-26), so `last_counted_at` needs an operation of its own; and a negative count line's stored `unit_cost` must be the cost the movement returned (D-6). [not blocking]

## Assumptions

- The working tree has T-006 to T-028 in it, including `packages/organization` (`locations`), `packages/catalog` (`products`, the unit code) and `employees`; this branch's `main` does not, so the architect's plan starts by confirming the base.
- The design's §6.5 text is authoritative where this spec is silent; the 18-type enum and the movement table are read as final.
- Documents (sales, receipts, adjustments) do not exist yet, so `reference_id` and `reference_line_id` are **not** checked to name an existing row; the pair carries no foreign key by design, and the writer enforces their format and the type-to-reference-type pairing only.
- `created_at` is server time with millisecond precision (`DATETIME(3)`), stored in UTC.
- `locations.allow_negative_stock` defaults to false (T-014 D-11) and `products.cost_price` is per **stock** unit (§6.4).
- Money in the ledger is in the company currency; no currency column exists on either table (§6.5 "what the ledger stores").
- The permission key `stock.view` is not branch-scoped, following T-014 D-12.
- Stock-moving callers pass a quantity already converted to base and a cost shape matching their type; the writer does not recompute a document's own total.
