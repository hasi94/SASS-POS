# Code review: T-049 Finance: financial statements, read side

Branch `ai/T-049-financial-statements`. Reviewer: `reviewer49`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `f7ab100..9b071f7` - CHANGES REQUESTED, one Critical, two Warnings

The reviewer found no defect in the production code (arithmetic, signs, SQL, authorization), by reading only.

| ID | Finding | Disposition |
|---|---|---|
| R-1 | the held engine case E-3 expected a running balance of 135.0000 on page two of the ledger, where the row is JE-000003 with 110.0000; it would fail against correct code on the first engine run | fixed `139a79c`: pages one to three asserted by entry number and running balance, page three equal to the closing balance. Not run (the case is held), checked by reading |
| W-1 | an unknown-field refusal copied the caller's key names, of any length and content, into the message and the context | fixed `139a79c` (lead ruling): in the statements slices a key name is echoed only when it is 1 to 64 lower-case letters, digits or underscores; any other key is counted in `context.unnamed`. Red first. The shared helper used by cash and expenses is unchanged: follow-up |
| W-2 | the decimal case in the reads test cannot detect float addition at its sizes; it proves only four-place formatting | fixed `139a79c`: the title and comment say what it proves. The source rule against float arithmetic remains the guard |

Suggestions, all applied in `139a79c`: S-1 (a chart with a parent cycle now raises an error naming ids only, instead of silently leaving those accounts out; red first), S-2 (the closed status comes from the contract enum), S-3 (the E-3 title claims only that an uncommitted posting is in no figure), S-4 (a balance sheet test title matches its body), S-5 (rule (b) of the source rules and its control share one function list).

Done well (reviewer): the journal is read once per report, before the chart, with a test showing an account committed between the two reads is placed, not dropped; the ledger page and its balances come from one statement; every amount after the database sum is exact decimal with rounding refused; worked examples compared whole against literals; the authorization matrix covers every other key, a null actor, a malformed actor and a deleted holder; each source rule has a planted control; edits to older tests only add rows; no migration and no change under the database folder.

## QA - docs/qa/T-049-financial-statements.md

QA round 1: PASS, 0 defects. The whole suite ran on the final tree with only the 10 failures expected without a `.env`. 50 mutants, none surviving; six that the developer tests missed are closed by QA tests.

## NOT VERIFIED

- The reviewer ran nothing and did not re-read the fix commit. The developer's red-then-green and mutation claims are taken on trust.
- Every engine clause, E-1 to E-6: syntax, plans and index use on MySQL 8.4 and MariaDB 10.4, the derived-table join, isolation, wide sums, timings, collation order.
- Not read at all: `SampleLedgerTest`, `StatementAssemblyTest`, `StatementCodesTest`, and the request classes of the general ledger, profit and loss and balance sheet slices. Read only in part: `StatementReadsTest`, `StatementInputTest`, the four slice tests, `StatementInvariantsTest`, `QaStatementSourceRulesTest` (rules (c) controls to (h) unread), the engine cases E-1, E-2 and E-5, and the result classes. QA is asked to weight those.
- Relied on without review: the shared permission check, the posting and reversal service, and the account type's normal side.
- The plan's as-built section and the two documents may still say the statements key check delegates to the shared helper; after W-1 it no longer does.
