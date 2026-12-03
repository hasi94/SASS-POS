---
name: t048-payroll-half-a-closeout
description: T-048 payroll half A QA - no product defect found; 229 mutants run, 18 real test gaps closed by QA tests; why a mutation attribution script must look at every failing path; fixtures can trip repo-wide scans; two parallel-agent environment traps on this machine
metadata:
  type: project
---

T-048 (payroll definitions plus the pure core, `packages/payroll`) verdict FAIL on one defect and nothing in the product logic: a T-029 pricing source rule (`QaPricingSourceRulesTest` AC-25 (b), repo-wide scan of every `packages/*/src` for `multipliedBy(... rate|percent ...)`) flags `SalaryCalculator::amountOf`. Only a WHOLE-suite run shows it (developer and reviewer ran none): always run the whole suite on a task that adds a package, because older repo-wide source rules scan new packages. The value QA added was test strength: 229 distinct mutants over the production files, the developer suite killed 196, 15 survivors were equivalent or unreachable, and 18 were real gaps that new tests under `packages/payroll/tests/Qa/` now kill.

**Why:** the developer wrote most tests after the code and claimed mutation results for the plan's list; two of the claims did not hold. Plan mutation M6 (loosen the id anchors) survives the developer suite because the "trailing newline" row in `PayrollInputTest` is 25 characters plus a newline (26 bytes), which the length check refuses before the anchor matters. A discriminating row is a full 26-character id plus a newline.

**How to apply:**
- Look for rows that are refused for a *different* reason than the one they are named after: a boundary row must be one step inside every OTHER rule (right length, right alphabet) so only the rule under test can refuse it.
- A fixed fixture clock equal to the seed instant hides every `updated_at` / `deleted_at` bug (two survivors). Move the clock before the write under test.
- A test for a copy operation must give the request a value that differs from the source's value (a clone that copied the source description survived).
- Tests that name "all rows" in a sequence can pass vacuously when a count coincides (audit line_count equal to the added count): make supplied, added and changed all different numbers.
- A mutation driver that reports "killed by" must treat a failing path outside the new test directory as a developer kill; sorting the failing paths and testing "any QA path present" mislabels kills. Run the developer-only phase first, then the QA-only phase on its survivors.
- `--stop-on-failure` still reports several failing files when a mutant breaks shared helpers; do not read it as "first failure".
- A generated JSON fixture is first-party content for repo-wide scans: a random code `MIT` tripped `QaDocumentationAccuracyTest` (word-boundary licence scan over every file under `packages/`). Generate fixtures from an alphabet/filter that cannot spell a scanned word, and run the whole suite once with the fixture in place.
- PHPStan level 6 rejects: generic `Page` in a docblock without its item type, a template-covariance mismatch for a callable returning `Page<A>|Page<B>`, `sprintf` of a constant compared with a literal (constant folding), by-reference closures stored in an array typed `callable(): void`. Run `vendor/bin/phpstan analyse <your test dir>` (about 10 s warm) before the whole gate.
- Heredocs in the Bash tool collapse backslashes (also inside Python and `sed`): write PHP/Python containing `\n` or `\A` with the Write tool, then edit with the Edit tool. A `sed` replacement of `\\n` inserts a real newline.

**Environment traps seen on this machine (2026-12-03):**
- Other agents run their own gates in sibling worktrees at the same time and share the session scratchpad directory. Warm PHPStan runs and whole-suite runs slowed several-fold; one warm PHPStan made no progress for 85 minutes (cpu 8 s) and was stopped by hand (Stop-Process worked here, no denial). A cold run (cache directory removed, which itself takes minutes on Windows) finished in 8 to 25 minutes. Cap a warm attempt with a watchdog and keep the cold run as the authority.
- A driver started with `&` inside a `run_in_background` call exits at once as far as the tool is concerned while the work continues: a second pest run started "while the first finished" collided on the shared tenant fixture file and produced three bogus failures. Check for a live `pest` process before any run.
- `subprocess.run(timeout=900)` in the mutation driver died once under load; give the driver a long timeout and let it resume from its JSON.
