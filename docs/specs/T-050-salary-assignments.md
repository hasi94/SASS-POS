# T-050: HR payroll, half B - salary assignments, overrides, the salary reads and the calculation read

Revision note (plan revision 2): AC-2 exempts R-9 (D-63); AC-3 records the one permitted narrowing of the T-048 insert-forbidding source rule (D-64); D-60 gained a note on deadlock retries.

## Problem / goal

T-048 (closed, merged) built the pay definitions (components, structures), the pure calculation core, all five tables, all 33 refusal codes, the four permission keys and the rounding setting. It deliberately built **no way to put salary data into the two append-only tables and no way to read it back**. T-050 delivers that second half: assigning a salary to an employee from a date, giving one employee a personal value for one component from a date, reading both histories, reading the row in force, and calculating an employee's pay for a date from stored rows.

**Governing spec: `docs/specs/T-048-salary-structures.md` revision 2.** T-050 implements **exactly the T-050 column of that spec's delivery map** and nothing else. That spec and `docs/decisions/T-048-salary-structures.md` (D-1 to D-51) are closed and not edited. This file adds only the rulings below; where the T-048 text is silent or conflicts, **the rulings in this file take precedence for T-050**.

## Users affected

Payroll or HR administrator (writes), owner or finance (reads and calculation), developers of FP-281 and FP-282 (the pay-lock seam, the calculation as the one way to derive pay). No employee-facing change; no screen, route or job (AC-90).

## Current behaviour

At the base commit the two salary tables exist, empty and with no writer; no salary operation, no settings reader and no pay-lock seam exist. T-048's sixteen definition operations are unchanged by this task.

## User stories

- As a payroll administrator, I want to assign an employee a structure, basic salary and pay frequency from a date, and to set or clear a personal amount or percentage for one component from a date, so that pay changes are dated, corrected by newer rows and never rewritten.
- As an owner or finance user holding the salary view key, I want to list both histories, read the row in force on a date and have pay calculated for a date from stored rows and one setting, so that any figure can be reproduced and disputed from the record.
- As a developer of payroll periods, I want one calculation entry point and one pay-lock question with a default answer of no, so that locking a period needs no edit of the two writes.

## Scope: the T-050 column of the delivery map

T-050 delivers these ACs of the T-048 spec (whole unless a half is named):

- **Whole:** AC-25, 26, 27, 28, 29, 30, 32, 33, 34, 35, 36, 37, 38, 39, 40, 41, 42, 43, 45, 53, 54, 57, 58, 59, 79, 82, 83, 86, 87.
- **Half (the salaries half only):** AC-4 (the two append-only tables, their only writers); AC-6 (the reader: one call of the settings contract per calculation, default 2 when unset); AC-8 (rows the two salary actions and two writers force); AC-9 (proves each code only a salary operation can raise is raisable); AC-16 (the sentence that a calculation returns the same lines after deactivation, through stored rows); AC-20 (every existing assignment keeps calculating unchanged, through stored rows); AC-31 (the assign step and both sides of the date); AC-48 (stored-row half); AC-49, 51, 55 (the worked examples through stored rows); AC-50 (the three scales through stored rows, with AC-58); AC-60 (salary reads); AC-61 (the reproducibility sweep); AC-63, 64, 70, 71 (the 6 salary operations); AC-65 (the full permission matrix); AC-66, 67 (`salary_assigned`, `salary_override_set`); AC-68 (basic salary and reason); AC-69 (writers of the two salary tables); AC-72, 73 (assign, override); AC-74, 75, 76, 77 (the salary operations); AC-78 (the operation); AC-80 (assignment against definition races); AC-81 (the two salary writes); AC-84, 85 (the salary operations).
- **Not T-050:** AC-1 to 3, 5, 7, 10 to 15, 17 to 19, 21 to 24, 44, 46, 47, 52, 56, 62, 88 to 90 (T-048, closed or unchanged by T-050).

The six operations are `AssignSalary`, `SetSalaryOverride` (key `payroll.salaries.manage`) and `ListSalaryAssignments`, `ListSalaryOverrides`, `GetSalaryInForce`, `CalculateSalary` (key `payroll.salaries.view`). Audit actions added: `salary_assigned`, `salary_override_set` (fourteen in all).

## Acceptance criteria

