---
name: t050-salary-assignments-closeout
description: T-050 QA - PASS; survivor shapes in dated-history code (first row, clear, per-key superseded), raw insert-ignore gap, sleep does not sleep in Git Bash here
metadata:
  type: project
---

T-050 (2026-12-27): PASS, 0 production defects, 120 mutants, 9 survived the developer's suite (1 equivalent).

Recurring survivor shapes in append-only dated histories: a guard only tried after a prior row exists (first row never tried), only on value writes (never on a clear), a per-key flag with no fixture whose keys have unequal revision counts, a cursor never walked across a corrected date, a column passed through with only one value ever tested, a sentinel sweep that covers one write's conflict and not its twin.

**How to apply:** check these first on the next dated-history task (payroll periods, FP-281).

The payroll source rule does not see raw `insert ignore` / `insert or ignore`; `Qa/QaSalaryRawStatementTest.php` forbids raw statements in payroll src.

Waiting on a background run: plain `sleep N` in the Bash tool returned at once here; `python -I -c "import time; time.sleep(170)"` really waits. A serial python mutation driver (bytes restored in `finally`) with `pest --stop-on-failure` ran about 100 mutants in half an hour. See [[negative-control-every-guard]].
