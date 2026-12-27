# Plan: T-050 HR payroll: salary assignments, overrides, the salary reads and the calculation operation (half B of FP-280)

**Revision 2.** Spec: `docs/specs/T-050-salary-assignments.md` (rulings R-1 to R-9), which governs T-050 and refines `docs/specs/T-048-salary-structures.md` revision 2, the **T-050 column** of its delivery map, nothing else. Decisions: `docs/decisions/T-048-salary-structures.md` D-1 to D-51 (closed) and `docs/decisions/T-050-salary-assignments.md` D-52 to D-62. Predecessor: `docs/plans/T-048-salary-structures.md` (half B outlined there as chunks I to M; Rulings 9 and 11 settled the salary half in outline). Branch `ai/T-050-salary-assignments`, worktree `.claude/worktrees/salary-b`, from main `9153da8`. Gate directory `modules/host`.

Every fact below was read in this worktree at `9153da8` with read-only commands (`git log`, `grep`, `sed`, `ls`). Nothing was run. **ENGINE_HOLD is on**: nothing connects to a real MySQL or MariaDB engine; every claim about locks, engine collation, engine decimals or engine plans is **NOT VERIFIED** and its test is written and held.

**Revision 2 note (answers the analyst's rulings; revision 0 was the first plan, there was no published revision 1).**
- **R-1 / D-52 (changes the build):** the override's in-transaction order is now replay re-check, `employee_not_found`, `component_not_found`, `value_mismatch` (wrong field for the component's method), `component_inactive`, `backdated_before_latest`, `day_locked`, `no_change`. Changed: Ruling 7 step 4, the K2 adjacent pairs and observable rows, new mutation N29, the BA-1 note.
- **R-4 / D-55:** Payroll's own calculation statements are **four with a structure, three without** (existence through the access contract, assignment in force, lines only when a structure is named, overrides in force); that count is pinned, the total including the settings contract's statements is recorded only (expected six and five). The revision 0 sentence "three or two" counted only the statements that touch a payroll table; Ruling 9 and step L3 now count as the analyst does. New mutation N30.
- **R-9 / D-62 (changes the build):** the rulings live in the T-050 spec and decisions files, not in the T-048 files; question 1 and every citation updated.
- **R-2, R-3, R-5 to R-8 / D-53, D-54, D-56 to D-61:** confirm revision 0; details made explicit where the analyst stated more (null `salary_structure_code`, an unknown or deleted `component_id` filter gives an empty page, only a unique-key violation triggers the outer retry). New mutations N31 to N33 and the AC-2 ruling-to-mutation map (section 2).
- **Spec AC-2 and AC-3 of the T-050 spec** are now in the working rules (each ruling has a mutation control whose test names the T-048 AC it refines; existing T-048 tests only gain rows of exact lists, `qa` reports each edit).

Shorthand (Git Bash, from `modules/host`): `PHP` = `/e/xampp/php/php.exe`; `PEST` = `PHP vendor/bin/pest`; `COMPOSER` = `PHP /c/ProgramData/ComposerSetup/bin/composer.phar`; `P` = `../../packages/payroll/tests`; `S` = `packages/payroll/src`.

---

## Approach summary

1. Six new slices in the existing `packages/payroll` package, nothing in T-048's sixteen slices edited: two writes (`AssignSalary`, `SetSalaryOverride`) and four reads (`ListSalaryAssignments`, `ListSalaryOverrides`, `GetSalaryInForce`, `CalculateSalary`).
2. **No migration.** The two append-only tables, their unique keys and the census indexes exist since T-048 (versions 126 and 127); every query below is served by a key that already exists (section 0.2, facts 6 and 7).
3. The writes follow the T-048 handler shape exactly: key first, pure checks in the spec's order, replay look-up outside the transaction, then inside it the locks (employee rows exclusive and ascending through access's published `EmployeeStandings::lockStandingOf`, then the structure or component row shared), the replay re-check as the first plain read, the state checks, the pay-lock seam, `no_change`, one insert, one audit row. A collision on the revision key is answered by one retry of the whole transaction.
4. The pay-lock seam is an interface inside Payroll (`Salaries\PayLock`) with a default that answers no, bound by the provider; FP-281 rebinds it.
5. `CalculateSalary` is a plain-read query: employee existence (contract), assignment in force, structure lines with components, overrides in force with components (one statement each), one call of the settings contract, then T-048's pure core unchanged. Its own statement count is fixed whatever the history: four with a structure, three without (R-4, D-55).
6. Salary values stay out of every exit through new `*Audit` builders, the existing refusal-context fence, the existing sanitized write failure and new sentinel, query-log and source-rule coverage.

## Alternatives rejected

- **A pure `InForce` picker in `src` (T-048 Ruling 11):** production never uses it (the SQL resolves the row in force), and AC-57 requires the reference to be computed "not by calling the code under test"; the picker lives in test support only.
- **Re-read and retry inside the transaction on a revision collision (T-048 Ruling 11 wording):** under repeatable read a plain re-read in the same transaction cannot see the winner's row; the whole transaction is retried once instead (Ruling 6).
- **Judging the subject employee from the locked read's answer (HR's `EmployeeLocks` returns it):** T-048 Ruling 9 says locks judge nothing; a plain `standingOf` after the locks keeps one rule across the package (one extra statement).
- **The pay lock in `packages/contracts`:** no other module implements or calls it (D-32); moving it later is cheap.
- **Editing T-048's refusal sweep and query-log test to cover salary operations:** both stay green untouched; T-050 adds its own files, so fewer existing tests are edited (AC-8).
- **A separate list statement shape without the employee existence check:** `employee_not_found` must be answered for an unknown id; a page query alone cannot tell "no rows" from "no employee".

---

## 0. Findings

### 0.1 Preconditions

- **P-1: `modules/host/vendor` does not exist in this worktree** (Glob for `vendor/autoload.php` found nothing). Step I0 runs `cd modules/host && COMPOSER install`. No `.env` is assumed; the env-only failures of the whole suite are known (QA T-048 round 2 lists ten).
- **P-2: catalogue top is 127**, `modules/host/.env.example:73` is `APP_REQUIRED_SCHEMA_VERSION=127`. T-050 adds no migration, so no catalogue pin moves.
- **P-3: merge.** `git checkout` and `git merge` are denied to agents here; the lead raises the merge with the user at task start, not at the end.
- **P-4: T-048's documentation step (its plan step H3) was not done**: `docs/database.md` 6.13 still shows only the documented design (no as-built block) and `docs/architecture.md` line 78 has no "built" note. Step M7 writes one as-built block for both halves.

### 0.2 Facts verified in the code at `9153da8`

| # | Fact | Evidence | Effect on this plan |
|---|---|---|---|
| 1 | The handler shape: `Authorize::require` first (null or non-ULID actor refused with no statement, empty context), pure input class, replay look-up `byIdUnlocked` outside, `transaction(fn, PayrollLimits::TRANSACTION_ATTEMPTS)`, replay re-check as the first plain read, `UniqueConstraintViolationException` backstop outside | `S/Features/CreatePayComponent/CreatePayComponentHandler.php`, `S/Support/Authorize.php` | Copied for the two writes |
| 2 | Lock calls judge nothing; deciding reads are `*Unlocked` plain reads after the last lock; `ReplaceStructureLines` locks the structure X then components S ascending (`PayComponentRows::lockSharedAscending`) | `S/Features/ReplaceStructureLines/ReplaceStructureLinesHandler.php`, `S/Components/PayComponentRows.php:54` | Override takes the component S through the same method; assignment takes the structure S through `SalaryStructureRows::byIdShared` (`:42`) |
| 3 | `EmployeeStandings` (contract) offers `lockStandingOf` (X by primary key, no soft-delete filter, soft-deleted answered `Unknown`, throws outside a transaction), `standingOf` (plain, soft-deleted is `Unknown`), `existsIncludingDeleted` (plain) | `packages/contracts/src/Access/EmployeeStandings.php`, `packages/access/src/Support/DatabaseEmployeeStandings.php` | The employee lock, the write-side existence check and the read-side existence check, with **no contract change** |
| 4 | HR's `EmployeeLocks::lock(subject, others)` sorts ids `SORT_STRING`, locks each, is HR-internal | `packages/hr/src/Attendance/Support/EmployeeLocks.php` | Payroll gets its own `Support/EmployeeRowLocks` (FP-433 per-package helper; deptrac forbids importing HR) |
| 5 | `EffectiveSettings::valuesAt(keys, branch, terminal)` omits an unregistered key; HR's `LeavePolicyReader` falls back to the declared default and fails closed with a `LogicException` naming the key only; `PayrollSettings::accepts` and `DEFAULT_ROUNDING_PLACES = 2` exist | `packages/contracts/src/Organization/EffectiveSettings.php`, `packages/hr/src/Leave/Settings/LeavePolicyReader.php`, `S/Settings/PayrollSettings.php` | `Settings/RoundingPlacesReader`, the same shape, company scope (`null, null`) |
| 6 | `employee_salary_assignments`: unique `esa_employee_date_revision_unique (employee_id, effective_from, revision)`, index `(employee_id, effective_from)`, index `salary_structure_id`, FKs to `employees` (2) and `salary_structures` | `modules/host/database/migrations-tenant/2026_12_03_004804_*` | Latest row, row in force and the page all read through the unique key: **no migration** |
| 7 | `employee_salary_components`: unique `esc_employee_component_date_revision_unique`, index `esc_employee_component_date_index`, index `component_id`, both value columns nullable (both null = cleared) | `..._004805_*` | Latest row of a key and the overrides in force read through the unique key: **no migration** |
| 8 | The pure core: `SalaryCalculator::calculate(CalculationInput)`; `CalculationLine` needs `amount` or `percent` as strings in the money / percent grammar; programming errors are `InvalidArgumentException`; overflow is `amount_too_large` in the AC-56.a order | `S/Calculation/*` | `SalaryInputs` formats stored values with `Money::stored` then `Money::format` / `Percent::format` before handing them over |
| 9 | `StructureLineRows::withComponentsUnlocked(structureId)` returns lines joined to their components (code, name, kind, calculation, taxable, active) in **one** statement, unordered | `S/Structures/StructureLineRows.php` | Reused unchanged by `CalculateSalary` (the core sorts) |
| 10 | `PayrollRefused::CONTEXT_KEYS` already holds `latest_effective_from`; the fence accepts a strict date | `S/Exceptions/PayrollRefused.php` | `backdated_before_latest` needs no fence change. **Limit (QA note, FP-585):** the fence checks top-level keys and value shapes only; it cannot tell a count from an integer figure. No salary refusal puts an integer in a context |
| 11 | `PayrollRefusal` holds all 33 codes; `PayrollPermissions` all four keys; `PayrollSettings` the one setting; `PayrollAuditActions::ALL` holds twelve actions and documents that T-050 adds two | `S/Exceptions/PayrollRefusal.php`, `S/Registry/*` | No vocabulary or key change; two actions appended |
| 12 | `Support/Cursor` and `Support/Page` are code-keyed (`after_code`, `after_id`; `Page` phpdoc fixes that shape) | `S/Support/Cursor.php`, `S/Support/Page.php` | Salary lists need their own cursor and page classes (Ruling 9) |
| 13 | `PayrollServiceProvider` declares keys, actions, the setting and **no binding** (docblock says so) | `S/PayrollServiceProvider.php` | `register()` gains the `PayLock` binding; docblock updated |
| 14 | Pinned tests that go red when six slices and two actions appear: `PayrollOperationsSweepTest` (enumerates `src/Features`, `POPS_MAP` of 16, `16 * 16` cells), `PayrollAuditSweepTest` (`PAUDIT_ACTIONS` of 12, `toBe(12)` three times, `PAUDIT_KEYS`), `QaPayrollSourceRulesTest` (`QA_PAY_WRITERS` of three; rule (b) reports **any** insert naming an append-only table; rule (i) has no branch for the salary writes or the reads) | files named | Section 8 lists each edit |
| 15 | Tests that stay green untouched: `PayrollRefusalSweepTest` (its `PREFUSE_SALARY_ONLY` list of seven codes is excluded from "raised" and asserted not raised by definition requests: still true), `PayrollQueryLogTest` (runs the sixteen definition operations only; its "append-only tables hold 0 rows" assertion runs on its own fixture), `QaAuditExactContentTest` (runs its own twelve writes), `PayrollRegistrySyncTest` (uniqueness of `ALL`), `PayrollProviderTest` (routes, commands, schedule only), `VerticalSliceLayoutTest` (each slice lands with its test) | files named | Section 8, "expected green" |
| 16 | Host source rule: payroll percent arithmetic is allowed only in `S/Calculation` (`QaPricingSourceRulesTest` `QA_PRICING_ARITHMETIC_HOMES`) | `modules/host/tests/Feature/QaPricingSourceRulesTest.php:453` | No `multipliedBy` of a percent outside `Calculation`; `SalaryInputs` only passes values through |
| 17 | `QaPayrollSourceRulesTest` rule (d) forbids a payroll file naming `employees`, `settings` or `settings_registry` as a quoted or whitespace-delimited token; rule (e) forbids `float`, `round(`, `floor(`, `number_format(` everywhere and `(int)` in `Calculation`, `Money`, `Percent`; rule (h) forbids an `*Audit` method parameter named `amount`, `percent`, `basicSalary`, `reason`, `description`; rule (j) requires a lock on every non-`*Unlocked` read in a `*Rows.php` | `modules/host/tests/Feature/QaPayrollSourceRulesTest.php` | Constraints on every new file (messages must not contain the bare words; all row reads are `*Unlocked`) |
| 18 | `PayrollWorld::capture` records statements and `BEGIN`s; `PayrollWorld::salaryReader()`, `salaryManager()`, `everything()` exist; `PayrollSeed::assignment()` and `override()` seed raw rows; the oracle `PayrollOracle::calculate(basic, places, lines)` never calls `Calculation` | `P/Support/*` | Reused; `PayrollOps` gains six operation helpers |
| 19 | Planned basenames are unused (`git ls-files`), except `AssignmentInput.php` (HR has one): every new class is therefore prefixed `Salary…` | `git ls-files` | Names below |
| 20 | Lessons from T-048 review and QA, built in: index and key names at most 64 characters (no new index here); a writer that touches a timestamp accepts none or one changed row (no writer here updates: both are insert-only); percent arithmetic only in `Calculation`; a whole-tree sweep forbids an old vocabulary (describe, never quote, in code, tests and documents); `amount_too_large` can never name `net` or `taxable_gross` (FP-585, untouched here); a structure read is two statements without a transaction (FP-585, untouched) | `docs/reviews/T-048-salary-structures.md`, `docs/qa/T-048-salary-structures.md` | Stated in the steps |

