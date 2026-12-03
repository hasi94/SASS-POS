---
name: project-t049-statements-read-side
description: T-049 trial balance, general ledger, profit and loss, balance sheet - what shipped, the stan and shell traps met, and how the final run went wrong once
metadata:
  type: project
---

Four read slices in Finance plus pure assembly in `packages/finance/src/Statements/` and one journal read class `Journal/StatementReads.php`. Shared fixture `packages/finance/tests/Support/statement-fixture.php` (`stmSampleLedger`, `stmPost`, `stmStatements`, `stmYearClose`).

- **Pest and PHPStan.** `->and()` fails stan when its argument is `mixed` (cast it); code-keyed maps must be `array<array-key, X>` because numeric-string keys become ints; give every `@param`; a by-reference flag read inside a closure is "always true" (use a recorder object). A warm stan run is about 13 s, a cold one 5 minutes and it shows errors the warm cache hid, so clear `storage/framework/cache/phpstan` for the last run.
- **Bash tool.** A heredoc with an apostrophe or a `=>` list fails or, worse, becomes redirections (it wrote empty files named after array keys into `src/Journal`). Use Write or Edit, then `git status`.
- **Never run two pest processes at once.** A run left behind after a stall shared the fixture folder and made unrelated existing tests fail. List php processes before a long run and kill your own stale one.
- **Facts the plan did not state.** A reversal entry's `source_id` is the original entry's id; its lines keep their line numbers. The spec's "debits = credits = 21000/22000" are trial balance column totals, not the sum of line debits. Every test shows a PHP warning without a `.env`; read the `Tests:` line for `failed`.
- The finance folder plus the host files took 3135 s on a loaded machine; plan for it.
