# Code review: T-047 Gate: test memory without a `.env`, and the host analysis test's timeout

Branch `ai/T-047-gate-memory-and-timeouts`. Reviewer: `reviewer47`, read-only, ran no tests or builds. Saved by the lead. A tooling fix with no spec or plan stage and no separate QA stage.

## Round 1 - commit `ddeae45` - APPROVE, no Critical, three Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | four child calls each had an 1,800-second limit, so a shared hang could use 7,200 s of the test step's budget of about 7,644 s and end as a gate timeout instead of a test failure | fixed `94a71e5`: the static analysis calls keep 1,800 s, the boundary check calls get 600 s (measured cold 163 s); worst case 4,800 s, stated in the docblock |
| W-2 | the 3G limit does not remove the cause: a warning retained on every application boot when no `.env` exists (about 12,000 of them), which also causes the 10 failures expected without a `.env`; CI's quality job has no `.env` either. A leak up to 3G would now pass | not fixed in this task: follow-up FP-587, then tighten the limit |
| W-3 | the commit message said the run peaks near 660 MB, the comments said about 570 MB | fixed `94a71e5`: both comments give the measured figure of 2026-12-03 (peak allocated 660 MiB, in use 596 MiB) |

Suggestions applied in `94a71e5`: S-1 (the memory-limit test has a ceiling of 4 GiB; seen red with a larger value), S-2 (a comment in the CI workflow pointing to the test configuration file), S-3 (the static analysis child passes the same memory flag as the gate's own step).

Done well (reviewer): the limit lives in the one file every test entry point reads, confirmed against the test runner's source; the new test pairs "written down" with "in force at runtime"; no existing assertion changed.

## Evidence (lead)

`composer check` on `ddeae45`, from a cold analysis cache with no `.env`, ran end to end in 80 minutes on 2026-12-03: lint passed, static analysis no errors, boundary check 0 violations, and the test step finished with exactly the 10 failures expected without a `.env`. An earlier attempt on a machine shared with two other gates hit the 7,800-second limit in the static analysis step. After `94a71e5`: lint and static analysis clean, the two changed test files 8 cases with 0 failed (developer run). The whole gate was not re-run after `94a71e5`.

## NOT VERIFIED

- The reviewer ran nothing and did not re-read `94a71e5`.
- That the analysis children fit their memory on a cold cache in CI; the behaviour of parallel workers (no script uses them).
- A green gate: the exit code is still 1 without a `.env` because of the 10 expected failures.
- For the owner: the reviewer suggests `CLAUDE.md` could note that the gate shows 10 known failures without a `.env` and that a cold run took about 80 minutes. Not edited; it needs the owner's approval.