- AC-1: Given the T-048 spec revision 2, When T-050 is judged, Then every AC listed under "Scope" is satisfied as the T-048 text states it, as refined by the rulings below, and no AC listed under "Not T-050" is edited or loosened.
- AC-2: Given each ruling R-1 to R-8 below, When the build is tested, Then each ruling has at least one test that fails when the ruling is violated (a mutation control), and each test names the T-048 AC the ruling refines. R-9 (D-62) is exempt: it says only where the records live and describes no behaviour (D-63).
- AC-3: Given T-050 is merged, Then no existing T-048 test is edited except (a) to add rows to an exact list the new slices and two actions force (AC-8), and (b) one permitted edit: narrowing the T-048 source rule that forbids every insert into the two salary tables, so that exactly two (writer file, own table) pairs may each insert into their own table, as T-048's AC-4 requires of the writers. The narrowed rule is an exact allow-list of those two pairs; every other write to either table stays forbidden, and new planted controls prove both the allowed pairs and a refused write (D-64). `qa` reports each such edit separately, and the narrowing as its own item.

(The behavioural criteria are the T-048 ACs themselves; they are not copied here so that there is one text for each.)

## Rulings that refine the T-048 spec for T-050

Each ruling is also a row in `docs/decisions/T-050-salary-assignments.md` (D-52 onward). Rulings marked **CHANGES THE BUILT DEFAULT** differ from the architect's plan `docs/plans/T-050-salary-assignments.md`.

**R-1 (refines AC-40, AC-38, AC-22.a; D-52) - CHANGES THE BUILT DEFAULT.** For `SetSalaryOverride`, the in-transaction order is: replay look-up again, `employee_not_found`, `component_not_found`, **`value_mismatch` for a field that does not fit the component's method**, `component_inactive`, `backdated_before_latest`, `day_locked`, `no_change`, the insert and the audit row. This is the same relative order AC-22.a gives structure lines (not found, then wrong field, then inactive). The pure value-field rules (R-2) stay in the pure part, before the replay look-up. A `clear` fits every method and is judged only for state, so a `clear` on an inactive component still passes (AC-39). Observable: an `amount` for an inactive percentage component is `value_mismatch` naming `amount`, not `component_inactive`; after the field is corrected to `percent` it is `component_inactive`.

**R-2 (refines AC-38, AC-40; D-53).** The built reading is confirmed. The value fields are judged in this order, the first failure reported: (1) each **present** key's own shape, in the order `amount` (money shape: `invalid_amount`), `percent` (percentage shape: `invalid_percent`, above 100 `percent_out_of_range`), `clear` (anything other than the boolean `true`, including `false`, `"true"`, `1`, is `value_mismatch` naming `clear`); (2) then the count: none of the three present is `value_mismatch` naming `amount`; two or three present is `value_mismatch` naming the **later** one in the order `amount`, `percent`, `clear`. A key present with the value null counts as present and fails its own shape (`invalid_amount`, `invalid_percent`, or `value_mismatch` naming `clear`). Zero is valid for `amount` and `percent` (a waiver, never a clear). The mismatch of a field against the component's method is R-1, not this ruling.

**R-3 (refines AC-57, AC-61, AC-45 (6); D-54).** The built reading is confirmed. "A date's result never changes, byte for byte" applies to every field of the result except the `name` of lines after a **rename** of a component. After a rename, the comparison of the earlier result with the new one ignores line `name` only; every amount, code, source, order, total and other field is still compared byte for byte, and the names are compared with the independent reference (the names as stored now). After any other later operation (a later assignment or override, a deactivation, a new structure, a clone, a replacement of lines of an unassigned structure, a structure rename) the whole result including names is compared byte for byte.

**R-4 (refines AC-59, AC-59.a, D-46; D-55).** "A fixed number of statements" means fixed for a given case, never dependent on history length or line count. Two cases exist: the assignment names a structure, or it does not (no structure-lines read is issued). Payroll's own statements are the employee existence check, the assignment in force, the structure lines with their components (only when a structure is named) and the overrides in force with their components. The test records the total including the settings contract's own statements, asserts that total is equal for 1 and for 200 history rows within each case, and pins only Payroll's own count (four with a structure, three without). The settings contract's statements are its own (AC-58.a, D-46). The architect's expected totals of six and five are a record, not a pin. A `no_salary_in_force` refusal issues no structure, override or settings statement.

**R-5 (refines the NFR "a list page is one statement", AC-36, AC-43; D-56).** The sentence is read as: the **page** is one statement, with no per-row follow-up statement. The salary list reads and `GetSalaryInForce` must answer `employee_not_found`, so each issues the employee existence check first: two statements in all, fixed regardless of page size or history length. The structure and component list reads built in T-048 are unchanged.

