# Code review: T-044 (FP-272) HR: leave types, requests, balances and approval

Branch `ai/T-044-hr-leave`. Reviewer: `reviewer44`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `ddc08c4..c7dab2b` - APPROVE, no Critical, six Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | a locking read on a balance row that does not exist yet, and three shared range reads, were each followed by an insert into the same index; on InnoDB such reads take gap locks that do not block each other, so two different employees adjacent in the index could deadlock on their first posting | fixed `b5facbe`: those reads, and the replay re-check by id (same exposure, found by the developer), are plain reads taken after the employee row lock, which is what serialises one employee's writers; unique keys remain the backstop. A held engine case covers two adjacent first grants. NOT VERIFIED |
| W-2 | decisions locked the request and then read the leave type, while the leave-type writers lock the type and then read its requests: a cycle | fixed `b5facbe`: approve, reject, cancel and revoke read the type right after the employee lock and before the request lock; lock probes for all four; a held engine case. NOT VERIFIED |
| W-3 | a soft-deleted employee's leave ledger was unreadable | fixed `b5facbe` (lead ruling, D-56): the ledger and the balances of a soft-deleted employee are readable with the view key; an id naming no employee stays not found. Adds one method to the access contract |
| W-4 | no test failed if the application-level duplicate-entitlement check was deleted, because the database key gave the same refusal | fixed `b5facbe`: the second grant is asserted to issue no write; the backstop answers already granted only after re-reading that an entitlement exists and rethrows any other uniqueness failure |
| W-5 | the refusal sweep read only literal refusal names and was tree-wide, so a reason raised through a helper went unseen | fixed `b5facbe`: per handler, helpers expanded to their fixed reasons, with planted controls. It found no wrong list in the 18 handlers |
| W-6 | a holder of only the basic request key can tell an unknown request id from another person's, and a stored id sent with a different payload answers the replay conflict | accepted as built (D-62): ids are not guessable, no content is disclosed, and the order is the spec's |

Architect's rulings and conformance points, same commit: the half-day margin of the balance check is tested as 4.5 available against 5 days; a leave-type writer's first data call must be the locked read of the type (the shared read by code for create only). Suggestions applied: S-1 (a request beyond the current UTC year plus one is refused), S-2 (the two-years ledger test really uses two years), S-4 (a named constant). Filed: S-3 (an index for branch-filtered request lists); S-5 is covered by the two held engine cases.

Residuals not changed: two leave types created at the same moment can deadlock and one is retried; the deadlock class with access checks and employee handlers (FP-527); a soft-deleted employee reading their own balance is still not found and untested.

Done well (reviewer): the ledger is the single source of truth, one writer for both tables, the balance row recomputed from the whole ledger after every post, days in integer half days; no path takes or releases twice (request, approve, reject, cancel pending, cancel approved and revoke traced twice each and in every order, including types with no balance); balance decisions read the ledger, never the stored row; overlap judged over the whole range across all types and re-judged at approval; counted dates snapshotted once; no free text in audit rows or failed-write errors; authorization first everywhere with the stated branch re-asserted in the transaction; one injected clock and the branch's local date; expand-only migrations with indexes matching the queries; existing tests only gained rows; the sampled tests assert behaviour.

## QA - docs/qa/T-044-hr-leave.md

See the QA report (round 1 runs after the review fixes, at `b5facbe` or later).

## NOT VERIFIED

- The reviewer did not re-read the fix commit, and did not read about a third of the smaller production classes (the type row class, settings and policy reader, limits, several value sets, the deactivate, reactivate and get handlers, every command and result class, most of the payroll leave contract files) nor most test files. QA was asked to weight those.
- Every engine claim under ENGINE_HOLD: gap and row locks at repeatable read (W-1, W-2), the employee lock serialising leave against attendance, payroll and employee handlers, the snapshot starting after the lock, the stored generated entitlement marker with its unique key on MariaDB 10.4 and MySQL 8.4, a duplicate-key error inside the grant transaction not aborting it.
- Nearly all developer tests were written after the code and proven by mutation, not seen red first.
- No clean full gate with a `.env` has run on this branch.
