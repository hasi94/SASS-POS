# Code review: T-042 (FP-263) Finance: cash and bank accounts, transfers

Branch `ai/T-042-cash-bank-accounts`. Reviewer: `reviewer42`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `9d836ff..99c8a5e` - CHANGES REQUESTED, one Critical, two Warnings

| ID | Finding | Disposition |
|---|---|---|
| R-1 | two posts under the same transfer id racing: the loser waits on the account lock, then reads a balance that already counts the winner and is refused for insufficient balance instead of answering a replay (AC-54). Worst when a whole balance is moved and the client retries: the operator sees a refusal for a transfer that posted | fixed `1c21df7`: before refusing, the handler looks for the winner's movement rows in the same read view and answers a replay or the idempotency conflict. Stand-in tests for both payloads; a held engine case for the two-connection race. NOT VERIFIED on an engine |
| W-1 | spec and decisions were never revised after the plan's questions Q-1 to Q-5, although the journal-reversal guard was built | fixed `54eb772`: AC-83 to AC-85 added, sixteen ACs revised, decisions D-28 to D-35 |
| W-2 | the catch-up path (a transfer whose journal entry was already reversed) was refused for insufficient balance unless the account may go negative | fixed `1c21df7`, as the architect ruled: the original entry is peeked before the transaction and the destination overdraft check is skipped when it is already reversed; the test now runs with the default setting |

Also fixed in `1c21df7`: an entry under the transfer key with no movement rows is a runtime error on both the replay and the conflict path (plan Ruling 7 step 8). Suggestions applied: S-1 (the posting contract's reverse now says source-owned entries are reversed through their own operation and that the guard lives in the handlers), S-2 (the financial-accounts contract tells callers to lock the ledger account first and that the usable check does not make a caller's own overdraft check safe), S-4 (allow-list comments moved above their own rows). S-3 (update checks field shape before the id) left as built and recorded in the plan.

Open after review, filed as follow-ups: the journal-reversal guard lives in the handler, so a direct caller of the published reverse is not guarded; the guard keys on the source type alone and will also cover later deposit and withdrawal entries; the overdraft rule holds only among this task's own writers.

Done well (reviewer): one money path end to end (strict grammar, scale 4, exact rounding, comparisons on big decimals, no float, zero and same-account refused); both movement rows and the journal entry in one transaction; replay judged from stored rows outside the transaction, so it still answers after a period closes or an account is deactivated; three guards on a single transfer id; reversal as one compare-and-set over both rows with an exact row count; lock order matching the plan in every handler; authorization first in all eleven handlers, proven by a statement-capture matrix; bank details masked through one helper and never in audit rows, refusals or the published snapshot; existing tests only gained rows.

## QA - docs/qa/T-042-cash-bank-accounts.md

Round 1 (`54eb772`): FAIL on BUG-1 (when the database write of a financial account fails, the framework's error message carried the statement with the account number, IBAN and SWIFT substituted in, and the handler logs it). Fixed `a3bacf9`: the writer throws an error carrying only the operation, SQLSTATE and driver code, with no previous exception, still recognised by the deadlock retry and the duplicate-key handling. Gate: lint, phpstan, deptrac clean; pest 12 failed, 1355 passed: nine env-only (no `.env` in the worktree), the baseline vocabulary sweep, and the two BUG-1 cases. 71 mutants, all killed in the end; eight had survived the developers' tests (lock order on reversal, a writer guard, permission before body validation) and are now killed by QA tests. AC-1 to AC-85 mapped.

Round 2 (`a3bacf9`): see the QA report.

## NOT VERIFIED

- The reviewer did not re-read the fix commits.
- Every engine claim under ENGINE_HOLD: the read view after a lock wait (the basis of the R-1 fix and of the overdraft rule), lock waits and order, deadlock freedom, the duplicate-key backstops under concurrency, the concurrent create, transfer, deactivation and reversal races (AC-31, AC-54, AC-57, AC-58, AC-66), the wide-number sum (AC-35), the generated live-holder key with its unique index on MariaDB 10.4 and MySQL 8.4.
- The fix round and the BUG-1 fix were verified by targeted runs, not by a further full gate.
- SWIFT is shown unmasked to view-only callers (the spec masks only the account number and IBAN): owner to decide.
- No clean full gate with a `.env` has run on this branch.
