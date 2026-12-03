---
name: t048-payroll-half-a
description: T-048 half A (packages/payroll) - gotchas that cost time, the real shape of the tree, and what the gate needs
metadata:
  type: project
---

Payroll is a path package like HR (provider in bootstrap/providers.php, deptrac layers, PHPStan paths, Composer lock row). The tenant tree top is 127 after its five files.

- **Bash heredocs collapse `\\` to `\`** here (a PHP regex or a JSON namespace written that way is silently wrong). Write PHP and JSON with the Write tool; a python script that edits needs the file written with Write first.
- **Never `git stash`** in this worktree: it hid every uncommitted change at once (recovered with `stash pop`).
- Whole-repo `composer lint` took about ten minutes; `vendor/bin/pint <paths>` on the touched paths is the inner loop. Cold PHPStan is about twelve minutes. Run both as `run_in_background` with output to a file and wait with an `until` loop.
- Editing files while a pest run is going made one unrelated slow test fail once (it passed on the rerun): stage drafts in the scratchpad.
- `Str::ulid()` is upper case in this Laravel; an id in a test must be a real ULID (first character 0 to 7, no I, L, O, U), or `Input::id` refuses it.
- Access's permission sync keeps the `owner` role holding every declared key, so "seeded into no role" means no role other than owner.
- A trace shows each frame's arguments unless `zend.exception_ignore_args` is on (php.ini-production sets it): a refusal thrown below `Money::positive('<submitted value>')` shows the caller's own value in `getTraceAsString()`. The sentinel sweep runs under the production setting and a control shows why.
- `AuditTrail::record` throws for an undeclared action with the text "is not declared for module", not a typed exception.
- Without a `.env`, host tests print a `.env` read warning and still run: results show as "warnings", not failures.
