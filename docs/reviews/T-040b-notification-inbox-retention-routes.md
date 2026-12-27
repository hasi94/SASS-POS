# Code review: T-040b Notifications: employee inbox, retention purge, the owed delivery column, HTTP routes

Branch `ai/T-040-notification-channels` (second deliverable after T-040). Reviewer: `reviewer40b`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `79a81a7..a406e11` - APPROVE, no Critical, three Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | both purge selects sorted by id while filtering on status and creation time with a limit and a locking read; on InnoDB that invites a primary-key scan that locks rows outside the range and the gap after the last row, blocking new deliveries during a batch | fixed `4fc3c97`: both selects read in the order of the `(status, created_at)` index; the delete phase is one select per status, merged up to the batch size. A held engine case checks the plan and the lock footprint; it has never run. NOT VERIFIED |
| W-2 | the test that a route's permission key matches its handler's accepted the handler's own 403, so it could not catch a mismatch | fixed `4fc3c97`: the single-key holder must not get 403; a route declaring another key turned the test red |
| W-3 | no test showed that a caller holding every key cannot read or mark another employee's notifications | fixed `4fc3c97`: a case with the owner token (mark answers not found and leaves the row unread; list shows nothing of the other employee; mark-all marks none of theirs). QA added its own in parallel |

Suggestions applied in `4fc3c97`: S-1 (a digit string above the integer maximum is refused as validation, not capped silently), S-2 (the expire phase no longer locks and reads each row twice), S-3 (the delivery-counts route is covered by the cross-tenant sweep with different counts per tenant; its exemption row was removed), S-4 (the no-send-route test walks constructor types recursively, with a two-level planted control). S-5 (a failed delivery older than the retention period can be retried and is then expired by the next purge) is logged as a decision, no code.

QA's one point (an unknown body key is refused without naming the key): ruled as built. A caller's own key name is never echoed back, the same rule as T-040 review W-7.

Done well (reviewer): inbox isolation is built in (the commands carry no recipient field, one query builder filters by the actor, a source scan enforces both; another employee's id and a missing id answer identically); the error envelope sends the catalogue message only and the status map has no default arm; the purge uses one clock value per run, re-filters by status in the delete statement, terminates, and audits committed counts before rethrowing; no deadlock cycle found in the lock order between the link check, the purge and an attempt; migrations follow expand then contract, the orphan pre-check reports a count and never an id; customers uses the published contract only; existing tests were extended, none weakened.

## QA - docs/qa/T-040b-notification-inbox-retention-routes.md

Round 1 (`a406e11`): PASS. Gate: pint, phpstan, deptrac clean; pest 10 failed, 1749 passed. Nine failures are env-only (no `.env` in the worktree), the tenth is the baseline vocabulary sweep. 40 mutants, 39 killed by the developer's tests, the survivor (the queued-row retention boundary) killed by a new QA test.

Round 2 (`4fc3c97`): see the QA report.

## NOT VERIFIED

- The reviewer did not re-read the fix commit.
- Every InnoDB behaviour: the index choice and lock footprint of the purge selects (W-1), the lock-order reasoning, the shared lock of the link check making a purge wait, SET NULL on delete, the foreign key itself.
- The purge command across a real fleet of tenant databases; no scheduler runs it yet (FP-319).
- The generated OpenAPI document and catalogue beyond the new entries.
- No clean full gate with a `.env` has run on this branch.
