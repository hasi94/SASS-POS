# Code review: T-046 (FP-266) Finance: expenses

Branch `ai/T-046-expenses`. Reviewer: `reviewer46`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `fbba4db..1ce29d4` (code) - APPROVE, no Critical, two Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | two docblocks said the category name is free text deliberately not audited, while the create and update handlers audit it, as the spec requires | fixed in the review-fix commit: the comments now say the name is audited and that the description, references and reasons are the bound free text a failure must not carry |
| W-2 | if a payment's journal entry is reversed directly through the posting contract with another date or text, the ledger shows it reversed while the expense, payment and movement still read paid; nothing double-counts and no money can move twice, but an operator has no signal | not changed in this task (decision D-40, the gap the spec accepts): filed with the follow-up for the contract-level guard. No operation in the product makes such a call today |

Suggestions applied in the review-fix commit: S-3 (the expense read reads the expense once), S-4 (clearer keys in the payment test's data set). Not applied: S-1 (two created-by columns could be required) and S-2 (an index on status with the expense date for the approval queue): the migrations are committed and are never edited, so both are follow-ups. S-5 (a payment dated before the expense's own date is accepted) is logged as a decision.

Done well (reviewer): amounts as exact decimal strings throughout, the pay request carrying no amount and paying the locked row's amount; the six legal transitions only, each flip a compare-and-set on its source status changing exactly one row; self-approval refused case-insensitively and before the replay check; pay and reverse following the plan's lock table, with the second look as the first plain read after the last lock and source-rule controls that do fail; pay against cancel and against a second pay serialised on the expense row; a lost same-id race answered as replay or conflict, an entry with no payment row raising an error; reversal decided on locked rows with three compare-and-set flips; the six closed-code edits leaving the seven older movement types and the transfer legs classified as before; the category as an account referrer; permission first in all 15 handlers with the id checked before the body; no description in any audit row and failed writes carrying no bound text; expand-only migrations; older tests only gained rows.

## QA - docs/qa/T-046-expenses.md

QA round 1: PASS, 0 defects, 8 notes; the whole gate ran on the final tree with only the 10 failures expected without a `.env`.

## NOT VERIFIED

- The reviewer did not re-read the fix commit, and did not read the view, summary and refusal classes, the list and get category handlers beyond their permission check, the command classes, most test files, nor the held engine test. QA was asked to weight those.
- Every engine claim under ENGINE_HOLD: lock modes and gap locks, deadlock freedom against transfers, bank transactions, the financial-account and chart-of-accounts handlers and period transitions, the snapshot timing of the second look.
- Whether the amount parser enforces the integer-digit ceiling of the stored decimal (assumed unchanged from the earlier finance reviews).
- Most developer tests were written after the code and proven by mutation, not seen red first.
- No clean full gate with a `.env` has run on this branch.
