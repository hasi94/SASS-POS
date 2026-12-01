# Code review: T-041 (FP-271) HR: attendance - clock in and out, overtime, breaks, shifts

Branch `ai/T-041-hr-attendance`. Reviewer: `reviewer41`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `489907c..0fdff40` - CHANGES REQUESTED, one Critical, five Warnings

| ID | Finding | Disposition |
|---|---|---|
| R-1 | a correction was judged only against the punches of its own business date. An added clock-out placed after the next date's clock-in, or a void of an old clock-out, left two overlapping sessions or an open session behind later ones: a day paid about 14 hours, the employee's real clock-out refused, and an open session payroll could not see (AC-31, AC-48) | fixed `ebe1dc5`: the result is also judged against the employee's effective punches on other dates (the state before the date's first punch must be out; the result must sort strictly before the next neighbour; a result ending open with any later punch is refused), at request and again at approval. Five slice tests red before the fix |
| W-1 | no index led with employee and punch instant, so every clock event scanned and locked the employee's whole history | fixed `ebe1dc5` by a new expand migration (catalogue 88); the committed table migration was not edited. Plan shape is a held engine case. NOT VERIFIED |
| W-2 | a soft-deleted branch had no timezone, so recomputing any day first punched there threw, blocking corrections, rebuilds and a leaver's payroll lock | fixed `ebe1dc5`: the stored zone is answered for soft-deleted branches; a missing row or invalid zone still fails closed |
| W-3 | payroll unlock cleared every day under the reference, including employees locked after its discovery read and so not row-locked by it | fixed `ebe1dc5`, as the architect ruled: the locked read is scoped to the employees found; a late employee stays locked until a second unlock |
| W-4 | lock order against code outside attendance (the access seat count and last-owner checks lock employee rows in scan order; delete-shift takes the shift before assignments while assign-shift takes the employee, assignments, then the shift): deadlock cycles are possible, and the access handlers do not retry | not changed in this task: needs a real engine to assess. Filed as a follow-up and to be recorded in the plan's lock table |
| W-5 | the source rule allowing one discovery read before the employee lock did not look inside private helpers and exempted calls by method name alone | fixed `ebe1dc5`: helpers are expanded, exemptions are keyed by type and method, the lock pattern is limited to the employee-lock helpers, with planted controls. The tightened rule found no violation in the code |

Architect's conformance points, same commit: the duplicate-punch fallback re-reads the winner under a shared lock; the refusal for a stale session on a locked day now comes before the duplicate refusal (AC-27 order). Suggestions applied: S-1 (comment corrected: unknown id is not found, a row at another branch is not permitted), S-3 (an overtime record takes the day's current branch on reopen and revive), S-4 (the payroll actor must be a live employee, checked before any lock), S-7 (shift and assignment handlers normalise the actor and read the clock once). Recorded as decisions or follow-ups: S-2 (a self-clocker can learn whether an id is a stored punch id; no content leaks), S-5 (readiness reads per employee while 500 employee rows are locked), S-6 (nothing stops half-day minutes at or above full-day minutes).

Three reads inside write transactions take no lock of their own (shift resolution, rostered dates, day finality); they are correct only because the employee row is already locked. NOT VERIFIED on an engine.

Done well (reviewer): the clock event follows the planned check order, with replay checked before and inside the transaction and the punch plus every affected day's recompute in one transaction; one lock helper in ascending order used by every attendance writer, on a row that always exists; time handled as integer milliseconds in UTC with explicit zones, DST gaps and folds defined, an unknown zone failing closed; day figures floored once per day, grace as a threshold, the overtime reaction as a pure table; punches append-only with one void gateway; the third-person rule on approve and reject; audit rows without free text; the settings sync idempotent and never deleting, with safe defaults for tenants seeded earlier; existing tests only gained rows.

## QA - docs/qa/T-041-hr-attendance.md

See the QA report (round 1 runs on `ebe1dc5`, after the review fixes).

## NOT VERIFIED

- The reviewer did not re-read the fix commit, and did not read most test files nor about half the smaller handlers (list and get operations, create, update, deactivate and reactivate shift, end and delete assignment, reject overtime, several row classes and rule classes). QA was asked to weight those.
- Every engine claim under ENGINE_HOLD: row, gap and next-key locks at repeatable read, that the lock order prevents deadlocks (W-4), the read view after a unique violation, the index plans (W-1), JSON validity DDL on MariaDB 10.4 and MySQL 8.4.
- Most developer tests were written after the code and proven by mutation, not seen red first.
- No clean full gate with a `.env` has run on this branch.
