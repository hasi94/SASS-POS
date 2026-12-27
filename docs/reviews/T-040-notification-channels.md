# Code review: T-040 (part 1) Notification channels, templates, consent and the send path

Branch `ai/T-040-notification-channels`. Reviewer: `reviewer40`, read-only, ran no tests or builds. Saved by the lead.

## Round 1 - tip `f5206a0` (diff from `81a9169`) - APPROVE, no Critical, seven Warnings

| ID | Finding | Disposition |
|---|---|---|
| W-1 | the attempt read every notifications setting after the driver call; one invalid unrelated setting threw after a message had left, so the row stayed due and the message was sent again | fixed `9601faf`: `NotificationsSettings::retryLimits()` reads only the three retry settings, before the driver call |
| W-2 | a row that can never be attempted (unreadable stored channel, recipient type or category, or a broken driver registry) threw on every dispatch and was re-emitted forever | fixed `9601faf`: failed for good with `delivery_corrupt`, no attempt counted, fixed-word error text. Written inside the attempt's own transaction, which commits because the handler returns (lead accepted this deviation from "a fresh transaction") |
| W-3 | called inside a caller's transaction, the request handler's deadlock retry cannot run; the engine has already rolled the caller back | documented in the handler and the `NotificationSender` contract, pinned by a characterisation test `9601faf`. NOT VERIFIED on an engine |
| W-4 | the scheduled dispatch used the default overlap lock of 24 hours; one killed run stopped dispatch for a day | fixed `9601faf`: lock expires after 10 minutes. `onOneServer` not added (follow-up, needs a shared cache store) |
| W-5 | the lock-before-driver test could not fail | fixed `9601faf`: the test traces delivery lock, config lock, driver and asserts the order; a moved config lock turns it red |
| W-6 | the channel-config range lock is held while the driver call runs, so a slow provider blocks config edits | not changed in this task: moving the driver call out of the lock transaction is one follow-up covering both locks (see backlog) |
| W-7 | an unknown credential field name was echoed in the refusal; a pasted secret used as a key would reach logs | fixed `9601faf`: the refusal carries a count and the declared names only |

Suggestions applied in `9601faf`: S-1 (`SensitiveParameter` on every credential argument), S-2 (zero-width and direction marks stripped from plain text), S-3 (an address holding a control character becomes a failed delivery, `recipient_address_invalid`; masking drops control characters), S-4 (wider list of secret-looking settings keys), S-5 (an unknown stored consent status reads as opted out), S-6 (a test asserts the application runs in UTC). Filed as follow-ups: S-7, S-8, S-9.

QA's two points, same commit: RULING-1 (an in-app request without a priority and its replay with the default priority are the same request) and RISK-1 (line breaks in a customer address; closed by S-3).

## Known costs of the fixes

- S-4 refuses innocent settings keys that contain a listed word (for example a key containing "author" or "capital"). Fail-closed by choice; the list is a follow-up.
- S-2 removes the zero-width joiner, so joined emoji sequences in plain text fall apart into their parts.
- `secret_in_settings` still names the offending settings keys in its context; W-7 was scoped to credential fields.

## QA - docs/qa/T-040-notification-channels.md

Round 1 (`f5206a0`): PASS, 0 defects. Gate: pint, phpstan, deptrac clean; pest 10 failed, 1715 passed, 1631 s. Nine failures are env-only (no `.env` in the worktree), the tenth is the baseline vocabulary sweep. 101 mutants, 96 killed, 5 equivalent or engine-bound.

Round 2 (`9601faf`): see the QA report.

## NOT VERIFIED

- The reviewer did not re-read the fix commit.
- Every engine clause under ENGINE_HOLD: lock order, range and gap locks, the deadlock retry (W-3), unique-index races on idempotency keys, collation, index use by the due query, CHECK constraints.
- Real Redis redelivery of the consumer, and any real provider: only the log and null drivers exist.
- The schedule lock (W-4) against a real cache store; no scheduler runs yet (FP-319).
- No clean full gate with a `.env` has run on this branch.
