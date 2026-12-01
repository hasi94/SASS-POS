# Code review: T-045 (FP-508) HR: approved leave shown in attendance days

Branch `ai/T-045-leave-in-attendance`. Reviewer: `reviewer45`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - diff `502b0d2..669dc37` (code) - APPROVE, no Critical, six Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | the source rule on what the day writer may call ended in a default that allowed everything, so a locking read added to the writer would have passed | fixed `19b521f`: a closed list by type and method; planted controls, and a locking read added to the real writer turns the rule red |
| W-2 | the rule inside the refresh door exempted the rebuilder by type only, so a refresh calling the whole rebuild would have passed | fixed `19b521f`: only the exact methods the refresh uses; planted controls |
| W-3 | the fifth deletion condition looked only for an overtime record of the one existing type, while the foreign key is on the day whatever the type; a later second type would make the leave decision fail with a database error | fixed `19b521f`: any overtime record naming the day keeps the row; red before the fix |
| W-4 | the day seed helper had been changed to update an existing row silently; it hid no production bug (production inserts never use it) but could give a test a mixed row without notice | fixed `19b521f` (lead ruling, following the reviewer over the architect's earlier acceptance): the helper is insert-only again and an explicit update helper is used by the tests that edit a day an approval wrote |
| W-5 | a contract-values case still listed the on-leave status as unknown and passed for a different reason | fixed `19b521f`: a listed-but-unbuilt status for the unknown case, and a separate case for on-leave without a link |
| W-6 | the refresh made about six round trips per date while the decision held the employee lock (around 2,000 statements for a year-long request); the rebuild read leave again for every date | fixed `19b521f`: leave is read once for the whole range in the refresh and in the rebuild; a 30-date refresh went from 30 leave reads to 1 |

Suggestions applied in `19b521f`: S-1 (plain reads allow-listed by exact method, including the one conditional delete), S-2 (a docblock line: whether a row with no basis exists can depend on history), S-4 (leave quantities asserted as four-decimal strings in tests). Not applied: S-3 (future on-leave rows keep the shift they were written with and block deleting that shift or assignment: decision D-43, follow-up), S-5 (no column guard in the expand migration: committed migrations are not edited, decision D-45).

Done well (reviewer): the status and review rules are pure and integer-based, with on-leave first, lateness and early leaving excused only on the leave's own half, a missed clock-out taking priority, worked and overtime minutes untouched; the link goes to the larger quantity then the lower id, independent of input order; one day writer shared by refresh and rebuild, so the two give the same row by construction; the only delete on the day table is the guarded one in the refresh; the refresh sits after the status update and before the audit row and fails the decision closed; every writer of an employee's days takes that employee's row first; the contract's constructor rules stop a default hiding a forgotten field; the older tests were inverted honestly.

## QA - docs/qa/T-045-leave-in-attendance.md

QA round 1: FAIL on BUG-1 only (an older contract-run test had no stop before the new contract step; test-only). Fixed `677b707`, verified by running that file alone (6 cases, no failures), lint and PHPStan. The whole gate was not re-run after the fix.

## NOT VERIFIED

- The reviewer did not re-read the fix commit, read tests by sampling only, did not read the held engine test, and checked AC-38 to AC-54 only in part; the list of unread test files is in the lead's session record. QA was asked to weight those.
- Every engine claim under ENGINE_HOLD: gap and next-key locks now that leave decisions insert day rows (two decisions for adjacent employees), the single retry absorbing a deadlock, lock upgrades on day rows inside one decision, whether the contract migration's key reuses the expand step's index, decimal round trips on MySQL, visibility of plain reads taken after the employee lock.
- Most developer tests were written after the code and proven by mutation, not seen red first.
- No clean full gate with a `.env` has run on this branch.
