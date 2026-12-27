# Code review: T-043 (FP-497) Finance: bank transactions

Branch `ai/T-043-bank-transactions`. Reviewer: `reviewer43`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `fa8aac3..36d9844` - APPROVE, no Critical, two Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | a reversal decided "already reversed" from a plain look before its transaction; if the entry was reversed through the posting contract after that look and before the movement lock, a money-in reversal ran the overdraft check against a balance already missing the money and could wrongly refuse (a retry healed it) | fixed `63bb26b`: the entry is locked after the movement and its status decides; the balance stays the first plain read. A stand-in test red before the fix; a held engine case. NOT VERIFIED. The transfer reversal of T-042 has the same narrow window and was not changed (follow-up) |
| W-2 | the counter-account mismatch tests asserted only the code and field, so the two messages could be swapped unnoticed | fixed `63bb26b`: message and control type asserted per case, proven by swapping the messages |

Suggestions applied in `63bb26b`: S-1 (an entry's two lines must be a debit then a credit on different accounts, otherwise the corruption error), S-2 (a financial account created between the first look and the lock is retried once instead of ending in a logic error), S-3 (a note that a new stored movement type must be added to the type enum first), S-4 (the non-transfer guard is asserted inside the flip method). S-5 (the reverse key's description still says transfer) is deliberate and has a follow-up.

The five findings of T-042 this task was designed to avoid were confirmed avoided: same-id races answered before any state or balance check; the catch-up skipping the overdraft check; both writer operations wrapping their failures; permission before the body; locks ascending in both id orders.

Done well (reviewer): a positive request amount with the type fixing direction and a signed stored amount, exact decimals throughout; journal lines exactly as the spec orders them and the counter read back from the right line; the control-type check before the type table and every asset account refused as counter; the look-up made twice (before the transaction and as the first read after the account lock), the lost-race path, the primary-key backstop after a full rollback, transfer ids and transaction ids kept apart; the flip guarded on status and on being a non-transfer row with exactly one row changed; the write-failure class keeping retry detection; authorization first with the adjust key checked as soon as the type is known; a sentinel description absent from audit rows, logs and refusals; existing tests only extended.

## QA - docs/qa/T-043-bank-transactions.md

Round 1 (`63bb26b`, after the review fixes): PASS, 0 defects. Gate on the final tree: lint, phpstan, deptrac clean; pest 10 failed, 1442 passed: nine env-only (no `.env` in the worktree) and the baseline vocabulary sweep with its two known hits. AC-1 to AC-69 mapped. 93 mutants: 90 killed by the shipped tests, 2 killed by new QA tests (the counter rule comparing only the subtype; a missing line-shape check), 1 equivalent.

## NOT VERIFIED

- The reviewer did not re-read the fix commit, and did not read about a third of the test files and several small classes; QA weighted those.
- Every engine claim under ENGINE_HOLD: the two-connection races (AC-32, AC-36, AC-38, AC-48), the read view after a lock wait, lock order and deadlock freedom against transfers and the account handlers, the locked read of the original entry in a reversal (protected on the stand-in only by a source scan), the page's engine plan, the wide-number sum.
- A failed insert of the journal entry by the posting service itself can carry the entry description in the framework's error text (outside this task's own writes; follow-up).
- Every developer test was written after its code and proven by mutation, not seen red first.
- No clean full gate with a `.env` has run on this branch.