**R-6 (refines AC-36, AC-43, AC-60; D-57, D-58, D-59).** The read shapes, restated concretely (confirming the plan's Rulings 8 and 9):
- **Assignment view** (returned by `ListSalaryAssignments` items, `GetSalaryInForce` and as the result of `AssignSalary`) has exactly these keys: `assignment_id`, `employee_id`, `effective_from`, `revision`, `salary_structure_id`, `salary_structure_code`, `basic_salary`, `pay_frequency`, `reason`, `superseded`, `created_by`, `created_at`. `revision` is an integer, `superseded` a boolean, `basic_salary` a four-decimal string, `salary_structure_id` and `salary_structure_code` null when no structure, `reason` null when blank, `effective_from` a `Y-m-d` string, `created_at` as the T-048 views carry it. `GetSalaryInForce` returns `superseded` false.
- **Override view** has exactly: `override_id`, `employee_id`, `component_id`, `component_code`, `effective_from`, `revision`, `mode` (`amount`, `percent` or `clear`), `value` (a four-decimal string, null for `clear`), `superseded`, `reason`, `created_by`, `created_at`. There is no separate `amount` or `percent` key.
- **Page:** `{items, next_cursor}`; `next_cursor` is null on the last page. Page size 1 to 200, default 50 (`page_size_invalid`); a cursor must be null or exactly the shape below, else `cursor_invalid`.
- **Assignment list:** newest `effective_from` first, then newest `revision`; cursor exactly `{after_effective_from: strict date, after_revision: integer >= 1}`, exclusive (the page starts after that row).
- **Override list:** ordered by component code ascending (byte order of the upper-case code), then newest `effective_from`, then newest `revision`; cursor exactly `{after_code: upper-case component code, after_effective_from: strict date, after_revision: integer >= 1}`, exclusive.
- **Filters:** `employee_id` required (absent is `validation`); `component_id` optional on the override list (a well-formed id of no component, or of a deleted one, gives an empty page, not a refusal); `from` and `to` optional strict dates on `effective_from`, **inclusive at both ends**, either alone allowed, `from` after `to` is `validation` naming `to`; no default window, so no filter returns the whole history. Unknown filter keys are `unknown_field`.
- Soft-deleted employees: rows returned (AC-82); an id of no employee is `employee_not_found`.

**R-7 (refines AC-80, AC-79; D-60).** The built reading is recorded. "One re-read and one retry" on a unique-key collision is implemented as **one retry of the whole write transaction**: after a collision the handler first looks up the request's own id (a row there is answered as a replay or `idempotency_conflict`, AC-72, AC-73); if none, the whole transaction runs once more, whose first reads see the winner's row. A second collision is raised as the sanitized database failure it is (no statement, no bound value, AC-69), never as a refusal and never as a duplicate-key message. Only a unique-key violation triggers the retry; other failures do not.

**R-8 (refines AC-32, AC-87; D-61).** The pay-lock question lives **inside the Payroll module** (an interface owned and bound by Payroll, default answer no, issuing no statement) until a second module needs to ask or answer it; moving it to the shared contracts then is a coordinated edit. The question receives the employee id and the request's `effective_from`; it is asked after the employee lock, after `backdated_before_latest` and before `no_change`, by both writes; a yes is `day_locked` naming `effective_from`, no context. FP-281 rebinds the answer and edits neither write.

**R-9 (records where rulings live; D-62) - CHANGES THE BUILT DEFAULT.** The plan's question 1 proposed appending T-050 rulings to the T-048 decisions file. Because T-048 is closed, the rulings are in the new file `docs/decisions/T-050-salary-assignments.md`, numbered from D-52. The architect should update the plan's reference.

## Out of scope

Everything listed under the T-048 spec's "Out of scope", unchanged. Additionally: any change to T-048's sixteen operations, their tests (beyond AC-3 above), the five tables, the refusal vocabulary, the four keys or the setting declaration; HTTP routes, screens, jobs, events; a real implementation of the pay lock (FP-281); a bulk assignment or a cancel-scheduled-assignment operation.

## Non-functional requirements

As T-048: salary figures and reasons appear in no log, exception, refusal context, audit row or read of a caller without the view key (AC-65, 67, 68, 69); no float touches money; reads take no lock and open no transaction (AC-77); engine clauses (AC-79, AC-80, engine plans) are written and reported NOT VERIFIED while the engine hold stands.

## Open questions

None blocking. Questions for the owner to confirm are listed at the end of `docs/decisions/T-050-salary-assignments.md`.

## Assumptions

1. The architect's plan `docs/plans/T-050-salary-assignments.md` revision 0 is read as the design; `ba` read it and the T-048 spec and ran nothing, and claims nothing about git history.
2. Where this file and the T-048 text disagree for T-050, this file governs (stated above); the T-048 spec remains the text for everything else.
3. Sentence in the plan that Payroll's own statements on the calculation are "three or two" is read as a slip for four or three (existence, assignment, lines when a structure is named, overrides); R-4 states four and three.
