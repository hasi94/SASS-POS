---
name: project-t050-salary-slices
description: T-050 salary writes, reads and calculation (chunks J to L) - test traps, stand-in limits, and the worktree-isolation refusal.
metadata:
  type: project
---

- A session may only write inside its own worktree; a brief naming another worktree path is a mistake to report before any write. Bash is not blocked there, which is not permission.
- `AccessSeed::employee()` returns its generated id even when `id` is overridden.
- SQLite walks a unique key backwards, so dropping a `revision desc` tie-break stays green behaviourally; pin the executed SQL.
- `PayrollWriteFailed` extends `PDOException`, not `QueryException`: a "too wide catch" mutation needs a raw `QueryException` seam.
- Anonymous rows subclasses with counters need `@return X&object{latestLooks: int}` for PHPStan.
- `tests/Support/SalaryStatementLog` + `LockMarkingGrammar` give the BEGIN/lock/read order of a payroll operation.

**Why:** each cost a red run or a rerun on 2026-12-27.
**How to apply:** chunk M and FP-281 pay-lock work in `packages/payroll`.

Chunk M traps: literal test ids must be valid ULIDs (no I, L, O, U); a basic near 1e14 written through the operation comes back as a float on the stand-in, use a whole number; sweeps with worked values beat hand-written ids.
