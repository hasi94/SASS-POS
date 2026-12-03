# Code review: T-048 (FP-280) HR payroll: salary structures, half A

Branch `ai/T-048-salary-structures`. Reviewer: `reviewer48`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `f9af728..65893ea` - CHANGES REQUESTED, one Critical, three Warnings

| ID | Finding | Disposition |
|---|---|---|
| R-1 | three default index names in the assignments and salary-components migrations are longer than the 64-character identifier limit of MySQL 8.4 and MariaDB 10.4 (70, 82 and 72 characters). The stand-in accepts any length, so every test passes, while on an engine the create succeeds, the separate key statement fails, the version is not recorded and every re-run fails | fixed `24df289`. Lead ruling: the two files are edited to give the three indexes explicit short names, as a recorded exception to the rule that committed migrations are not edited, because they exist only on this unmerged branch, no tenant has run them, and a later migration cannot repair a create that fails. A source rule on name length was added and seen red on the unfixed files; all 21 index and key names in the five files are now at most 64 characters. The catalogue was republished: rows 1 to 122 identical to main, only the checksums of 126 and 127 moved |
| W-1 | a refusal's trace arguments carry the submitted value (an amount, a percent, a name) unless PHP's setting that hides trace arguments is on; the official PHP images ship without a configuration file, so the default is off, and the sentinel test runs only with it on | not fixed in code in this task: no route or handler reports a refusal today. Filed as a platform follow-up for all modules (the same point was raised for bank details in T-042): production images must set it, a readiness check must fail when it is off, and refusals must be registered as not reportable when routes arrive |
| W-2 | the structure writer's touch sets only the update time and then requires exactly one changed row; on MySQL the driver reports changed rows, so an equal timestamp reports none and a valid line replacement would roll back | fixed `6cd4a45`: the touch accepts none or one changed row; red first through a stand-in trigger that reports no changed row; a held engine case added |
| W-3 | the wrong-key control in the operations sweep calls a real operation and proves nothing about the sweep | fixed `6cd4a45`: a scratch operation checking the wrong key, run through the sweep itself |

Suggestions applied in `6cd4a45`: S-1 (the core rejects a percent above 100), S-2 (a loop in the sentinel test tests the wrong variable), S-3 (the sentinel header overstates its coverage; the write-failure test covers all 11 writer statements). S-4 (the permission keys are held by no role but the owner role, which access keeps whole) goes to the business analyst as a decision row.

The developer's stated deviations were judged acceptable: no separate authorization matrix file, planted controls held as in-memory strings, list reads returning a page with a two-part cursor, the keys asserted as held by no role except owner, and the date refusal being unreachable from this half.

Done well (reviewer): the core uses one exact arithmetic and one rounding step, with an overflow check in the specified order naming the figure and an independent oracle over 500 seeded inputs; two worked examples were checked by hand against the code and match. Every handler has the same shape: permission, pure input, replay outside, lock, replay again, plain reads, write, audit, unique-key backstop. Locks are primary-key point lookups in ascending order, independent of input order. The refusal-context fence and the sanitized write failure are the strongest sensitive-data defences in the repository. Edits to existing tests are rows only.

## Outside this task, raised by the reviewer

The reviewer's scan reports three older default index names over 64 characters already on the merged tree (from T-010, T-029 and T-044). If true, the tenant tree as a whole cannot migrate on a real engine. Confirmed read-only by the developer: all three use the framework default name with no explicit name (68, 65 and 72 characters). These are merged migrations, so the repair is the owner decision; filed as its own follow-up.

## QA - docs/qa/T-048-salary-structures.md

Round 1: FAIL on BUG-1 (an older pricing source rule flagged the salary calculator's percent multiplication). Lead ruling: the line is not respelled to slip past the pattern; the rule gains payroll's calculation directory as a second allowed home, with controls (`a1942cd`). Round 2: PASS, recorded by the lead after the QA agent stalled; the whole suite showed the 10 expected failures and one load timeout that passes alone. QA added eleven test files closing 18 gaps found by mutation.

## NOT VERIFIED

- The reviewer ran nothing. Every engine claim, including the R-1 failure itself, is reasoned from the code and the framework source.
- Not read by the reviewer: most decision rows, the second half of the plan, the command classes and several small value classes, the catalogue file, and most test files beyond the sentinel, source-rule, operations-sweep and write-failure tests. QA is asked to weight those.
- No QA report existed at the time of the review.
