# T-040b decisions: notification inbox, retention purge, owed column, routes

Autonomous team-mode decisions by `ba` for `docs/specs/T-040b-notification-inbox-retention-routes.md`. Format: `D-n | Question | Decision | Reason | Reversible`. T-040's decisions (`docs/decisions/T-040-notification-channels.md`) are cited as "T-040 D-n" and still apply. No escalation trigger was hit.

D-1 | Why a second task? | The lead accepted the architect's split: T-040 keeps the send path, customers and consent; T-040b takes the inbox reads, the purge, the owed column and the routes (T-040 D-35). Moved criteria carry their old numbers in brackets in the spec. | The routes need six existing sweeps updated and the owed column edits customers tests; neither is needed for the send path to be safe. | Reversible: yes.

D-2 | Which operation gets `delivery_id`? | The customers slice `LogCustomerCommunication` (no published contract, no permission check today). Exactly two existing tests change: the schema test asserting absence becomes presence, and the whole-row audit expectation gains `delivery_id` (AC-B15). | Architect correction 8; the T-032 F-2 precedent for a bounded, named test edit. | Reversible: yes.

D-3 | How does customers validate a delivery without reading `deliveries`? | A published contract `DeliveryLinks`, implemented by the Notification package, called inside the customers transaction with a shared lock on the delivery (AC-B14). | Module boundary: customers may use only a published contract; the lock stops a purge or retry racing the link. | Reversible: yes.

D-4 | What does `delivery_expired` mean (T-040 AC-79)? | A `failed` delivery whose `error_code` is `expired`, set by this purge's first phase, cannot be manually retried. | Architect correction 20: AC-79 was underspecified; the purge is the only writer of `expired`, so the rule belongs to both tasks. | Reversible: yes.

D-5 | Purge audit action. | `notifications_deliveries_purged`, declared by T-040b, not T-040, with module `notifications` (T-040 D-37). | The writer refuses an undeclared action; T-040 should declare only what it uses. | Reversible: yes.

D-6 | Purge cannot run in production yet. | Accepted and surfaced: FP-319 (no scheduler). The command is built, scheduled in code and testable; it runs by hand until a scheduler exists. | The same limitation already governs the dispatcher (T-040 D-45); building a scheduler is outside this row. | Reversible: yes.

D-7 | `ON DELETE SET NULL` on `customer_communications.delivery_id`. | Kept (T-040 D-27, D-50): a first in this database, justified because the purge deletes deliveries and a communication keeps its own content. The contract-step migration is separate and runs a data-clean pre-check. | Retention must not be blocked and must not delete communications. | Reversible: yes, a later migration changes the action.

## Decisions made during build, QA and review (lead, architect, developer)

Rows below record rulings taken after the spec was written, each checked by `ba` against the code at the end of the build. Architect questions are cited as Q-n of `docs/plans/T-040b-notification-inbox-retention-routes.md`; review and QA findings as W-n, S-n and BUG-n of their reports. FP-n rows are in `docs/backlog.md`.

D-8 | When is an expired delivery deleted (architect Q-1)? | By any later purge run, however soon it comes (a second run by hand a minute later deletes it), but never by the run that expired it. The delete phase skips a delivery whose error code is `expired` and whose last update is at or after that run's own clock value. | The spec orders "expire, then delete", but T-040 D-30 says an expired row stays visible for one more cycle. | Reversible: yes.

D-9 | Whose notification does the inbox show, and what answers an id that is not the caller's (Q-6)? | The inbox always acts for the employee in the token, even for a caller who holds every permission; there is no way to read or mark another employee's notification. Another employee's id and an id that does not exist both answer the same bare `not_found`, so existence is not disclosed. | The code filters the row by the actor before it looks at it; a bare code was the spec's wording (B1). | Reversible: yes.

D-10 | Which error body do the new routes use (Q-2)? | The standard API envelope. Older middleware (token and permission checks) still answers with its own older bodies, so one route can return two shapes until FP-369 unifies them; each shape is asserted as built. | `docs/architecture.md` directs the envelope for new modules; waiting would block the routes. | Reversible: yes.

D-11 | Is a refusal's context sent over HTTP (Q-5)? | No. The response carries the catalogue message for the reason and, only when there is one, the field name; never the refusal's own message or context. | Some contexts echo key names a caller may have pasted as secrets (FP-489); a follow-up may allow specific contexts one at a time. | Reversible: yes.