---

## 1. Rulings (the design)

### Ruling 1: placement and names

All new code is in `packages/payroll`; nothing outside it changes except tests (section 8) and documents (M7). Deptrac: Payroll source reaches `Flexipos\Contracts\Access\EmployeeStandings`, `Flexipos\Contracts\Organization\EffectiveSettings` and `Flexipos\Contracts\Audit\AuditTrail`, all published contracts already in its allowed layers; **no new exemption, no new edge**.

```
S/Support/EmployeeRowLocks.php
S/Settings/RoundingPlacesReader.php
S/Salaries/PayLock.php                  interface: isLocked(string $employeeId, string $date): bool
S/Salaries/NoPayLock.php                always false, issues no statement
S/Salaries/OverrideMode.php             enum amount | percent | clear
S/Salaries/SalaryAssignmentInput.php    parse(array $fields, string $actorId): SalaryAssignmentDraft
S/Salaries/SalaryAssignmentDraft.php
S/Salaries/SalaryOverrideInput.php      parse(array $fields, string $actorId): SalaryOverrideDraft
S/Salaries/SalaryOverrideDraft.php
S/Salaries/SalaryAssignmentRows.php     byIdUnlocked, latestUnlocked, inForceUnlocked, pageUnlocked
S/Salaries/SalaryOverrideRows.php       byIdUnlocked, latestOfKeyUnlocked, inForceWithComponentsUnlocked, pageUnlocked
S/Salaries/SalaryAssignmentWriter.php   insert(array $row): void   (no other method)
S/Salaries/SalaryOverrideWriter.php     insert(array $row): void   (no other method)
S/Salaries/SalaryAssignmentView.php, SalaryOverrideView.php
S/Salaries/SalaryAssignmentResult.php, SalaryOverrideResult.php   {view, replayed}
S/Salaries/SalaryAssignmentAudit.php, SalaryOverrideAudit.php
S/Salaries/SalaryInputs.php             pure: rows -> CalculationInput
S/Salaries/HistoryCursor.php, HistoryPage.php
S/Features/{AssignSalary,SetSalaryOverride,ListSalaryAssignments,ListSalaryOverrides,GetSalaryInForce,CalculateSalary}/<Slice>.php + <Slice>Handler.php
```

Commands (public readonly; ids and bodies `mixed`/`array` so the handler judges the shape, the T-048 convention):
- `AssignSalary(array $fields, ?string $actorId)`; `SetSalaryOverride(array $fields, ?string $actorId)`.
- `ListSalaryAssignments(array $filters, mixed $pageSize, mixed $cursor, ?string $actorId)`; filters `employee_id` (required), `from`, `to`.
- `ListSalaryOverrides(array $filters, mixed $pageSize, mixed $cursor, ?string $actorId)`; filters `employee_id` (required), `component_id`, `from`, `to`.
- `GetSalaryInForce(array $fields, ?string $actorId)`; fields `employee_id`, `date`.
- `CalculateSalary(array $fields, ?string $actorId)`; fields `employee_id`, `date`. Returns `Calculation\SalaryCalculation` (the AC-52 contract, unchanged).

Each handler's transaction body is a private method named `assign` (AssignSalary) or `setOverride` (SetSalaryOverride); source rule (i) reads those names (step M5).

### Ruling 2: the employee lock and the lock order (AC-79, AC-80, D-28; every effect NOT VERIFIED)