D-12 | Consequence of D-11 for an unknown body key (ruled as built after QA flagged it). | The request is refused as validation without naming the key. The package's own refusal does name it, but that context is not sent. | A caller's own key name is never echoed back, the same rule as T-040 D-74 (T-040 review W-7). | Reversible: yes.

D-13 | Does linking a customer communication to a delivery check the delivery's status (Q-4)? | No status rule. The link checks that the delivery exists, that it was addressed to that customer (recipient type customer and the same id), and that its channel matches the communication's channel. A failed or suppressed delivery can be linked. Only e-mail, SMS and WhatsApp communications can be linked; a call, visit or campaign communication, and a delivery on any other channel, is a channel mismatch. | The spec lists three checks and no status rule; the link records the attempt truthfully. A status rule is a product rule that can be added later. | Reversible: yes.

D-14 | Can an inbound communication carry a delivery id? | No. A communication whose direction is not outbound and that carries a delivery id is refused as `delivery_requires_outbound`. An explicit null delivery id means not supplied, as `employee_id` is read. A delivery id that is not a whole number of at least 1 is refused as validation, and that check comes before the direction check. | A delivery is something the shop sent; an inbound message cannot have been sent by it. | Reversible: yes.

D-15 | What happens when a retry meets a delivery whose stored channel or status cannot be read (Q-3)? | It is refused as `delivery_corrupt` naming `delivery_id` (409 over HTTP), before the state machine is asked, and not as a server error. This is a small change to a T-040 file (the retry handler), outside the T-040b spec's stated scope; the lead accepted it. | Without it the new retry route would answer 500 for a corrupt row. | Reversible: yes.

D-16 | Retention boundary. | A delivery created exactly at the cutoff is kept; only strictly older rows are expired or purged. | Both selects use "created before the cutoff", never "at or before". | Reversible: yes.

D-17 | When does the purge run, and for whom? | Daily; the schedule's no-overlap lock expires after 60 minutes, never the 24-hour default. With no option the command covers every serving tenant; the tenant option, which can be repeated, covers only the named ones. One tenant failing does not stop the others, and the command exits with failure if any failed. It does nothing in production until a scheduler exists (FP-319), so until then it is run by hand. | The same limit already governs the dispatcher (T-040 D-45); a scheduler is a separate task. | Reversible: yes.

D-18 | What does the purge audit? | One audit row per run per tenant, with no actor, and only when something changed (a run that expired and deleted nothing writes nothing). It holds the cutoff and the two counts, never delivery content. If a batch fails after earlier batches committed, the row for the committed counts is written first and then the original error is rethrown, so no committed delete is unaudited; if that audit write also fails, the original error is the one rethrown. | A delete must never go unrecorded, and the caller needs the real failure. | Reversible: yes.

D-19 | How does the purge read the rows it deletes (review W-1)? | In index order, with one select per status merged up to the batch size, each ordered by creation time then id and locked. Rows are read as ids only. Not verified on a real engine; the held engine case is FP-495. | A single select over several statuses cannot use the status-and-creation-time index order and would lock every matching entry before the limit applies. | Reversible: yes.

D-20 | Can a failed delivery older than the retention period still be retried (review S-5)? | Yes. Retry has no age rule, so such a delivery goes back to queued and the next purge expires it, because it is again queued and older than the cutoff. Left as built; follow-up FP-496. A delivery already expired by the purge cannot be retried (D-4). | A rule on age is a product decision, not a defect in the build. | Reversible: yes.

D-21 | How are ids and values in the URL read (review S-1)? | A numeric id above the integer maximum is refused as validation naming the field, not capped silently. Other values that are not whole numbers without a leading zero (for example a number with a space, a decimal, an exponent or a leading zero) stay as text and are refused by the handler by name. Trimming of whitespace in query values is the framework's own behaviour and is left alone. | Capping would address a different row than the one named. | Reversible: yes.

D-22 | One more customers test edit than the spec allowed (T-040b B15). | Accepted: the customers schema test's foreign-key list grows from 18 to 19 entries, adding the link from a communication's delivery id to a delivery. | The new key is real, so the list must name it. | Reversible: yes.

D-23 | Schema version numbers. | The two migrations of this task carry versions 82 and 83. They are this branch's numbers and will be renumbered when branches merge; the catalogue, the example environment file and the tests that pin them are regenerated, never hand-merged. | Parallel branches may claim the same numbers first. | Reversible: yes.