`Support/EmployeeRowLocks::lock(string $subjectId, array $others): void` takes the subject and the actor, removes repeats and nulls, sorts `SORT_STRING` (upper-case ULIDs: the engine's `ascii_bin` order) and calls `EmployeeStandings::lockStandingOf` on each. It returns nothing and the answers are not used (Ruling 9 of T-048: locks judge nothing); the subject is judged by a plain `standingOf` after the last lock.

Order classes, outermost first, for the whole package after T-050:

| Order | AssignSalary | SetSalaryOverride | T-048 definition writers (unchanged) | HR attendance and leave writers (unchanged) |
|---|---|---|---|---|
| L0, before the transaction | replay look-up | replay look-up | replay look-up (creates) | none |
| L1 | `employees` X: subject and actor, ascending | same | none | `employees` X, subject and others, ascending |
| L2 | `salary_structures` S, when one is named | `pay_components` S (the one component) | structure X or component X, or structure X then components S ascending | HR rows only |
| first plain read | replay re-check | replay re-check | replay re-check or the target | HR's |

Reasoning, stated and NOT VERIFIED:
1. **No cycle.** Every Payroll path takes employee rows, then a structure, then components; a definition writer never takes an employee row. HR never takes a Payroll row and Payroll never takes an HR row; both take employee rows first and ascending, so a payroll assignment and a leave decision on overlapping employees serialise on the lowest common employee row.
2. **Assignment against definition (AC-80).** Assignment S on the structure against a line replacement, deactivation or deletion X: serialised. If the definition commits first, the assignment's plain read sees `structure_inactive` or `structure_not_found` (a replacement changes nothing the assignment reads); if the assignment commits first, the replacement's and the deletion's census see one more row and refuse `in_use`.
3. **Override against definition.** Override S on the component against a component update or deletion X: serialised; the override that waited sees the new method (`value_mismatch`), the deactivation (`component_inactive`) or the deletion (`component_not_found`); the update or deletion that waited sees one more override row in its census (`field_immutable` / `in_use`).
4. **Snapshot.** The first plain read (the replay re-check) comes after the last lock, so under repeatable read the read view includes every transaction that committed while this one waited.
5. **No guard rests on a locking read over an empty range.** Locking an absent employee id is followed by `employee_not_found`; the revision guard is a plain read after the employee lock plus the unique key, with one retry (Ruling 6).
6. **Foreign keys.** The insert's own FK checks take shared locks on the employee, actor, structure and component rows this transaction already holds. Deadlock freedom is not claimed; a residual deadlock is rolled back and absorbed by `attempts: 2`.
7. **The pay lock (Ruling 4)** is asked after L1, so its future implementation reads plainly under the employee lock; FP-281's writer that locks a period must take the period's employee rows first, ascending (HR's `lockEach` shape). This is written into the `PayLock` docblock.

### Ruling 3: the settings reader (AC-6 T-050 half, AC-58.a, D-46)

`Settings/RoundingPlacesReader::read(): int`: one call `EffectiveSettings::valuesAt([PayrollSettings::ROUNDING_PLACES], null, null)` (company scope); an absent key or null takes `PayrollSettings::DEFAULT_ROUNDING_PLACES` (2); a stored value that is not an `int` or fails `PayrollSettings::accepts` is a `LogicException` naming the key only (fail closed: silently substituting 2 would move every figure). **Never cached** (two tenants share a worker, T-014 Ruling 15). Called by `CalculateSalary` once, after the assignment in force is found (a `no_salary_in_force` refusal makes no settings call).

### Ruling 4: the pay-lock seam (AC-32, AC-87, D-13)

`Salaries\PayLock` (interface, one method `isLocked(string $employeeId, string $date): bool`) and `Salaries\NoPayLock` (always false, no statement), bound in `PayrollServiceProvider::register()` as `$this->app->singleton(PayLock::class, NoPayLock::class)`. Called by both writes inside the transaction, after L1, after `backdated_before_latest` and before `no_change`, with the request's `effective_from`; true is `day_locked` naming `effective_from`, no context. FP-281 rebinds the singleton to its own class; neither handler is edited.

### Ruling 5: `AssignSalary` (AC-25 to AC-35, AC-72, AC-73, AC-79, AC-81, D-11, D-12, D-19, D-20, D-23, D-24)

1. `$actorId = $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_MANAGE)`.
2. `SalaryAssignmentInput::parse($fields, $actorId)`, pure, in the AC-27 order: unknown keys (allowed `assignment_id`, `employee_id`, `effective_from`, `salary_structure_id`, `basic_salary`, `pay_frequency`, `reason`; every offender named, `Fields::only`); `assignment_id` (`Input::id`); `employee_id` (`Input::id`); `effective_from` (`Input::date`, absent included); `salary_structure_id` (absent is `validation`; null accepted; else `Input::id`); `basic_salary` (`Money::positive`: `invalid_amount`, then `amount_not_positive`); `pay_frequency` (`Input::enum(PayFrequency)`, absent or null `validation`); `reason` (`Input::text(…, PayrollLimits::REASON, false, 'reason')`, blank to null); then `self_change_not_allowed` naming `employee_id` when the upper-cased employee equals the actor. No statement before step 3.
3. Replay look-up outside: `SalaryAssignmentRows::byIdUnlocked($draft->assignmentId)`; found: `answer()`.
4. `transaction(fn () => $this->assign($draft, $actorId), PayrollLimits::TRANSACTION_ATTEMPTS)`, wrapped by the retry of Ruling 6. Inside `assign`:
   - L1 `EmployeeRowLocks::lock($draft->employeeId, [$actorId])`; L2 `SalaryStructureRows::byIdShared($draft->structureId)` when not null.
   - `byIdUnlocked` again: found, `answer()` (the first plain read).
   - `EmployeeStandings::standingOf($draft->employeeId)` is `Unknown`: `employee_not_found` naming `employee_id` (any live status accepted; no HR profile needed).
   - Structure (when named): `SalaryStructureRows::byIdUnlocked`: null or soft-deleted `structure_not_found`, inactive `structure_inactive`, both naming `salary_structure_id`.
   - `SalaryAssignmentRows::latestUnlocked($employeeId)`: the employee's row with the greatest `effective_from`, then the greatest `revision` (one statement, `ORDER BY effective_from DESC, revision DESC LIMIT 1`). With L its date: E < L is `backdated_before_latest` naming `effective_from`, context `{latest_effective_from: L}`; revision is 1 when there is no row or E > L, and the latest row's revision + 1 when E = L.
   - `PayLock::isLocked($employeeId, E)`: `day_locked`.
   - `no_change` naming `effective_from` when a latest row exists and its structure id (null-safe), basic salary (`Money::stored(...)->compareTo(draft) === 0`) and pay frequency equal the request's; `reason` is not compared. **Why the latest row is the row in force at E:** E is never before L once the backdating check has passed, so the row with the greatest date and revision is the one in force at E. This saves the separate in-force read the T-048 outline listed.
   - `SalaryAssignmentWriter::insert` with `id`, `employee_id`, `effective_from`, `revision`, `salary_structure_id`, `basic_salary` (`Money::format`), `pay_frequency`, `reason`, `created_by` = actor, `created_at` = `RunnerClock::timestamp()`.
   - Audit `salary_assigned`, subject `salary_assignment` / the id, `before` null, `after` = `SalaryAssignmentAudit::assigned(assignmentId, employeeId, effectiveFrom, revision, ?structureId, payFrequency)`.
   - Result `SalaryAssignmentResult(view, replayed: false)`; the view is built from the values in hand (the structure code from the plain structure read, `superseded` false: a new row is the greatest revision at its date by construction).
5. `answer(stored, draft)`: replay when employee, date, structure id (null-safe), basic numerically at four places, frequency and the trimmed reason (null-safe) are all equal: the stored row in its present state (the `byIdUnlocked` select carries the structure code and `superseded`, Ruling 8), `replayed = true`, no statement after it; otherwise `idempotency_conflict` naming `assignment_id`, no context.

Statements, success path with a structure (measured by the test, recorded, and asserted equal for 1 and 200 prior rows): replay look-up, `BEGIN`, two employee locks, structure lock, replay re-check, standing, structure read, latest row, insert, audit write(s), `COMMIT`.

### Ruling 6: the unique-key backstop and the one retry (AC-72, AC-79, AC-80; T-050 R-7, D-60)

Both writes wrap the transaction call:

```
for attempt in 1..2:
    try: return transaction(...)
    catch UniqueConstraintViolationException as v:
        winner = rows->byIdUnlocked(id)      // the primary key collided: a same-id request won
        if winner: return answer(winner, draft)
        if attempt == 2: throw v             // a second collision is the database failure it is
```

The violation is already sanitized (`PayrollWriteFailed::from` returns a `UniqueConstraintViolationException` with no statement and no bindings). A revision collision cannot happen while every writer of the timeline holds the employee row (Ruling 2); the retry exists for the case the lock does not hold (NOT VERIFIED), and a fresh transaction is the only way to see the winner under repeatable read. Proved on the stand-in by a rows subclass whose `latestUnlocked` / `latestOfKeyUnlocked` answers "no row" for its first N calls while a row exists (N = 1 succeeds on the retry with the right revision; N = 2 rethrows a `UniqueConstraintViolationException` with `getBindings() === []`).

**Only a unique-key violation triggers this outer retry (D-60).** Any other failure leaves the loop at once: the catch names `UniqueConstraintViolationException` only, never `QueryException`. The deadlock and lock-wait retry inside `transaction(fn, PayrollLimits::TRANSACTION_ATTEMPTS)` is Laravel's concurrency retry, the convention every T-048 writer already uses (Ruling 2 item 6); it is a separate mechanism, not this ruling's retry. Proved by a writer subclass that throws an ordinary sanitized write failure once: the handler surfaces it after exactly one insert attempt (call counter 1), nothing written (mutation N33).

### Ruling 7: `SetSalaryOverride` (AC-37 to AC-42, AC-72, AC-73, D-6, D-14, D-16, D-39; T-050 R-1, R-2, D-52, D-53)

1. Key `payroll.salaries.manage`.
2. `SalaryOverrideInput::parse($fields, $actorId)`, pure, the AC-40 order: unknown keys (allowed `override_id`, `employee_id`, `component_id`, `effective_from`, `amount`, `percent`, `clear`, `reason`); `override_id`; `employee_id`; `component_id`; `effective_from`; the value fields, **shape first, then the mismatch rules**: a present `amount` must pass `Money::parse` (zero allowed: a waiver), a present `percent` must pass `Percent::parse` (0 to 100 inclusive, zero allowed); a present `clear` that is not the boolean `true` is `value_mismatch` naming `clear`; then exactly one of the three must be present, else `value_mismatch` naming `amount` when none is present and, when more than one is, the later one in the order `amount`, `percent`, `clear` (the `duplicate_component` "name the second" convention; R-2, D-53). A key present with the value null counts as present (and fails its shape: `invalid_amount`, `invalid_percent`, or `value_mismatch` naming `clear`). Then `reason`; then `self_change_not_allowed`. Result: `SalaryOverrideDraft` with `OverrideMode` and a `?BigDecimal` value.
3. Replay look-up outside (`SalaryOverrideRows::byIdUnlocked`).
4. Transaction method `setOverride`: L1 `EmployeeRowLocks::lock(employee, [actor])`; L2 `PayComponentRows::lockSharedAscending([$componentId])`; then plain reads: replay re-check; `standingOf` (`employee_not_found`); `PayComponentRows::byIdUnlocked` null or soft-deleted is `component_not_found` naming `component_id`; **then the wrong field for the component's method** is `value_mismatch` naming the supplied field (`amount` for a percentage component, `percent` for a fixed one; `clear` fits every method); **then** inactive with mode `amount` or `percent` is `component_inactive` naming `component_id` (a `clear` passes, D-16, AC-39). This is R-1 / D-52: not found, wrong field, inactive, the relative order AC-22.a gives structure lines. Observable: an `amount` for an inactive percentage component is `value_mismatch` naming `amount`; the same request corrected to `percent` is `component_inactive`. Then `latestOfKeyUnlocked(employee, component)` gives L and the in-force row for this key (same argument as Ruling 5); E < L `backdated_before_latest` with `latest_effective_from`; revision as Ruling 5; `PayLock` `day_locked`; `no_change` naming `effective_from` when: the request is `clear` and there is no latest row or the latest is a clear; or the latest row has the same mode and a numerically equal value. An equal value with no override in force is accepted (it pins the value, AC-42). Insert (`amount` = `Money::format` or null, `percent` = `Percent::format` or null, both null for `clear`); audit `salary_override_set`, subject `salary_override`, `after` = `SalaryOverrideAudit::set(overrideId, employeeId, componentId, effectiveFrom, revision, mode)`.
5. Replay compares employee, component, date, mode, the value numerically (null for clear) and the trimmed reason; conflict is `idempotency_conflict` naming `override_id`. Backstop and retry: Ruling 6.

The override never consults the assignment timeline or the structure (AC-41: independent timelines, an override may precede the first assignment).

### Ruling 8: rows and writers (AC-4, AC-35, AC-59, AC-69)

All reads are `*Unlocked` plain reads (source rule (j) needs no lock on them); no money column appears in a `where`, `orderBy` or aggregate (rule (e2)); all money comparison is PHP `BigDecimal`.

- `SalaryAssignmentRows`
  - one shared select: the assignment columns, `salary_structures.code as salary_structure_code` (left join), and `superseded` as `EXISTS (a row of the same employee and date with a greater revision)`.
  - `byIdUnlocked(id)`: that select by primary key.
  - `latestUnlocked(employeeId)`: `WHERE employee_id = ? ORDER BY effective_from DESC, revision DESC LIMIT 1` (the unique key).
  - `inForceUnlocked(employeeId, date)`: the same with `AND effective_from <= ?`; returns the shared select.
  - `pageUnlocked(employeeId, ?from, ?to, size, ?cursor)`: the shared select, window inclusive on `effective_from`, `ORDER BY effective_from DESC, revision DESC`, keyset `(effective_from < d) OR (effective_from = d AND revision < r)`, limit size + 1; one statement.
- `SalaryOverrideRows`
  - one shared select: the override columns, `pay_components.code as component_code` (join), `superseded` by `EXISTS` on the same employee, component and date with a greater revision; mode derived in PHP from which value column is null.
  - `byIdUnlocked(id)`, `latestOfKeyUnlocked(employeeId, componentId)` (`ORDER BY effective_from DESC, revision DESC LIMIT 1`).
  - `inForceWithComponentsUnlocked(employeeId, date)`: one statement, the overrides joined to `pay_components` (code, name, kind, calculation, is_taxable) `WHERE o.employee_id = ? AND o.effective_from <= ? AND NOT EXISTS (a row n of the same employee and component with n.effective_from <= ? AND (n.effective_from > o.effective_from OR (n.effective_from = o.effective_from AND n.revision > o.revision)))`. Cleared rows are returned (the caller needs them to restore the structure's value).
  - `pageUnlocked(employeeId, ?componentId, ?from, ?to, size, ?cursor)`: ordered by `pay_components.code ASC, effective_from DESC, revision DESC`; keyset on the three (unique per employee: one code per component, one revision per date); one statement.
- `SalaryAssignmentWriter::insert(row)` and `SalaryOverrideWriter::insert(row)`: one statement each inside `try { … } catch (QueryException $e) { throw PayrollWriteFailed::from($e, '<table>', 'insert'); }`; **no other public method**; not final (tests subclass them). The override writer builds its row in one private method `row()` that sets `amount` only for mode amount and `percent` only for mode percent (the line writer's rule, so rule (k)'s shape check can be extended to it).
- `SalaryAssignmentView` keys exactly: `assignment_id, employee_id, effective_from, revision, salary_structure_id, salary_structure_code, basic_salary, pay_frequency, reason, superseded, created_by, created_at`. `SalaryOverrideView` keys exactly: `override_id, employee_id, component_id, component_code, effective_from, revision, mode, value, superseded, reason, created_by, created_at`. Money and percent as four-decimal strings (`Money::stored` then `format`), `value` null for a clear, `revision` an int, `superseded` a bool, `salary_structure_id` and `salary_structure_code` both null when no structure, `reason` null when blank, `effective_from` a `Y-m-d` string, `created_at` as the T-048 views carry it; no clock-dependent field (R-6, D-57).

### Ruling 9: the four reads (AC-36, AC-43, AC-53, AC-60, AC-77, AC-82, D-31; T-050 R-4, R-5, R-6, D-55 to D-59)

Every read: `payroll.salaries.view` first; then pure checks; then `EmployeeStandings::existsIncludingDeleted` (`employee_not_found` naming `employee_id` when false; a soft-deleted employee's rows are returned, AC-82); then plain statements. No lock, no `BEGIN`, no audit row, no write.

- **`ListSalaryAssignments`**: unknown filter keys; `employee_id` (absent is `validation`); `from`, `to` (`Input::date`, each optional); `from` after `to` is `validation` naming `to`; `PageSize::of`; `HistoryCursor::assignments($cursor)` (null, or exactly `{after_effective_from: strict date, after_revision: int >= 1}`, else `cursor_invalid`); existence; one page statement. Returns `HistoryPage` (`items`, `next_cursor` of the same shape or null). Page size 1 to 200, default 50 (`PayrollLimits::PAGE_DEFAULT`, `PAGE_MAX`). Two statements in all, fixed for any page size and history length, no per-row follow-up (R-5, D-56).
- **`ListSalaryOverrides`**: as above plus optional `component_id` (`Input::id`; a well-formed id of no component, or of a soft-deleted one, gives an empty page, not a refusal: no component read is made, D-59); cursor `{after_code, after_effective_from, after_revision}`, `after_code` upper case (byte order of the upper-case code, D-58).
- **`GetSalaryInForce`**: unknown keys (`employee_id`, `date`); `employee_id`; `date`; existence; `inForceUnlocked` null is `no_salary_in_force` naming `date`; returns `SalaryAssignmentView` (`superseded` false by definition).
- **`CalculateSalary`**: the AC-53 order: key, unknown keys, `employee_id`, `date`, existence, `inForceUnlocked` (`no_salary_in_force` naming `date`); then `StructureLineRows::withComponentsUnlocked(structureId)` when the assignment names a structure; `SalaryOverrideRows::inForceWithComponentsUnlocked(employee, date)`; `RoundingPlacesReader::read()`; `SalaryInputs::build(...)`; `SalaryCalculator::calculate(...)`. An `amount_too_large` from the core propagates as the refusal it is. Statements: existence 1 (issued through the access contract `EmployeeStandings::existsIncludingDeleted`), assignment 1, lines 1 (0 without a structure), overrides 1, settings call (the contract's own, two at `9153da8`). **Payroll's own statements are four with a structure and three without** (existence, assignment in force, lines only when a structure is named, overrides in force), fixed for any history and any line count, and **pinned** (R-4, D-55). The settings contract's statements are its own: the total including them is measured, asserted equal across histories within each case, and **recorded, not pinned** (expected six with a structure, five without). A `no_salary_in_force` refusal issues no lines, overrides or settings statement (two statements: existence, assignment).

`SalaryInputs::build(assignment, structureLines, overridesInForce, places, date): CalculationInput` (pure, no I/O):
1. A map by component id of the structure's lines, source `structure`, value from the line.
2. For each override in force: mode `amount` or `percent` replaces the value of a mapped component (source `override`) or adds the component (source `employee`); mode `clear` changes nothing (the structure's value stays, or the component stays absent).
3. Kind, calculation and taxable flag always from the component row; inactive components are used like active ones (AC-45 (5)); names as stored now (AC-45 (6)).
4. Stored values pass through `Money::stored` and are formatted with four decimals for the core's grammar; nothing multiplies here (fact 16).

### Ruling 10: audit and the sensitive-data fences (AC-66, AC-67, AC-68, AC-69, D-21, D-22, D-30)

- `PayrollAuditActions::ALL` gains `AssignSalaryHandler::ACTION` (`salary_assigned`) and `SetSalaryOverrideHandler::ACTION` (`salary_override_set`): fourteen.
- `SalaryAssignmentAudit::assigned` returns exactly `{assignment_id, employee_id, effective_from, revision, salary_structure_id, pay_frequency}`; `SalaryOverrideAudit::set` returns exactly `{override_id, employee_id, component_id, effective_from, revision, mode}`. No parameter is a figure, reason or description (rule (h)). `before` is null.
- Refusals: fixed messages, contexts only `latest_effective_from` (a date). Nothing logs (rule (g)). Write failures sanitized (`PayrollWriteFailed`). Views carry the reason and figures only to the holder of the view key, or to the writer as the result of its own write (AC-65).

---

## Files to change / create

### `packages/payroll/src` (new unless stated)

| Path | What | Step |
|---|---|---|
| `Support/EmployeeRowLocks.php` | Ruling 2 | I1 |
| `Salaries/PayLock.php`, `Salaries/NoPayLock.php` | Ruling 4 | I1 |
| `PayrollServiceProvider.php` (edit) | `register()` binds `PayLock`; docblock now says one binding | I1 |
| `Settings/RoundingPlacesReader.php` | Ruling 3 | I2 |
| `Salaries/OverrideMode.php`, `SalaryAssignmentInput.php`, `SalaryAssignmentDraft.php`, `SalaryOverrideInput.php`, `SalaryOverrideDraft.php`, `HistoryCursor.php`, `HistoryPage.php` | Rulings 5, 7, 9 | I3 |
| `Salaries/SalaryInputs.php` | Ruling 9 | I4 |
| `Salaries/SalaryAssignmentRows.php`, `SalaryOverrideRows.php`, `SalaryAssignmentWriter.php`, `SalaryOverrideWriter.php`, `SalaryAssignmentView.php`, `SalaryOverrideView.php`, `SalaryAssignmentResult.php`, `SalaryOverrideResult.php`, `SalaryAssignmentAudit.php`, `SalaryOverrideAudit.php` | Rulings 8, 10 | J1 |
| `Features/AssignSalary/*` | Ruling 5, 6 | K1 |
| `Features/SetSalaryOverride/*` | Ruling 7, 6 | K2 |
| `Registry/PayrollAuditActions.php` (edit) | + two actions, docblock "fourteen" | K1, K2 |
| `Features/ListSalaryAssignments/*`, `Features/GetSalaryInForce/*`, `Features/ListSalaryOverrides/*`, `Features/CalculateSalary/*` | Ruling 9 | L1 to L3 |

### `packages/payroll/tests` (new unless stated)

- Pure: `Support/EmployeeRowLocksTest.php`, `Salaries/PayLockTest.php`, `Settings/RoundingPlacesReaderTest.php`, `Salaries/SalaryAssignmentInputTest.php`, `Salaries/SalaryOverrideInputTest.php`, `Salaries/HistoryCursorTest.php`, `Salaries/SalaryInputsTest.php`.
- Stand-in: `Rows/SalaryRowsTest.php`, `Rows/SalaryWriteFailureTest.php`, one `Features/<Slice>/<Slice>Test.php` per slice (six), `Features/SalaryScenarioTest.php`, `Features/CalculateSalaryStatementCountTest.php`, `Features/SalaryTimelineSweepTest.php`, `Features/SalaryReproducibilitySweepTest.php`, `Features/SoftDeletedEmployeeTest.php`, `Features/SalaryRefusalSweepTest.php`, `Features/SalarySentinelTest.php`, `Features/SalaryQueryLogTest.php`, `Features/SalaryTenancyTest.php`.
- Support: `Support/PayrollOps.php` (edit: `assignmentBody`, `overrideBody`, `assignSalary`, `setOverride`, `listAssignments`, `listOverrides`, `getInForce`, `calculate`); `Support/SalaryReference.php` (new: the independent reference of AC-35 and AC-57: its own in-force picker over raw rows, its own clear and replace rules, then `PayrollOracle`; imports nothing from `Flexipos\Payroll\Salaries`, `Calculation` or `Features`).
- Edited (section 8): `Features/PayrollOperationsSweepTest.php`, `Features/PayrollAuditSweepTest.php`.

### `modules/host` (edited)

- `tests/Feature/QaPayrollSourceRulesTest.php` (section 8 rows 3 to 6), `tests/Engine/PayrollEngineTest.php` (held cases appended, section 7).

### Documents (step M7, `architect`)

- `docs/database.md` 6.13: one as-built block for both halves (P-4). `docs/architecture.md` line 78 Payroll row: "built: definitions, salaries and the calculation (T-048, T-050)". This plan: a "Built as" section.

## Data / API changes

- **Schema: none. No migration** (facts 6, 7). The catalogue, `APP_REQUIRED_SCHEMA_VERSION` (127) and every schema pin stay as they are.
- **Contracts:** none added or changed (`EmployeeStandings`, `EffectiveSettings`, `AuditTrail` used as published).
- **Permissions, refusals, the setting:** unchanged (declared in T-048). **Audit actions:** + `salary_assigned`, `salary_override_set` (fourteen).
- **Container:** one binding, `PayLock` to `NoPayLock`.
- **HTTP, console, jobs, events, outbox, notifications, files, cache:** none (AC-90). **Dependencies:** none new.

---

## Implementation steps

Working rules (the T-048 rules): red first by fixture or by omission, never by stubbing a guard open; each mutation (N-n) is run once, reverted byte for byte, and recorded with its red-then-green counts in `dev`'s hand-back; inside a chunk `dev` runs only the targeted files plus `COMPOSER lint`, `COMPOSER stan`, `COMPOSER deptrac`; the lead schedules the one full `composer check` (M8). **Anything red that section 8 does not predict: stop and report to `architect`.** Every refusal test asserts the code, the field and the context and that the five tables and `audit_logs` are row-for-row unchanged (`PayrollWorld::snapshot`, AC-75); every success test compares the stored row and the audit row whole. No negated multi-needle `toContain` (`QaAssertionShapeGuardTest`): one needle per negated assertion. Test values stay within 15 significant digits on the stand-in (T-048 Ruling 4; `PayrollStandInRoundTripTest` shows the limit). No message in a new source file contains the bare words that rule (d) reads as table names (fact 17). **T-050 spec AC-2:** every test row that is the red half of a ruling's mutation control (section 2, ruling map) has a title naming the ruling and the T-048 AC it refines (for example "R-1 (AC-40): …"). **T-050 spec AC-3:** an existing T-048 test is edited only as section 8 lists; `qa` reports each edit separately.

Targeted command: `PHP artisan config:clear && PEST <paths>`.

### Chunk I: seams and pure pieces (ends green; about 3 h)

- [x] **Step I0: baseline (read only, plus P-1).** `git log -1` is `9153da8` or a descendant with no change under `packages/payroll` or `modules/host/database`. `COMPOSER install`. Re-check every basename of "Files" with `git ls-files` (fact 19). Run once and record green: `$P` (whole package), `tests/Feature/QaPayrollSourceRulesTest.php`, `tests/Feature/QaPricingSourceRulesTest.php`, `tests/Feature/VerticalSliceLayoutTest.php`, `tests/Feature/QaAssertionShapeGuardTest.php`. Re-grep `POPS_MAP`, `PAUDIT_ACTIONS`, `QA_PAY_WRITERS`, `toBe(12)`, `16 * 16` across `packages/*/tests` and `modules/host/tests`; any pin not in section 8 is added to it (via `architect`) before I1.
- [x] **Step I1: the employee lock and the pay-lock seam.** *(AC-32 seam half, AC-87, AC-79 construction half.)* `EmployeeRowLocks`, `PayLock`, `NoPayLock`, the provider binding. Tests written red first:
  - `$P/Support/EmployeeRowLocksTest.php` (a recording `EmployeeStandings` double): subject below and above the actor both lock in ascending order; a repeated id is locked once; a lower-case pair is not expected (callers pass upper case) and the double records exactly what was passed; outside a transaction the real contract throws (`LogicException`), proving the helper does not open one.
  - `$P/Salaries/PayLockTest.php`: `app(PayLock::class)` is a `NoPayLock`; it answers false for any id and date and issues no statement (`PayrollWorld::capture`); `app()->instance(PayLock::class, $locked)` replaces it (the fixture the K-steps use).
  - **N1:** lock in supplied order: the "subject above actor" row goes red. **N2:** drop the binding: the container row goes red.
- [x] **Step I2: `RoundingPlacesReader`.** *(AC-6 T-050 half, AC-58.a.)* `$P/Settings/RoundingPlacesReaderTest.php` with a counting `EffectiveSettings` double: absent key gives 2; null gives 2; `0` and `4` returned; `5`, `-1`, `"2"`, `2.5`, `true` each throw `LogicException` whose message names `payroll.rounding_places` and not the value; exactly one `valuesAt` call per `read()` with keys `['payroll.rounding_places']`, branch null, terminal null; two reads make two calls (no cache).
  - **N3:** cache the value in a property: the two-calls row goes red. **N4:** substitute 2 for an invalid stored value: the fail-closed rows go red.
- [x] **Step I3: inputs and the cursor.** *(AC-25, AC-26, AC-27 pure half, AC-28 self half, AC-38 pure half, AC-40 pure half, AC-36 and AC-43 paging shapes, AC-71.)* `OverrideMode`, the two inputs and drafts, `HistoryCursor`, `HistoryPage`. Pure datasets:
  - `$P/Salaries/SalaryAssignmentInputTest.php`: every AC-25 forbidden key (`effective_to`, `status`, `revision`, `components`, `allowances`, `deductions`, `currency`, `net`, `gross`, `id`, `created_by`, `created_at`) named together in one `unknown_field`; `salary_structure_id` absent `validation`, null accepted, malformed `validation`; `basic_salary` every conventions spelling `invalid_amount`, `0`, `0.0`, `0.0000` `amount_not_positive`, `"1000.5"` kept as a value equal to `1000.5000`; `pay_frequency` each of the five accepted, `Monthly`, `annual`, null, absent `validation`; `reason` 200 characters accepted, 201 refused, blank to null, control character refused; `effective_from` the conventions dates `invalid_date`; self-change with the actor in lower case and the employee in upper case (and the reverse) refused; **the AC-27 adjacent pairs of the pure part** (one request violating each adjacent pair from unknown keys to self-change; the first is reported).
  - `$P/Salaries/SalaryOverrideInputTest.php`: forbidden keys (`component_code`, `effective_to`, `value`, `revision`); amount `0` accepted (waiver), `invalid_amount` spellings; percent `0` and `100` accepted, `100.0001` `percent_out_of_range`, `1000` `invalid_percent`; `clear: true` accepted; `clear: "true"`, `1`, `false`, null `value_mismatch` naming `clear`; none of the three `value_mismatch` naming `amount`; amount with percent `value_mismatch` naming `percent`; amount with `clear: true` naming `clear`; `amount: "abc"` with `percent` `invalid_amount` (shape before mismatch); the AC-40 pure adjacent pairs.
  - `$P/Salaries/HistoryCursorTest.php`: null; exact shapes accepted; a missing key, an extra key, a non-date, a revision `0`, `"1"`, `1.0`, a lower-case code each `cursor_invalid`.
  - **N5:** compare self-change without upper-casing: the mixed-case row goes red. **N6:** judge the mismatch before the shapes: the `"abc"` row goes red.
- [x] **Step I4: `SalaryInputs`.** *(AC-45, AC-48 stored half on the builder, AC-54 resolution.)* `$P/Salaries/SalaryInputsTest.php`, pure: structure only (source `structure`); an amount override replaces a structure value (source `override`) and never adds to it; an override of a component the structure lacks is added (source `employee`); a clear keeps the structure value or leaves the component absent; a zero override gives a present line with value `0.0000`; kind, calculation and taxable flag come from the component row even when the override row is present; an inactive component is passed through; stand-in shapes (`int` 100000, `float` 1000.05, string `"77.7777"`) arrive as four-decimal strings; the resulting `CalculationInput` fed to the real core gives W1 and W4's per-date figures.
  - **N7:** add the override to the structure value: the replace row goes red. **N8:** treat a clear as zero: the clear row goes red. **N9:** skip inactive components: the inactive row goes red.
  - Targeted (each step): its test file; at I4 also lint, stan, deptrac. **Chunk I ends: commit `T-050: chunk I, seams and pure pieces`.**

### Chunk J: rows and writers (ends green; about 3 h)

- [x] **Step J1: rows, views, writers, audit builders.** *(AC-4 and AC-69 for the two append-only tables, AC-35 resolution, AC-36 and AC-43 order, AC-59 index use on the stand-in, AC-60.)* The ten classes of Ruling 8 and 10.
  - `$P/Rows/SalaryRowsTest.php` (raw `PayrollSeed` rows): `latestUnlocked` picks the greatest date then revision with a future row and a superseded row present; `inForceUnlocked` at the date itself, the day before, after a future row's date, with a correction at the same date (revision 2 wins); `superseded` true only for a lower revision at the same date; `latestOfKeyUnlocked` per key, independent of other components; `inForceWithComponentsUnlocked` returns one row per component (the newest revision at the newest date not after D), cleared rows included, components joined; pages: newest date first then newest revision, keyset exclusive at size 2 over five rows, the window inclusive at both ends, overrides ordered by component code first; each read **one statement**; `EXPLAIN QUERY PLAN` of the latest, in-force and page statements names the unique key and no full scan (stand-in only, the engine plan is held); views have exactly their key lists (`toBe` on `array_keys`), four-decimal strings, `value` null for a clear, `mode` derived; each writer inserts exactly the row given and has no public method but `insert` (reflection).
  - `$P/Rows/SalaryWriteFailureTest.php` (the `PayrollWriteFailureTest` trigger harness, own prefix `sfail`): both inserts fail with a sentinel basic salary `987654.3210`, amount `55555.5555`, percent `77.7777` and reason `sentinel-salary-reason`; none of them, the driver text or `insert into` appears in the message, string form, trace, `errorInfo` or a previous exception; a duplicate is a `UniqueConstraintViolationException` with `getBindings() === []`; a deadlock, a lock wait and a locked database stay recognisable as concurrency errors; an ordinary failure is not.
  - **N10:** drop `revision DESC` from `inForceUnlocked`: the correction row goes red. **N11:** use `<` for `effective_from <= ?`: the date-itself row goes red. **N12:** compute `superseded` without the date: the superseded row goes red. **N13:** drop the `NOT EXISTS` revision clause in the override in-force read: the correction row goes red. **N14:** chain the previous exception in a writer catch: the sentinel rows go red.
  - Targeted: both files; then lint, stan, deptrac. **Chunk J ends: commit `T-050: chunk J, rows and writers`.**

### Chunk K: the two writes (ends green; about 6 h)

- [x] **Step K1: `AssignSalary`.** *(AC-25 to AC-35, AC-72 to AC-75, AC-79 construction, AC-81, AC-83 write half.)* Slice; `ALL` + `salary_assigned`; section 8 rows 1 and 2 (the operations and audit sweeps), because the new slice and action turn them red (fact 14). `$P/Features/AssignSalary/AssignSalaryTest.php`:
  - the stored row and the audit row compared whole; the view keys and values; `replayed = false`; no other table changes (row hashes of the other four payroll tables and of `employees`).
  - AC-28: an active, a probationary, a suspended, a resigned and a terminated employee (status set through the access seed), and one with no HR profile, all accepted; a soft-deleted employee `employee_not_found` with nothing written; a well-formed id of no employee likewise; self-change refused before any employee read (statement log: no statement after the permission's); control: another holder of the key succeeds.
  - AC-29: the table of the spec written out (rows 2026-01-01 and 2026-07-01: 2026-10-01 is revision 1; 2026-07-01 is revision 2 and the July revision 1 row stays stored and becomes `superseded` in the list read of L1; 2026-04-01 and 2025-12-31 `backdated_before_latest` with `latest_effective_from` `2026-07-01`; another employee's first row at 2020-01-01 accepted); a future date accepted.
  - AC-30, AC-33: unknown and soft-deleted structure `structure_not_found`, inactive `structure_inactive`, null structure accepted, a structure with no lines accepted; controls: after reactivation the request succeeds; a replay of an assignment that named a now-inactive structure succeeds (AC-33).
  - AC-32: with the locked fixture bound, `day_locked` naming `effective_from`, nothing written, earlier rows unchanged; unbound, the same request succeeds; the check sits after `backdated_before_latest` (a backdated request under the locked fixture is `backdated_before_latest`) and before `no_change` (an identical request under the locked fixture is `day_locked`).
  - AC-34: same structure, `"1000.5"` against a stored `1000.5000` and the same frequency is `no_change` at the latest date and at a later date; a different reason is still `no_change`; changing any one of the three succeeds; the first assignment of an employee is never `no_change`.
  - AC-27 in-transaction adjacent pairs (replay before employee: a replay after the employee was soft-deleted answers the stored row; employee before structure; structure before backdating; backdating before pay lock; pay lock before `no_change`).
  - AC-72, AC-73: replay after the structure was deactivated and after it was renamed (present state, `replayed = true`, no `BEGIN`, no audit row); lower-case id; one-field conflicts for employee, date, structure, basic (`1000.5` against `1000.6`), frequency and reason; a basic spelled `1000.50` against `1000.5000` replays; ten sends leave one row and one audit row; without the key a malformed body is `not_permitted` with zero statements.
  - **Seams (Ruling 6):** an `SalaryAssignmentRows` subclass whose `byIdUnlocked` misses its first N calls while a winner's row exists (N = 1: the re-check answers; N = 2: the insert collides on the primary key and the backstop answers); a subclass whose `latestUnlocked` answers "no row" once (the retry writes revision 2) and always (a `UniqueConstraintViolationException` with no bindings, nothing written, no audit row); a writer subclass that throws an ordinary (non-unique) sanitized failure: surfaced after one insert attempt, not retried (D-60).
  - AC-74: a throwing `AuditTrail` (`PayrollWorld::withFailingAudit`) leaves no row; a writer subclass that throws after its insert leaves none.
  - **Construction (AC-79, AC-81), both id orders** (subject below and above the actor): before `BEGIN` only the permission statements and the replay look-up; after it the two `employees` locking reads ascending, the `salary_structures` locking read, then the replay re-check, the standing, the structure, the latest row, the insert, the audit. With a null structure, no structure lock.
  - **Bounded work:** the statement count of a success is equal with 1 and with 200 prior rows for the employee (the count printed).
  - **N15:** move the pay-lock check before the backdating check: the order row goes red. **N16:** compare the reason in `no_change`: the reason row goes red. **N17:** compare basic as strings: the `1000.5` row goes red. **N18:** revision always latest + 1: the later-date row goes red. **N19:** replay re-check after the standing: the soft-deleted replay row goes red. **N20:** drop the outside retry: the "once" seam row goes red. **N21:** retry without a limit: the "always" seam row hangs or goes red (guarded by a call counter on the subclass).
- [x] **Step K2: `SetSalaryOverride`.** *(AC-37 to AC-42, AC-72 to AC-75, AC-79 override half, AC-81.)* Slice; `ALL` + `salary_override_set`; section 8 rows 1 and 2 again (one more slice, one more action). `$P/Features/SetSalaryOverride/SetSalaryOverrideTest.php`:
  - amount, percent and clear rows stored whole (clear: both null); audit `mode`; a component the structure lacks accepted; no assignment needed (an override before the first assignment).
  - AC-38, AC-39: `percent` for a fixed component and `amount` for a percentage component `value_mismatch` naming the supplied field; zero amount and zero percent accepted; `component_not_found` for unknown and soft-deleted; inactive refuses a fitting amount or percent `component_inactive` naming `component_id` and accepts `clear`; control: after reactivation the amount succeeds.
  - **R-1 (AC-40, AC-22.a) observable rows:** an `amount` for an inactive percentage component is `value_mismatch` naming `amount` (not `component_inactive`); the same request with `percent` instead is `component_inactive`; a `percent` for an inactive fixed component is `value_mismatch` naming `percent`; a `clear` on an inactive component of either method is accepted.
  - AC-41: the spec table (2027-01-01 revision 1 amount 12000, 2027-07-01 revision 1 clear; a new row at 2027-07-01 is revision 2; 2027-03-01 `backdated_before_latest` with `2027-07-01`); a second component's timeline independent of the first; the override timeline independent of the assignment timeline.
  - AC-42: clear with nothing in force `no_change`; clear on a cleared key `no_change`; an equal amount (`12000` against `12000.0000`) `no_change`; amount equal to the structure's value with no override in force accepted; zero is a value, never a clear (a zero then a clear are two rows).
  - AC-40 in-transaction adjacent pairs, in the R-1 / D-52 order: replay before `employee_not_found` (a replay after the employee was soft-deleted answers the stored row); `employee_not_found` before `component_not_found`; `component_not_found` before `value_mismatch` (an unknown component with the wrong-looking field is `component_not_found`); `value_mismatch` before `component_inactive` (the R-1 observable row above); `component_inactive` before `backdated_before_latest` (an inactive component with a backdated amount is `component_inactive`); `backdated_before_latest` before `day_locked` (a backdated request under the locked fixture); `day_locked` before `no_change` (an identical request under the locked fixture). Also self-change and the soft-deleted employee.
  - Replay and conflict per compared field (mode, value numerically, component, reason); seams N = 1, N = 2 and the revision retry; the non-unique failure that is not retried (Ruling 6, D-60); failing audit; construction in both id orders (employee locks ascending, then the `pay_components` shared read, then the re-check).
  - **N22:** refuse `clear` on an inactive component: the clear row goes red. **N23:** ignore the mode in `no_change` (amount 5 against percent 5): its row goes red. **N24:** take the component lock before the employee locks: the construction row goes red. **N29 (R-1):** judge `component_inactive` before the wrong field (the revision 0 order): the R-1 observable row and the `value_mismatch`-before-`component_inactive` pair go red. **N33 (R-7):** catch `QueryException` instead of `UniqueConstraintViolationException` in the outer retry: the not-retried row goes red (call counter 2).
  - Targeted (each step): its test file, `$P/Features/PayrollOperationsSweepTest.php`, `$P/Features/PayrollAuditSweepTest.php`, `$P/Registry/PayrollRegistrySyncTest.php`, `tests/Feature/VerticalSliceLayoutTest.php`, `tests/Feature/QaPayrollSourceRulesTest.php` (**predicted red at K1 on rules (a) and (b)** until section 8 rows 3 and 4 land in the same step); at K2 also lint, stan, deptrac. **Chunk K ends: commit `T-050: chunk K, AssignSalary and SetSalaryOverride`.**

### Chunk L: the reads and the calculation (ends green; about 5 h)

- [x] **Step L1: `ListSalaryAssignments`, `GetSalaryInForce`.** *(AC-36, AC-60, AC-77, AC-82 read half, AC-84.)* Slices and tests: every view field; superseded rows included and flagged; order and keyset paging at size 2; the window (inclusive; `from` after `to` `validation` naming `to`); `page_size_invalid`, `cursor_invalid`; unknown filter `unknown_field`; `employee_id` absent `validation`, malformed `validation`, unknown `employee_not_found`; a soft-deleted employee's rows returned identically to before the deletion; a soft-deleted creator's rows returned with `created_by` (AC-84); `GetSalaryInForce` the row in force or `no_salary_in_force` naming `date`; `salary_structure_id` and `salary_structure_code` null for an assignment with no structure; page size absent gives 50, 200 accepted, 0 and 201 `page_size_invalid`; two statements each (R-5), equal for histories of 1 and 200 rows and page sizes 2 and 200, no lock clause, no `BEGIN`, no audit row; no field named `in_force_today` or any clock-dependent field (one assertion).
  - **N31 (R-5):** read each item's structure code with its own statement after the page: the two-statements row (200 rows) goes red. **N32 (R-6):** make the window exclusive at `to`: the inclusive-at-both-ends row goes red.
- [x] **Step L2: `ListSalaryOverrides`.** *(AC-43.)* As L1 with the `component_id` filter, ordering by component code, then newest date, then newest revision; `mode` and `value` (null for clear), no `amount` or `percent` key; superseded; a `component_id` filter of no component and of a soft-deleted component each an empty page with `next_cursor` null, not a refusal (D-59); a lower-case `after_code` `cursor_invalid`.
- [x] **Step L3: `CalculateSalary`.** *(AC-45, AC-48, AC-49, AC-50, AC-51, AC-53, AC-55, AC-58, AC-78 operation half, AC-82, AC-16 and AC-20 stored sentences.)* Slice and `$P/Features/CalculateSalary/CalculateSalaryTest.php`, every worked example through stored rows created by the real operations (components, structures, lines, `AssignSalary`, `SetSalaryOverride`), compared as whole `toArray()` results: W1 (AC-49), W3 and its control (AC-51; the control uses a new taxable meal component, since an in-use component's flag is immutable), W5 and its control (AC-55), the zero override (AC-48: a `0.0000` line), a cleared row with no structure line (absent); AC-50 and AC-58: one dataset, the setting written at company scope through organization's `SetSetting` (the `PayrollRegistrySyncTest` path) to 2, 0 and 4, the three spec results, and a row hash of the five payroll tables equal before and after the three setting changes; AC-53: the check order (key, unknown keys, `employee_id`, `date`, employee, assignment) by adjacent pairs; `no_salary_in_force` the day before `effective_from` and success on the day; a soft-deleted employee calculated identically; an unpermitted caller `not_permitted` with no statement; no `BEGIN`, no lock clause, no audit row, no write; AC-16 and AC-20: deactivating a component and a structure leaves every calculated figure and line unchanged; overflow propagation through stored rows with stand-in-exact values: basic `99999999999999` and a fixed earning `1` at `p` = 2 is `amount_too_large` naming `gross`, nothing returned; AC-78: W1 through the operation under two timezones and a comma-decimal locale (asserted to have taken effect, else that half reported NOT VERIFIED on this machine).
  - `$P/Features/CalculateSalaryStatementCountTest.php` (AC-59, AC-6.a, AC-58.a): a counting `EffectiveSettings` decorator bound for the test: exactly one call per successful calculation and none for a `no_salary_in_force`; the statements of one calculation counted for histories of 1 and 200 assignment rows and 1 and 200 override rows and for structures of 1 and 50 lines: the count is equal across all of them within each case (with a structure, without one); **Payroll's own statements are pinned at exactly four with a structure (existence, assignment, lines, overrides) and three without**, each printed (R-4, D-55); a `no_salary_in_force` request issues exactly two (existence, assignment). Payroll's own statements are separated from the settings contract's by the counting decorator, which records the capture-log position before and after its delegate's `valuesAt` call: the statements inside that window are the contract's, every other statement is Payroll's own (no table name is matched, so no test file needs the bare words of rule (d)). The total is asserted equal across histories within each case, printed and **recorded, not pinned**, in the hand-back (expected six and five).
  - **N30 (R-4):** read the assignment in force twice (a second plain read before the lines): the pinned four-statement row goes red while the equal-across-histories row stays green, proving the pin is what catches it.
  - **N25:** read the latest assignment instead of the one in force: the day-before row goes red. **N26:** open a transaction in the calculation: the no-`BEGIN` row goes red. **N27:** read the setting before the assignment: the "none for `no_salary_in_force`" row goes red. **N28:** query lines once per line: the 1 against 50 lines row goes red.
  - Targeted (each step): its test files, the operations sweep, `tests/Feature/VerticalSliceLayoutTest.php`; at L3 also lint, stan, deptrac. **Chunk L ends: commit `T-050: chunk L, the salary reads and CalculateSalary`.**

### Chunk M: sweeps, source rules, engine cases, documents, close-out (about 6 h)

- [x] **Step M1: `SalaryScenarioTest`.** *(AC-31, AC-54, AC-57's dates of example 4.)* The AC-31 sequence through the real operations: clone S1 to S2, replace S2's lines, assign from a date; before the date S1's lines, from it S2's; S1 stays frozen (`ReplaceStructureLines` on S1 is `in_use`). AC-54 exactly as the spec writes it: 2025-12-31 `no_salary_in_force`; 2026-12-31, 2027-01-01, 2027-03-01, 2027-06-30, 2027-07-01 each a whole expected result (transport source and amount, the personal allowance, `gross`).
- [x] **Step M2: `SalaryTimelineSweepTest` and `SalaryReproducibilitySweepTest`.** *(AC-35, AC-57, AC-61.)*
  - Timeline (AC-35): a scripted timeline for two employees with corrections, a future row and a structure change; for every (employee, date) pair over a range crossing each change, `GetSalaryInForce` equals `SalaryReference`'s pick from the raw rows; the pairs printed and asserted non-empty; no stored assignment row ever changes (row hashes after every step); no operation exists to delete, void or end an assignment (the operations directory holds none: written-out list). **Mutation controls:** the comparison function run with a scratch resolver returning two rows for a date and one ignoring the revision: each reported.
  - Reproducibility (AC-57, AC-61): two employees, three components, two structures, assignments with a correction, a future raise and a structure change, overrides with a correction, a clear and an employee-only component, a deactivated component, a renamed component, a soft-deleted employee; every employee and every date in the range equals `SalaryReference` (its own resolution, then `PayrollOracle`) field by field, pairs printed; after each later step (a later assignment, a later override, a rename, a deactivation, a new structure, a clone, a replacement of an unassigned structure's lines) every earlier date is recomputed and compared byte for byte **with the line `name` excluded after a component rename only** (names are compared to the reference instead); after every other step, a structure rename included, the whole result with names is compared byte for byte (R-3, D-54). **Mutation controls:** scratch resolutions reading the latest row instead of the one in force, ignoring a cleared row, adding an override to the structure value, rounding a sum, and reading a clock: each reported by the same comparison function. **R-3 controls (AC-57, AC-61):** a scratch result that changes a line amount after a component rename is reported (the exclusion covers `name` only); a scratch result that changes a line name after a deactivation is reported (the exclusion applies after a component rename only).
- [x] **Step M3: `SoftDeletedEmployeeTest`, `SalaryRefusalSweepTest`, the full matrix.** *(AC-82, AC-83, AC-84, AC-9 T-050 half, AC-63, AC-64, AC-65, AC-70, AC-71.)*
  - Soft-deleted: the four reads return exactly what they returned before the deletion; both writes are `employee_not_found` and nothing changes; the deleted employee as actor is `not_permitted`; their earlier rows are never changed; a well-formed id of nobody is `employee_not_found`.
  - Refusal sweep: `employee_not_found`, `structure_inactive`, `self_change_not_allowed`, `backdated_before_latest`, `no_change`, `day_locked` (with the locked fixture), `no_salary_in_force` each raised by a salary operation with its cause and nothing written; then the union of these seven with the codes `PayrollRefusalSweepTest` raises equals all 33 (the T-048 list read from its written-out requests is not imported: the 26 codes are written out here and compared with `PayrollRefusal::cases()`); also `invalid_date`, `amount_too_large`, `unknown_field`, `validation`, `idempotency_conflict`, `page_size_invalid` and `cursor_invalid` raised by a salary operation (AC-9.a "raisable").
  - Matrix: section 8 row 1 already made the operations sweep cover 22 operations and 16 × 22 cells (AC-63, AC-65); this step adds to the new file one AC-65 assertion: a holder of `payroll.salaries.manage` alone writes an assignment and gets back only its own write, and `ListSalaryAssignments`, `GetSalaryInForce`, `CalculateSalary` are `not_permitted` for it.
- [x] **Step M4: `SalarySentinelTest`, `SalaryQueryLogTest`, `SalaryTenancyTest`.** *(AC-68, AC-69, AC-4, AC-76, AC-77, AC-85.)*
  - Sentinel: basic `987654.3210`, override amount `55555.5555`, override percent `77.7777`, reason `sentinel-salary-reason`; every salary operation, every salary refusal of M3, a forced failure on both inserts; looked for in audit rows, captured log records, exceptions (message, string form, trace, previous chain, `errorInfo`), refusals (message, field, context) and every tenant table other than the two salary tables; as the string, without trailing zeros, with four decimals and as each five-digit substring; counts printed and non-empty; runs under `zend.exception_ignore_args = On` (the T-048 limit, FP-582). **Mutation controls:** a refusal context carrying the basic (the fence throws), an audit `after` carrying an amount, a log line carrying the reason: each reported.
  - Query log: the six operations under `PayrollWorld::capture`; allowed writes: `AssignSalary` exactly `insert into employee_salary_assignments` then `insert into audit_logs`; `SetSalaryOverride` exactly `insert into employee_salary_components` then `insert into audit_logs`; the four reads none and no `BEGIN`; no `update` or `delete` of either append-only table by any operation; no statement names a tenant, a database or `master`; statements printed and non-empty. **Mutation controls:** a scratch `update employee_salary_assignments`, and `AssignSalary` writing `employee_profiles`: each reported.
  - Tenancy: the same employee ids, component and structure codes and dates in fixtures A and B with different figures and the rounding setting 0 in A and 4 in B; every salary operation in A reads A's rows and A's setting and leaves B row for row unchanged; the same call against B returns B's figures.
- [x] **Step M5: source rules** (section 8 rows 3 to 6, all in `modules/host/tests/Feature/QaPayrollSourceRulesTest.php`). Each new branch has a planted control in memory, the file's existing convention:
  - (a) `QA_PAY_WRITERS` + the two salary writers; the "three writers" message becomes "five writers".
  - (b) the two salary writers may issue `->insert(` naming their own append-only table and nothing else; any `update`, `delete`, `upsert`, `forceDelete` or raw write naming either table anywhere stays an offender (controls: an `update` planted in `SalaryAssignmentWriter` reported; an insert into `employee_salary_components` planted in `SalaryAssignmentWriter` reported; an insert planted in a handler reported).
  - (i) a branch for `AssignSalary` and `SetSalaryOverride`: `byIdUnlocked(` before `->transaction(` in `handle`; inside `assign` / `setOverride` the `EmployeeRowLocks` call precedes the structure or component lock call, which precedes the first `Unlocked(` call, and that first call is `byIdUnlocked(`; and a branch for `List*`, `Get*`, `CalculateSalary` handlers: no `transaction(`, `ForUpdate(`, `Shared(`, `lockShared` or `->lock(` in the file (controls: the employee lock moved after a plain read; a `transaction(` planted in `CalculateSalaryHandler`).
  - (k) the override writer builds its row in one `row()` method that sets exactly one value column per mode (control: both set).
  - Targeted: that file, `tests/Feature/QaPricingSourceRulesTest.php`, `tests/Feature/QaAssertionShapeGuardTest.php`, `tests/Feature/QaVocabularyRenameSweepTest.php`.
- [x] **Step M6: held engine cases** appended to `modules/host/tests/Engine/PayrollEngineTest.php` (section 7), each `[ENGINE]`, skipped with "ENGINE_HOLD (G-1)", written against the same `EngineDatabase` exact-name pattern as the existing cases (never a `LIKE` sweep of databases). Targeted: that file (only the hold case runs).
- [x] **Step M7: documents** (`architect`). `docs/database.md` 6.13 as-built block for both halves, checked against the code: the five tables as built, the deviations of D-33 and D-41, the derived end of a dated row, the append-only writers, no migration in T-050; `docs/architecture.md` Payroll row; a "Built as" section appended to this plan with every deviation `dev` reported. Describe, never quote retired vocabulary. Targeted: `tests/Feature/QaVocabularyRenameSweepTest.php tests/Feature/QaDocumentationAccuracyTest.php`.
- [ ] **Step M8: close-out.** The lead schedules the single full `composer check` from `modules/host`; every `[ENGINE]` clause reported NOT VERIFIED; `qa` reports each edit of section 8 separately (AC-8). **Chunk M ends: commit `T-050: chunk M, sweeps, source rules, engine cases and documents`** (M7 may be its own commit by the lead).

**Count: 5 chunks, 21 steps** (I0 to I4, J1, K1 and K2, L1 to L3, M1 to M8).

---

## 2. Mutation list

Each is run once by `dev` in its step, reverted byte for byte (file hash checked), and recorded with the red test named.

| # | Step | Mutation | Expected red |
|---|---|---|---|
| N1 | I1 | lock employee ids in supplied order | `EmployeeRowLocksTest` subject-above-actor row |
| N2 | I1 | remove the `PayLock` binding | `PayLockTest` container row |
| N3 | I2 | cache the rounding value | `RoundingPlacesReaderTest` two-calls row |
| N4 | I2 | default 2 on a bad stored value | fail-closed rows |
| N5 | I3 | self-change without upper-casing | mixed-case row |
| N6 | I3 | mismatch rules before value shapes | `"abc"` with percent row |
| N7 | I4 | override added to the structure value | replace row |
| N8 | I4 | clear treated as zero | clear row |
| N9 | I4 | inactive components skipped | inactive row |
| N10 | J1 | no `revision DESC` in the in-force read | correction row |
| N11 | J1 | `<` instead of `<=` on the date | date-itself row |
| N12 | J1 | `superseded` ignoring the date | superseded row |
| N13 | J1 | override in force ignoring the revision | correction row |
| N14 | J1 | previous exception chained in a salary writer | `SalaryWriteFailureTest` sentinel rows |
| N15 | K1 | pay lock before backdating | AC-27 order pair |
| N16 | K1 | reason compared in `no_change` | AC-34 reason row |
| N17 | K1 | basic compared as strings | `1000.5` row |
| N18 | K1 | revision always latest + 1 | later-date revision row |
| N19 | K1 | replay re-check after the standing | soft-deleted replay row |
| N20 | K1 | no outside retry | revision seam "once" row |
| N21 | K1 | unbounded retry | revision seam "always" row (call counter) |
| N22 | K2 | `clear` refused on an inactive component | AC-39 clear row |
| N23 | K2 | `no_change` ignoring the mode | amount-against-percent row |
| N24 | K2 | component lock before employee locks | construction row |
| N25 | L3 | latest assignment instead of the one in force | day-before row |
| N26 | L3 | a transaction in the calculation | no-`BEGIN` row |
| N27 | L3 | setting read before the assignment | no call on `no_salary_in_force` row |
| N28 | L3 | a lines query per line | 1-against-50 statement-count row |
| N29 | K2 | `component_inactive` judged before the wrong field (R-1) | R-1 observable row, `value_mismatch`-before-`component_inactive` pair |
| N30 | L3 | the assignment in force read twice (R-4) | pinned four-statement row |
| N31 | L1 | a per-item structure-code statement after the page (R-5) | two-statements row at 200 rows |
| N32 | L1 | window exclusive at `to` (R-6) | inclusive-at-both-ends row |
| N33 | K1, K2 | outer retry catches every `QueryException` (R-7) | non-unique failure not-retried row |

Plus the planted controls of M2 (nine scratch resolutions, two of them the R-3 controls), M3, M4 (three sentinel controls, two query-log controls) and M5 (source-rule controls).

**Ruling map (T-050 spec AC-2): each ruling, the T-048 AC it refines, its mutation control.**

| Ruling | Refines | Control(s) |
|---|---|---|
| R-1 / D-52 | AC-40, AC-38, AC-22.a | N29 |
| R-2 / D-53 | AC-38, AC-40 | N6 (shape before mismatch); the "name the later one" rows of `SalaryOverrideInputTest` |
| R-3 / D-54 | AC-57, AC-61, AC-45 (6) | the two R-3 controls of M2 |
| R-4 / D-55 | AC-59, AC-59.a | N30, N28, N27 |
| R-5 / D-56 | NFR list page, AC-36, AC-43 | N31 |
| R-6 / D-57 to D-59 | AC-36, AC-43, AC-60 | N32, N12, the `HistoryCursorTest` rows |
| R-7 / D-60 | AC-80, AC-79 | N20, N21, N33 |
| R-8 / D-61 | AC-32, AC-87 | N2, N15 |
| R-9 / D-62 | none (where records live) | none possible: it states no behaviour of the build. Its check is the document itself (this plan cites the T-050 files) |

---

## 3. AC coverage (every AC or AC half the delivery map gives T-050)

| AC (T-050 part) | Proved by |
|---|---|
| 4 (the two append-only tables, their only writers) | `SalaryQueryLogTest`, `QaPayrollSourceRulesTest` (a) (b) (k) extended, `SalaryRowsTest` writer reflection |
| 6 (the reader, once per calculation, default 2) | `RoundingPlacesReaderTest`, `CalculateSalaryStatementCountTest`, `CalculateSalaryTest` (unset tenant gives 2) |
| 8 (rows forced by two actions and two writers) | section 8; `qa` reports each edit |
| 9 (salary-only codes raisable) | `SalaryRefusalSweepTest` |
| 16 (same lines after deactivation, stored rows) | `CalculateSalaryTest`, `SalaryReproducibilitySweepTest` |
| 20 (existing assignments keep calculating) | `CalculateSalaryTest`, `SalaryReproducibilitySweepTest` |
| 25, 26, 27, 28, 29, 30 | `SalaryAssignmentInputTest`, `AssignSalaryTest` |
| 31 (assign step, both sides of the date) | `SalaryScenarioTest` |
| 32 | `AssignSalaryTest`, `SetSalaryOverrideTest`, `PayLockTest` |
| 33, 34 | `AssignSalaryTest` |
| 35 | `SalaryTimelineSweepTest`, `SalaryRowsTest`, `SalaryQueryLogTest`, source rule (b) |
| 36 | `ListSalaryAssignmentsTest`, `GetSalaryInForceTest`, `HistoryCursorTest` |
| 37, 38, 39, 40, 41, 42 | `SalaryOverrideInputTest`, `SetSalaryOverrideTest` |
| 43 | `ListSalaryOverridesTest` |
| 45 | `SalaryInputsTest`, `CalculateSalaryTest` |
| 48 (stored half) | `CalculateSalaryTest` |
| 49, 51, 55 (stored) | `CalculateSalaryTest` |
| 50 (stored, with AC-58) | `CalculateSalaryTest` |
| 53 | `CalculateSalaryTest` |
| 54 | `SalaryScenarioTest`, `SalaryReproducibilitySweepTest` |
| 57 | `SalaryReproducibilitySweepTest` |
| 58 | `CalculateSalaryTest` (three settings, row hash), `CalculateSalaryStatementCountTest` (one call) |
| 59 | `CalculateSalaryStatementCountTest`, `SalaryRowsTest` (stand-in plan); `[ENGINE]` plan held |
| 60 (salary reads) | `ListSalaryAssignmentsTest`, `ListSalaryOverridesTest`, `GetSalaryInForceTest`, `SalaryRowsTest` views |
| 61 (the sweep) | `SalaryReproducibilitySweepTest` |
| 63 (6 operations) | `PayrollOperationsSweepTest` (edited) |
| 64, 70, 71 (6 operations) | `PayrollOperationsSweepTest`, every slice test (zero statements without the key), source rule (i) |
| 65 (full matrix) | `PayrollOperationsSweepTest` 16 × 22, `SalaryRefusalSweepTest` manage-alone row |
| 66, 67 (two actions) | `PayrollAuditSweepTest` (edited), `AssignSalaryTest`, `SetSalaryOverrideTest` |
| 68 (basic salary and reason) | `SalarySentinelTest` |
| 69 (two writers) | `SalaryWriteFailureTest`, source rule (k) |
| 72, 73 (assign, override) | `AssignSalaryTest`, `SetSalaryOverrideTest` |
| 74, 75, 76, 77 (salary operations) | slice tests, `SalaryQueryLogTest`, `SalaryRefusalSweepTest` |
| 78 (operation) | `CalculateSalaryTest` |
| 79 | construction rows in K1 and K2, source rule (i); `[ENGINE]` held |
| 80 (assignment against definition) | construction rows, source rule (i); `[ENGINE]` held |
| 81 (two salary writes) | source rule (i), the K1 and K2 seams |
| 82, 83 | `SoftDeletedEmployeeTest`, `CalculateSalaryTest`, L1 tests |
| 84, 85 (salary operations) | L1 tests (deleted creator), `SalaryTenancyTest` |
| 86 | `CalculateSalaryTest` (returns the pinned `SalaryCalculation`; `SalaryCalculationShapeTest` from T-048 unedited) |
| 87 | `PayLockTest`, the AC-32 rows (the seam asked by both writes, no edit needed to rebind) |
| T-050 AC-1 | this table |
| T-050 AC-2 | section 2, ruling map |
| T-050 AC-3 | section 8; `qa` reports each edit |

---

## 8. Edits to existing files and predicted red (complete at `9153da8`)

Every edit adds T-050 rows to an exact list, or widens a written-out count by exactly the new items; none removes, skips or loosens an assertion except row 4, which is stated and justified. Anything red that is not here: stop and report to `architect`. **T-050 spec AC-3** allows an existing T-048 test to be edited only to add rows to an exact list the new slices and actions force: rows 1 to 3 and 8 are that; rows 5 and 6 add new branches (additions, nothing loosened); **row 4 does not fit the letter of AC-3** (an exception for two files in a rule that forbade every insert) and is built as an exact allow-list of two (file, table) pairs so the edit is a list of rows; `qa` reports it separately and the lead raises it (see "Questions").

| # | File | Pinned today | Goes red because | Edit | Step |
|---|---|---|---|---|---|
| 1 | `packages/payroll/tests/Features/PayrollOperationsSweepTest.php` | `POPS_MAP` of 16, `popsCalls()` of 16, `expect($cells)->toBe(16 * 16)`, header "sixteen" | the Features directory holds 18, then 22 slices | + `POPS_SALARY_VIEW`, `POPS_SALARY_MANAGE` constants; + six map rows; + six calls with a deliberately malformed body (`['nonsense' => ['x']]` as fields or filters); `16 * 22`; header and test titles "twenty-two" | K1 (two rows), K2, L1 to L3 (the rest, each with its slice) |
| 2 | `packages/payroll/tests/Features/PayrollAuditSweepTest.php` | `PAUDIT_ACTIONS` of 12, `toBe(12)` at lines 56, 118, 119, `PAUDIT_KEYS` of 12, titles "twelve" | `ALL` gains two | + `salary_assigned`, `salary_override_set`; 12 to 14 at the three places; + the two writes in the `$writes` map (an assignment and an override with sentinel figures, checked by the existing "no figure" loop); `PAUDIT_KEYS` + `assignment_id`, `employee_id`, `effective_from`, `revision`, `salary_structure_id`, `pay_frequency`, `override_id`, `component_id`, `mode`; titles "fourteen" | K1, K2 |
| 3 | `modules/host/tests/Feature/QaPayrollSourceRulesTest.php` rule (a) | `QA_PAY_WRITERS` of three; message "writes outside the three writers" | two new builder writers | + `'Salaries/SalaryAssignmentWriter.php' => 'employee_salary_assignments'`, `'Salaries/SalaryOverrideWriter.php' => 'employee_salary_components'`; message and its control string "five writers" | K1 |
| 4 | same, rule (b) | any file naming an append-only table with `->insert(` is an offender | the two writers insert | **narrowed for exactly two files** through a new exact list `QA_PAY_APPEND_INSERTS` of two (writer file, own table) pairs: the two writers may insert into their own table; every other write verb, every other file and the other table remain offenders; two new controls (above, M5). Justified: AC-4 says the two tables are written by inserts by their only writers; T-048 had no writer, so its rule forbade every insert. `qa` reports this edit separately | K1 |
| 5 | same, rule (i) | branches for creates, clone, replace, update family only | none (the new handlers escape the rule silently) | + the salary-write branch and the read branch with controls (an addition; nothing loosened) | M5 |
| 6 | same, rule (k) | the line writer's one-value row | none | + the override writer's one-value row with a control | M5 |
| 7 | `modules/host/tests/Engine/PayrollEngineTest.php` | ten cases | none | + the held cases of section 7 | M6 |
| 8 | `packages/payroll/tests/Support/PayrollOps.php` | test support, no pin | none | + eight helpers | K1 to L3 |

**Expected green with no edit:** `PayrollRefusalSweepTest`, `PayrollQueryLogTest`, `PayrollSentinelTest`, `PayrollTenancyTest`, `QaAuditExactContentTest`, every other `Qa*` file of the package, `PayrollRegistrySyncTest`, `PayrollProviderTest`, `PayrollTenantSchemaTest` (no schema change), `SalaryCalculationShapeTest` (the contract is unchanged), `VerticalSliceLayoutTest` (each slice with its test), `QaPricingSourceRulesTest` (no percent arithmetic outside `Calculation`), `AuditCatalogueTest` (module list unchanged), every catalogue, schema and migration pin (no migration), the HR and access read-shape tests (AC-7, nothing added to them), `QaVocabularyRenameSweepTest` (no retired token in any new file, this plan or the documents), `QaDocumentationAccuracyTest`.

---

## Test strategy

- **Unit (pure):** `EmployeeRowLocksTest`, `PayLockTest`, `RoundingPlacesReaderTest`, `SalaryAssignmentInputTest`, `SalaryOverrideInputTest`, `HistoryCursorTest`, `SalaryInputsTest`.
- **Integration (stand-in, `AccessTenantFixture` through `PayrollWorld`):** `SalaryRowsTest`, `SalaryWriteFailureTest`, the six slice tests, `SalaryScenarioTest`, `CalculateSalaryStatementCountTest`, the timeline and reproducibility sweeps, `SoftDeletedEmployeeTest`, `SalaryRefusalSweepTest`, `SalarySentinelTest`, `SalaryQueryLogTest`, `SalaryTenancyTest`, and the two edited sweeps.
- **Static (host):** `QaPayrollSourceRulesTest` (extended), deptrac 0 violations with no exemption.
- **Engine:** `PayrollEngineTest`, held, NOT VERIFIED.
- **Independence of the references:** `SalaryReference` and `PayrollOracle` import nothing from `Flexipos\Payroll\Salaries`, `Calculation` or `Features`; a test asserts the import list of `SalaryReference.php` (one assertion per forbidden namespace).
- **Cost:** one fixture world per file; the reproducibility sweep is capped at two employees and about 120 dates; any chunk adding more than 10 % to the measured package test time stops and reports to the lead.

## 7. NOT VERIFIED, and the held engine cases (appended to `PayrollEngineTest`)

ENGINE_HOLD: nothing connects to a real engine. Each case is written and skipped with "ENGINE_HOLD (G-1)" and reported NOT VERIFIED; FP-584 (T-048 engine evidence) is the row that will run them, and FP-583 (three merged over-long index names) blocks the tenant tree on an engine in any case.

1. **AC-79, assignments:** two `AssignSalary` for one employee in two sessions (`innodb_lock_wait_timeout = 1` for the probe): different dates both succeed with correct revisions or the earlier-dated loser is `backdated_before_latest`; the same date gives revision 2 or `no_change`; the same `assignment_id` gives one row and the loser a replay or `idempotency_conflict`, never a duplicate-key error.
2. **AC-79, overrides:** the same three cases on one (employee, component) key.
3. **AC-80:** `ReplaceStructureLines` against `AssignSalary` on one structure (lines replaced and the assignment after it, or `in_use`); `DeleteSalaryStructure` and `DeactivateSalaryStructure` against `AssignSalary`; `UpdatePayComponent` (method change), `DeletePayComponent` and `DeactivatePayComponent` against `SetSalaryOverride`.
4. **Ruling 6:** a revision collision forced by a session that inserts without the employee lock: the writer's retry answers with the next revision; a second forced collision surfaces as the sanitized unique violation.
5. **Ruling 2, cross-module:** a leave decision (HR) and an assignment (Payroll) on the same two employees in opposite id orders serialise without a deadlock.
6. **AC-59 and the pages:** `EXPLAIN` of the latest-row, in-force and page statements uses the two unique keys; the override in-force `NOT EXISTS` uses `esc_employee_component_date_revision_unique`.
7. **AC-56 through stored rows:** a basic of `99999999999999.9999` stored and calculated: refused naming `basic` at `p` = 2, returned at `p` = 4 (the stand-in cannot hold it).
8. **DATE semantics:** `effective_from` comparisons and ordering on both engines (stored and returned as `Y-m-d`).

Also NOT VERIFIED on the stand-in: the effect of every lock (only statement order is proved); the snapshot rule; deadlock retry on a real deadlock (constructed errors only); the locale half of AC-78 on Linux.

## Risks & rollback

1. **A plain read added before a lock** silently reopens AC-79 and AC-80; guarded by the K1 and K2 construction rows, source rule (i) and the held engine cases. NOT VERIFIED until G-1.
2. **Rule (b) narrowed** (section 8 row 4): a future file that inserts into an append-only table outside the two writers is still reported by rule (a); `qa` should confirm both rules together still forbid every other write.
3. **The stand-in's 15-digit limit:** stored-path tests use values within it; the 17-digit stored edge is held (case 7).
4. **The actor between the permission check and the lock:** an actor soft-deleted in that window can still write one row (the same window every T-048 handler has); the FK keeps `created_by` valid. Stated residual, not fixed.
5. **The PayLock seam's future implementer** must read plainly after the employee lock and its period-locking writer must lock the employees first (Ruling 2 item 7); written into the interface's docblock so FP-281 inherits it.
6. **The pinned calculation count includes one statement that the access contract issues** (`existsIncludingDeleted`, R-4 counts it as Payroll's own); a change to that contract's implementation would turn the pin red, as it would the two-statement read pins of R-5. Accepted: the same dependency the reads already carry; the settings contract, which D-55 excludes, is the only one left unpinned.
7. **Shared machine:** whole-suite runs measured at over two hours in T-048 QA; the lead's single gate (M8) is the only whole run.

**Rollback:** no schema change. Reverting the branch removes six slices, two writers and their tests; the two tables return to empty-and-unwritten exactly as T-048 left them. Rebinding `PayLock` is the only container change.

## Questions for the human

None blocking. Defaults chosen and built:
1. **Where the T-050 rulings live (settled, R-9 / D-62):** in `docs/specs/T-050-salary-assignments.md` (R-1 to R-9) and `docs/decisions/T-050-salary-assignments.md` (D-52 to D-62); the closed T-048 spec and decisions files are not edited. Nothing to ask.
2. **The pay-lock seam's home (settled, R-8 / D-61):** inside Payroll (`Salaries\PayLock`) until a second module asks or answers it. The owner's confirmation is listed in the T-050 decisions file (its question 5).
3. **Merge:** the lead asks for merge permission at the start of T-050 (git checkout and merge are denied to agents). Default: the lead asks now.
4. **Section 8 row 4 against T-050 spec AC-3:** the source rule that forbade every insert into the two append-only tables must admit their two writers (T-048 AC-4); that is a narrowing, not a pure list addition. Built as an exact allow-list of two pairs and reported separately by `qa`; the lead may ask the analyst to record it as permitted under AC-3.

## Points for the business analyst (raised in revision 0; all answered in the T-050 spec and decisions files)

- **BA-1 (AC-40 against AC-38): answered by R-1 / D-52, which changes the revision 0 default.** Revision 0 put the wrong-field `value_mismatch` after `component_inactive`. Now built: after `component_not_found` and before `component_inactive` (the AC-22.a order for lines): replay, `employee_not_found`, `component_not_found`, `value_mismatch`, `component_inactive`, `backdated_before_latest`, `day_locked`, `no_change`. Ruling 7 step 4, K2, N29.
- **BA-2 (AC-38, which field a mismatch names): confirmed by R-2 / D-53.** None names `amount`; two or more names the later of `amount`, `percent`, `clear`; a non-true `clear` names `clear`; a present null fails its own shape.
- **BA-3 (AC-57 against AC-61): confirmed by R-3 / D-54.** The byte-for-byte check excludes line `name` after a component rename only; names are checked against the reference. M2 and its two R-3 controls.
- **BA-4 (AC-59 "fixed number"): answered by R-4 / D-55.** Fixed per case (structure named or not). Payroll's own count, four and three, is pinned; the total with the settings contract's statements (six and five) is recorded. Ruling 9, L3, N30.
- **BA-5 (NFR "a list page is one statement"): confirmed by R-5 / D-56.** Two statements: existence, then the page or the row in force.
- **BA-6 (AC-36, AC-43 shapes): confirmed by R-6 / D-57 to D-59**, with two details now explicit: an unknown or soft-deleted `component_id` filter is an empty page; `after_code` is the upper-case code.
- **AC-80 note: recorded by R-7 / D-60.** One retry of the whole transaction, triggered only by a unique-key violation (Ruling 6).

## Built as

Written at step M7 against commit `9babd35`, updated for the review fixes in `a0a158f`. Chunks I to M6 are built and M8 is open. The production code follows Rulings 1 to 10; every deviation below is in tests, step order or records. "Checked" means read in the code or run on the SQLite stand-in; "reported" means `dev`'s statement, not re-measured. Every engine claim is NOT VERIFIED.

| # | Planned | Built | Basis |
|---|---|---|---|
| 1 | Branch `ai/T-050-salary-assignments`, worktree `salary-b` | Branch `ai/T-050-salary-assignments-k`, worktree `chat-location-20f795` | Checked |
| 2 | Section 8 rows 3 and 4 (source rules (a) and (b)) land in K1 | They landed in J1, because the two writers arrive there and turn the rules red. Rows 5 and 6 landed in M5 as planned. After review W-3, rule (b) allows the two writers a plain `insert` only and refuses every other write verb, with planted controls | Checked in the commits |
| 3 | N10 goes red on the correction row | SQLite walks the unique key backwards and returns the right row without the `revision` tie-break. A separate test pins the `ORDER BY` of the five latest, in-force and page statements as executed | Test checked; SQLite's behaviour reported |
| 4 | The stand-in plan test names the unique key | The override page and in-force reads use the non-unique `esc_employee_component_date_index`; the other four use the unique keys. The test accepts any index named `esa_`, `esc_` or `employee_salary_`, so it proves that the history table is read through an index, not which one | Checked by running it at `9babd35`; unchanged in `a0a158f` |
| 5 | Held case 6 proves that the unique keys are used | Since review W-2 it seeds 360 rows in each history table over six employees and checks every plan row of the history table: `key` must be the unique key or the non-unique index on the same leading columns, and `type` must not be `ALL`. It proves an indexed read, not that the unique key is chosen. FP-584 runs it | Assertion checked; never run, outcome NOT VERIFIED |
| 6 | N33 uses a writer that throws a sanitized failure | `PayrollWriteFailed` extends `PDOException`, not `QueryException`, so a wider catch would not take it. The row runs twice, with the sanitized failure and with a raw `QueryException`; the raw one is the control | Checked |
| 7 | The seam that misses the id twice reaches the insert | It must also miss the latest-row read once; otherwise the winner's row is found and `no_change` is answered before the insert | Checked, both writes |
| 8 | N23: amount 5 against percent 5 | No operation can store an amount for a percentage component, so the row is seeded raw | Checked |
| 9 | Test support: `PayrollOps` helpers and `SalaryReference` | Also `LockMarkingGrammar` (writes the lock clause SQLite drops back as a comment) and `SalaryStatementLog` (the order of `BEGIN`, locks, reads and writes). They prove statement order, not locking. Review W-1 added `RecordingPayLock`: it records the employee, date and transaction level of each pay-lock question, answers yes only for the pair it is given, and shows in the statement log where the question was asked | Checked |
| 10 | Held case 4: a session inserts without the employee lock | A `PayLock` binding is the hook: it runs between the latest-row read and the insert, and the second session writes there | Checked; never run |
| 11 | Held case 5: a leave decision against an assignment | The case calls the two lock classes (HR's and Payroll's) directly, so it covers lock order only, not the two operations | Checked; never run |
| 12 | Section 8 row 2 lists the edits to `PayrollAuditSweepTest` | One more edit: the expected actor is now the salary actor for the two salary actions. Nothing is loosened, but `qa` should report it with the rest (AC-3) | Checked |
| 13 | More than 10 % added to the package test time stops for the lead | From about 63 s to 79 s, about 25 %. The lead accepts it | Reported; one run at M7 took 96 s on a shared machine |

**The reproducibility sweep (M2) against AC-57 and AC-61.** As of `a0a158f` the sweep meets both, and D-54. It makes nine later changes and, after each, compares all 104 (employee, date) pairs with the independent reference and with their earlier results byte for byte:

- **The two dated changes** (a later assignment and a later override, both from 2027-10-01): the byte-for-byte comparison covers the dates before 2027-10-01, since the change may move the rest.
- **The seven undated changes** (component rename, component deactivation, new structure, clone, replacement of an unassigned structure's lines, structure rename, structure deactivation): it covers every date. Line names are left out after the component rename only.
- **Control:** the assignment row dated 2027-10-01 is altered directly in the table. The reference follows the altered row and reports nothing; the comparison with the earlier results reports exactly that employee's dates from 2027-10-01 on.

At `9babd35` the undated changes were compared byte for byte only before 2027-10-01, and structure deactivation, which AC-61 names and M2 did not list, was missing.
