# QA Report: T-040 (FP-295) Notification channels, templates, deliveries, consent (part 1; part 2 is T-040b)

Branch `ai/T-040-notification-channels`, tip `f5206a0` (steps 0 to 20 built, step 21 documents applied), QA run 1. Spec revision 2 (AC-1 to AC-119 less the 13 moved to T-040b), plan with its "As built" notes, decisions D-1 to D-56. ENGINE_HOLD: no MySQL or MariaDB connection, no network, no real send, no `.env` read or created.

## Verdict: PASS

0 defects (0 critical, 0 major, 0 minor). Two items need a lead ruling and are pinned, not failing (RULING-1, RISK-1 below). Gate: lint, stan and deptrac clean; the Pest suite shows **10 failed, all baseline** (9 env-only child-Pest tests and the vocabulary sweep with exactly its 2 known hits), nothing new.

101 mutants over the safety-critical rules: 96 killed, 5 unkillable on the stand-in (equivalent or engine-bound). 3 of the 96 survived the developer suite (one real hole: no test ever attempted a non-e-mail outbound channel) and are now killed by QA tests. No production file was edited; every mutant ran from a copy served ahead of the autoloader, so `git status` shows only QA files.

## Test run summary

Run once, last, by QA, one PHP tool at a time, `APP_KEY` a throwaway base64 key checked against `^base64:[A-Za-z0-9+/=]+$` (the first key file had the PHP startup warning in it; it was regenerated and re-checked before any gate step was relied on). Working directory `modules/host`.

| Step | Command | Result |
|---|---|---|
| Lint | `composer lint` | passed. (Run 1 flagged 3 formatting fixers in my own two new test files; fixed by hand, re-run: `{"tool":"pint","result":"passed"}`) |
| Static analysis | `phpstan clear-result-cache` then `composer stan` | `[OK] No errors`, run again on the final files after the last edit |
| Boundaries | `composer deptrac` | Violations 0, Errors 0, Allowed 2748 |
| Tests | `composer test` (full), background, log in the scratchpad | **10 failed, 5573 warnings, 1715 passed (41042 assertions), 1630.71 s** (exit 1, from the 10 baseline failures only) |
| QA files, final state | `pest packages/notifications/tests/Qa tests/Feature/QaNotificationsTableDoorsTest.php` | 150 tests, 0 failed, 370 assertions, 25.5 s |

DB-backed cases print "warnings" (the PHP startup warning), so "passed" understates; judged by failures. The gate's collection happened before my last formatting edits to two QA files (a quote style, one import); the final files were re-run and re-linted as shown in the last row.

Classification of the 10 failures:

| Class | Tests | Count |
|---|---|---|
| env-only (child Pest needs a `.env`) | HostTestSuiteCollectionTest, ModuleMakeAtomicGenerationTest, QaGeneratedModuleTestDiscoveryTest, QaHostSuiteCollectionProofTest (2), QaModuleConnectionRemovalTest, QaRegenerationGuardTest (2), QaTestSuiteIsolationTest | 9 |
| baseline | QaVocabularyRenameSweepTest: exactly 2 hits, a T-026 developer memory note line 43 and `frontend/package-lock.json:2371`; no third hit (nothing of QA's or T-040's) | 1 |
| load flake | none | 0 |
| NEW (a defect) | none | 0 |

Package alone (before QA files were added): 733 tests, 0 failed, 81 s (`pest packages/notifications/tests`).

## Acceptance criteria coverage

Paths are under `packages/notifications/tests/` unless a package or `modules/host/tests/` is named. "Mut" = QA mutated production code and the cited tests went red (ids in the appendix). "Read" = QA read the test, judged it discriminating, did not mutate that clause. `[E]` = needs a real engine, NOT VERIFIED here.

| AC | Test(s) | Result |
|----|---------|--------|
| 1 | host `Feature/QaNotificationsScopeGuardTest` (22 needles, planted red-first controls) | PASS (Read) |
| 2 | `Pipeline/NotificationsPipelineTest` (stray requests refused, mail faked, `Mail::assertNothingSent`) | PASS (Read). Whole suite with the network physically off: NOT VERIFIED (environment property, D-49) |
| 3 | `Channels/ChannelConfigInput`, `Features/CreateChannelConfig`, `Qa/HostileAdmin` ("smtp", "in_app", "webhook"), host ScopeGuard | PASS |
| 4 | `Drivers/DriverRegistry`, `Support/FixtureDriverProvider` | PASS |
| 5 | `Channels/ChannelConfigInput`, `Templates/TemplateInput`, `Qa/HostileRequest` (webhook) | PASS |
| 6 | `Contracts/NotificationsShapesTest`, `Drivers/Log`, `Drivers/Null`, host SourceRules (contract purity), deptrac | PASS |
| 7 | `Drivers/DriverRegistry`, `Features/AttemptDelivery`, `Qa/DefectsAndGaps` (sms/whatsapp/push) | PASS. Mut N28, N34, P16, P17 (the last three only killed by QA's test) |
| 8 | `Drivers/LogDriver`, `Rendering/Masking` | PASS. Mut M15, M16, M17, N27, N29, P11 |
| 9 | `Drivers/NullDriver` | PASS (Read) |
| 10 | `Features/AttemptDelivery`, `Channels/CredentialVault`, `Security/Sentinel` | PASS. Mut M18, N12, N13, T2, N35 |
| 11 | `Features/AttemptDelivery` (in-app never calls a driver), `Drivers/DriverRegistry` | PASS (Read) |
| 12 | `Features/CreateChannelConfig`, `Schema/TenantSchema` | PASS |
| 13 | `Channels/ChannelConfigInput`, `Support/Input`, `Qa/HostileAdmin` (is_active as "true", 1; "Email"; " log") | PASS |
| 14 | `Channels/ChannelConfigInput`, `Qa/HostileAdmin` (CR/LF, display name, two addresses, 191/192 bound, sms 50/51, control char) | PASS (new QA cases) |
| 15 | `Channels/ChannelConfigInput`, `Qa/HostileAdmin` (0, -1, 1.5, "10", 1,000,000 / 1,000,001) | PASS |
| 16 | `Channels/ChannelConfigInput`, `Qa/HostileAdmin` (key names, nesting, float, null, 21 keys, 201 chars, 4,000 serialised) | PASS. Mut M34, S5 |
| 17 | `Features/ActivateChannelConfig`, `Schema/TenantSchema`; two-connection race `[E]` | PASS on the stand-in; race NOT VERIFIED. N33 survives (equivalent: the unique index backstop gives the same refusal on the stand-in) |
| 18 | `Channels/ChannelConfigInput`, `Drivers/Log`, `Drivers/Null`, `Qa/HostileAdmin` | PASS |
| 19 | `Features/CreateChannelConfig`, `Channels/CredentialVault`, `Qa/HostileAdmin`, host SourceRules (one encrypter door) | PASS. Mut S3 |
| 20 | `Security/Sentinel`, `Features/GetChannelConfig`, `Features/ListChannelConfigs`, `Qa/HostileAdmin` (column, get, list, audit, refusal, after rotation; raw and JSON-escaped ciphertext) | PASS. Mut S4, T1 |
| 21 | `Features/AttemptDelivery`, `Channels/CredentialVault` | PASS (Read) |
| 22 | `Channels/ChannelConfigInput`, `Features/UpdateChannelConfig`, `Qa/HostileAdmin` | PASS |
| 23 | `Features/DeleteChannelConfig` | PASS. Mut P08 |
| 24 | `Features/AttemptDelivery`, `Features/RequestNotification`, `Qa/DefectsAndGaps` | PASS. Mut P15 |
| 25 | `Features/ListChannelConfigs`, `Features/GetDelivery`, `Features/RetryDelivery` (tenant-b), `Qa/HostileRequest` (customer of another tenant) | PASS |
| 26 | `Features/CreateTemplate`, `Templates/TemplateInput`; collation `[E]` | PASS on the stand-in; real collation NOT VERIFIED |
| 27 | `Templates/TemplateInput`, `Qa/HostileRequest` (trailing newline, Cyrillic a, full-width t, NUL, 81 chars) | PASS. Mut N32 |
| 28 | `Templates/TemplateInput`, `Qa/HostileRequest` | PASS |
| 29 | `Templates/TemplateInput` | PASS (Read) |
| 30 | `Templates/TemplateInput`, `Features/UpdateTemplate` | PASS (Read) |
| 31 | `Templates/TemplateInput`, `Qa/HostileRequest` | PASS (Read) |
| 32 | `Templates/TemplateInput` | PASS (Read) |
| 33 | `Templates/TemplateSyntax`, `Templates/TemplateInput` | PASS. Mut M24, N31 |
| 34 | `Templates/TemplateSyntax`, `Features/CreateTemplate` | PASS (Read) |
| 35 | `Features/UpdateTemplate` | PASS (Read) |
| 36 | `Features/ActivateTemplate`, `Features/DeactivateTemplate`, `Features/GetTemplate` | PASS. Mut P09, P14 |
| 37 | `Features/ListTemplates`, `Support/Paging`, `Qa/HostileAdmin` (every list, 8 bad sizes) | PASS. Mut M29, S7 |
| 38 | `Templates/NotificationsNoTemplateDeleteTest`, host `Feature/QaNotificationsTableDoorsTest` (new) | PASS |
| 39 | `Rendering/VariableRules`, `Features/RequestNotification`, `Qa/HostileRequest` (missing, unknown, `0`, `__proto__`) | PASS |
| 40 | `Rendering/VariableRules`, `Qa/HostileRequest` (url, array, null, true, float, NUL, invalid UTF-8, 1001) | PASS. Mut N22 to N25 |
| 41 | `Rendering/Renderer`, `Qa/HostileRequest` (once, never twice) | PASS. Mut M19, M20, Q18 |
| 42 | `Rendering/PlainText`, `Rendering/Renderer`, `Qa/HostileRequest` (CR/LF, U+2028/9, U+202A..E, U+2066..9, tab, C1) | PASS. Mut M21, M22, M23, R21, R22 |
| 43 | `Rendering/VariableRules`, `Qa/HostileRequest` (17 url shapes) | PASS |
| 44 | `Rendering/Renderer`, `Qa/HostileRequest` (placeholder, triple brace, section tag in a value; one value cannot reveal another) | PASS. Mut Q19 |
| 45 | `Rendering/Renderer` | PASS (Read) |
| 46 | `Rendering/Renderer` | PASS (Read) |
| 47 | `Features/RequestNotification` (edit after queue changes nothing) | PASS (Read) |
| 48 | `Rendering/Renderer`, `Qa/HostileRequest` (sms 1,600/1,601; subject 255; body 20,000; escaped size counts) | PASS. Mut Q20 |
| 49 | `Support/Provider`, `Features/RequestNotification` | PASS (Read) |
| 50 | `Features/RequestNotification` | PASS (Read) |
| 51 | `Recipients/RecipientRules`, `Features/RequestNotification`, `Qa/HostileRequest` (shapes, unknown ULID, other tenant) | PASS. Mut N17, N18, M30 |
| 52 | `Recipients/RecipientRules`, `Features/RequestNotification` | PASS. Mut P14 |
| 53 | `Recipients/RecipientRules`, `Features/RequestNotification` | PASS. Mut N15 |
| 54 | `Features/RequestNotification` (whole-row compare, rollback test), `Schema/TenantSchema` | PASS. Mut T3 |
| 55 | `Features/RequestNotification` | PASS (Read) |
| 56 | `Deliveries/PayloadHash`, `Features/RequestNotification`, `Qa/HostileRequest`, `Qa/DefectsAndGaps` | PASS. Mut M04, N04, N05. See RULING-1 |
| 57 | `Features/RequestNotification` (stand-in half, racing request hits the unique index); `[E]` race | stand-in PASS, mut P03; engine half NOT VERIFIED |
| 58 | `Pipeline/NotificationsPipelineTest`, `Features/AttemptDelivery` | PASS. Mut P01, P02, P13 |
| 59 | `Features/DispatchDueDeliveries`, `Deliveries/DueRule` | PASS. Mut M25, M26, N20, N21. P04 (tie order on `id`) survives: cannot be told apart on the stand-in, engine-dependent |
| 60 | `Features/DispatchDueDeliveries` | PASS (Read) |
| 61 | `Consent/ConsentInput`, `Features/RecordConsent`, `Qa/HostileAdmin` (other tenant, 11 off-grammar bodies) | PASS (Read) |
| 62 | `Consent/ConsentPolicy`, `Features/RequestNotification`, `Features/AttemptDelivery` | PASS. Mut M05 |
| 63 | `Consent/ConsentPolicy`, `Features/RequestNotification` | PASS. Mut M06 |
| 64 | `Consent/ConsentPolicy`, `Features/AttemptDelivery` | PASS. Mut N14 |
| 65 | `Features/AttemptDelivery`, `Features/RetryDelivery` | PASS. Mut M31 |
| 66 | `Features/AttemptDelivery`, `Deliveries/DeliveryWriter`, `Consent/ConsentPolicy` | PASS (Read) |
| 67 | `Features/RequestNotification`, `Recipients/RecipientRules`, `Qa/DefectsAndGaps` | PASS. Mut N16 |
| 68 | `Recipients/RecipientRules`, `Features/RequestNotification` | PASS. Mut M07 |
| 69 | `Features/ListConsents`, `Support/Paging` | PASS (Read) |
| 70 | `Deliveries/DeliveryStateMachine` (36-pair matrix), `Deliveries/DeliveryWriter` | PASS. Mut M12, M13, M14 |
| 71 | `Deliveries/DeliveryWriter`, host SourceRules (no caller in production) | PASS (Read) |
| 72 | `Features/AttemptDelivery`; two-connection proof `[E]` | stand-in PASS (mut P13); engine half NOT VERIFIED |
| 73 | `Features/AttemptDelivery` | PASS. Mut M31, M33 |
| 74 | `Features/AttemptDelivery`, `Deliveries/DeliveryWriter` | PASS. Mut M35, N10 |
| 75 | `Deliveries/Backoff`, `Features/AttemptDelivery` | PASS. Mut M10, N06 |
| 76 | `Deliveries/Backoff`, `Features/AttemptDelivery` | PASS. Mut M11 |
| 77 | `Deliveries/DailyLimit`, `Features/AttemptDelivery` | PASS. Mut M08, M09, N11, P12 |
| 78 | `Features/AttemptDelivery` (client reference is the delivery id; limitation documented) | PASS (Read) |
| 79 | `Features/RetryDelivery`, `Deliveries/DeliveryWriter`, `Qa/DefectsAndGaps` | PASS. Mut M03, M27, N08 |
| 80 | `Deliveries/Backoff`, `Features/AttemptDelivery` (injected clock) | PASS (Read) |
| 81 | `Features/AttemptDelivery`, `Deliveries/DeliveryWriter` | PASS. Mut N09 |
| 82 | host SourceRules (one status writer), `Qa/TableDoors` | PASS |
| 83 | `Features/AttemptDelivery`, `Pipeline/NotificationsPipelineTest` | PASS. Mut P10 |
| 84 | `Features/RequestNotification` | PASS (Read) |
| 85 | `Features/RequestNotification` | PASS. Mut N26 |
| 86 | `Features/AttemptDelivery` (second write refused by the unique reference) | PASS (Read) |
| 89 | `Features/AttemptDelivery` | PASS (Read) |
| 91 | `Features/ListDeliveries`, `Support/Paging`, `Qa/HostileAdmin` (21 forged cursors) | PASS. Mut M28, P05, P06, P07, S2 and S6 (both equivalent) |
| 92 | `Security/AuthorizationMatrix`, `Features/GetDelivery`, `Features/ListDeliveries`, `Rendering/Masking` | PASS. Mut N02, N03 |
| 93 | `Features/CountDeliveries` | PASS. Mut P06, P07 |
| 103 | one audit row per write in every handler test (whole-row compare) | PASS (Read) |
| 104 | `Security/NotificationsAuthorizationMatrixTest` (every handler, every key, null actor, first) | PASS. Mut M01, M02, M03 |
| 105 | host `Feature/QaNotificationsNoHttpSurfaceTest` | PASS (Read) |
| 107 | `Schema/TenantSchema`, `Schema/Widths`, host catalogue and collation tests in the full run | PASS |
| 108 | `Schema/TenantSchema` (indexes by name); engine behaviour `[E]` | stand-in PASS; engine NOT VERIFIED |
| 109 | no automated test. Read `docs/database.md`: `suppressed`, `notification_consents`, `sent_today_date`, `credentials_updated_at`, `active_channel`, `idempotency_key_hash`, `payload_hash`, `dispatched_at`, `delivery_id` and the `SET NULL` clause are all present | PASS (documents read) |
| 110 | gate above | PASS (lint, stan, deptrac clean; tests only baseline failures) |
| 111 | host `Feature/NotificationsProvisioningSeedsNothingTest`, host SourceRules (no insert in a table migration) | PASS. Bite proven, see item (c) |
| 112 | `Features/CreateChannelConfig`, `Features/UpdateChannelConfig`, `Qa/HostileAdmin` (key removed, row compared whole) | PASS |
| 113 | `Channels/ChannelConfigInput`, `Features/CreateChannelConfig`, `Qa/HostileAdmin` | PASS |
| 114 | `Recipients/RecipientRules`, `Features/RequestNotification` (first failing step, all ten) | PASS (Read) |
| 115 | `Contracts/NotificationsShapesTest`, packages `customers/tests/Customers/ContractCustomerContactsTest` | PASS. Mut M30, N17, N18 |
| 116 | `Deliveries/DueRule`, `Features/DispatchDueDeliveries` | PASS. Mut M25, M26, N20 |
| 117 | `Schema/TenantSchema` (signedness, `SET NULL` declared); engine rejection `[E]` | stand-in PASS; engine NOT VERIFIED |
| 118 | `Features/ActivateChannelConfig`, `Features/ActivateTemplate`, `Channels/ChannelConfigInput`, `Features/CreateTemplate` | PASS (Read) |
| 119 | `Features/RecordConsent`, `Features/RequestNotification` | PASS (Read) |

**Deferred to T-040b (not tested here, by the split):** AC-87, 88, 90, 94, 95, 96, 97, 98, 99, 100, 101, 102 and 106 (the inbox reads, mark read, the retention purge, the HTTP routes, the owed `customer_communications.delivery_id` column, `notifications_deliveries_purged`, and the `notifications.inbox.read` use). `notifications.inbox.read` is registered here (AC-104) and covered by the authorization matrix.

### NOT VERIFIED (needs a real MySQL or MariaDB, or Redis)

AC-17 two-connection activation race and the unique `active_channel` index under load; AC-26 unique `(key, channel, locale)` on the real collation; AC-57 simultaneous requests on one key (unique-index race); AC-72 two workers on one delivery (row-lock exclusion, the locking read of `channel = ? and is_active = 1` as an index-range lock, lock order delivery then config); AC-108 the six indexes as the engine builds them and the unique hash index; AC-117 the engine's rejection of a signed/unsigned mismatch and `ON DELETE SET NULL`; the generated `active_channel` column; ULID column collation under the shared helper; `redispatch` under a real lock (AC-116 "re-tested under the row lock"); consumer redelivery through real Redis Streams; tie order of `orderBy('next_attempt_at')->orderBy('id')` (mutant P04); a real driver inside the lock (spec question 9). AC-2 with the network physically unavailable (environment property).

## Mutation testing

101 distinct mutants, run by a python driver that serves one mutated copy of one class ahead of Composer's autoloader through `pest --bootstrap`. A byte-identical control ran first through the same path (clean, "MUTANT LOADED" marker written); every run logged the marker; the driver parses only the Pest summary line, never the PHP startup warning. The tree was never edited, so there was nothing to restore; `git status` at the end shows only QA files.

| Group | Mutants | Result |
|---|---|---|
| Authorization first | M01 `Authorize` always passes; M02 create-config handler skips the check; M03 retry handler skips it | all killed (4 to 102 reds) |
| Idempotency | M04 same key with a different payload replays; N04 canonical key order dropped; N05 key length 101; P03 unique-index catch path replaced | all killed |
| Consent and eligibility | M05 marketing allowed with no opt-in; M06 opt-out ignored; M07 blocked/inactive customers get marketing; N14 consent consulted for employees; N15 employee/system rule dropped; N16 whitespace address counts as present; M31 attempt-time consent re-check skipped; M33 attempt-time recipient re-check skipped | all killed |
| Daily limit, rollover | M08 `>=` to `>`; M09 stale date not reset; N10 `sent_today` not incremented; N11 deferral not to next midnight; P12 `+1 day` instead of midnight | all killed |
| Backoff, max attempts | M10 exponent; M11 `>=` to `>`; N06 transient failure does not count the attempt; N07 `markFailed` never counts | all killed |
| State machine | M12 `sent` back to `queued`; M13 `failed` to `queued` without the manual flag; M14 in-app-only `delivered` rule removed; P13 non-queued delivery attempted | all killed |
| Masking | M15 domain not kept; M16 four digits not two; M17 log line carries the raw address; N27 log line carries the subject; N29 first `@` not last; P11 digits regex; N12 address not masked inside a stored driver error | all killed |
| Credentials, vault | M18 redaction removed; N13 longest-first order; S3 stored as plain JSON; S4 view returns the ciphertext; T1 same leak caught by the developer sentinel tests; T2 driver text not redacted; S1 bound 2000 to 2001 | all killed (S4 only after QA fixed a vacuous assertion of its own, see notes) |
| Template syntax and escaping | M19 subject escaped; M20 single quote not escaped; Q18 escaped twice; Q19 braces stripped from values (second pass); M24 anchors on the placeholder pattern; N31 stray `}}` after the last placeholder; N32 key regex `$` instead of `\z`; M21/M22/R22 bidi and line-separator ranges; M23 tab; R21 C1 controls left in | all killed |
| Variable rules | N22 impossible date; N23 over-18-digit integer; N24 user-info in a url; N25 NUL byte; Q20 render length off by one; N26 `//host` action url | all killed |
| Dispatcher due rule | M25 `dispatched < next` clause dropped; M26 `<=` to `<`; N20 `>` to `>=`; N21 lock re-test removed; P04 tie order on `id` | killed except P04 (stand-in cannot tell, engine-bound) |
| Retry | M27 `delivery_expired` check removed; N08 attempts not reset; P08 delete of an active config; P09 `already_inactive`; P14 inactive template | all killed |
| Cursor, page size | M28 cursor width; M29 limit max + 1; S7 limit 0; P05 `<` to `<=`; P06/P07 range ends; S2 20-digit cursor id, S6 cursor length | killed except S2 and S6 (equivalent: a second guard refuses the same input with the same code) |
| Customers contact lookup | M30 deleted customer reported live; N17 merge flag dropped; N18 lowercase id not folded; N19 select column order | killed except N19 (equivalent) |
| Pipeline | P01 malformed payload not acknowledged; P02 consumer group renamed; P15 request-time `channel_not_configured` removed; P16/P17/N34 attempt looks up the e-mail config or driver for every channel | killed except P16, P17, N34 survived the developer suite |

Tally: 101 mutants, 83 killed by the developer suite, 3 more killed only by QA tests (N34, P16, P17, now Q34, Q16, R17), 10 killed by QA tests written for the hostile cases (Q18 to Q20, R21, R22, S1, S3, S4, S5, S7), 5 unkillable (N19 equivalent, N33 equivalent on the stand-in, P04 engine-bound, S2 and S6 equivalent). 96 + 5 = 101.

Developer-flagged items:

- **(a) steps 6, 7 and 16 not run red-first.** Covered by mutation: rendering and templates (M19 to M24, N22 to N25, N29, N31, N32, Q18 to Q20, R21, R22), delivery rules (M05 to M11, M25, M26, N20, N21, P12) and the consumer and dispatcher (P01, P02, P04, N21): 32 mutants, all killed by the shipped tests except P04 (engine-bound). The claim holds.
- **(b) no source rule for a write to `channel_configs` from its own data class.** Confirmed: a planted handler doing `table('channel_configs')->update(['is_active' => true, 'credentials' => ...])` plus deletes on `notification_consents` and `notification_templates` is reported by none of the five scanners (all returned 0). Closed for three tables by the new host test `QaNotificationsTableDoorsTest` (the real tree names each in exactly one class; a planted second class is reported for each). `notifications` is not guarded: the bare word is also a module name in permission and audit literals, so the scanner cannot tell the table from prose.
- **(c) `NotificationsProvisioningSeedsNothingTest` never shown to fail.** Shown. A scratch copy of the test pointed `schema.tenant_migration_path` and `schema.catalogue_fixture` at a throwaway tree outside the repository (a copy of the 81 tenant migrations plus one extra migration inserting a template row, and a regenerated fixture). Planted: `rows after provisioning: {"notification_templates":1,...}`, red at `->and($counts['notification_templates'])->toBe(0)`. Same scratch config without the planted migration: `{"notification_templates":0,...}`, green (17 assertions). The scratch test and tree were deleted; no committed migration or fixture was touched.
- **(d) ranges and the 2000-character credential bound.** Read, not contradicted. `CREDENTIAL_MAX_VALUE = 2000` is a developer reading (the spec names none) and is pinned at 2000/2001 by QA (mutant S1). The settings ranges (`max_attempts` 1 to 20, back-off 1 to 86,400, batch 1 to 1,000, redispatch 1 to 86,400, retention 7 to 3,650, page sizes 1 to 1,000) match the spec where it speaks; `retention_days` and `purge_batch` are T-040b's and unused here. Shipped defaults 25 and 100 match AC-37. Note: `max_page_size` may legally be set to 1,000, above the spec's 100; only a deliberate configuration does it. The secret-word rule (`secret|password|token|key|credential`, case-insensitive substring) also refuses innocent names such as `monkey`; that is the spec's literal wording.
- **(e) replay pre-check is an unlocked read backed by the unique index.** The stand-in half is tested (a racing request that slips past the pre-check lands on the unique index and returns the holder) and is killed by mutant P03. The engine half is NOT VERIFIED.
- **(f) a retried delivery whose address snapshot was missing fails again.** Pinned by `Qa/QaNotificationsDefectsAndGapsTest`: failed `recipient_address_missing`, the shop records an address, an admin retries, the delivery goes `queued` with an outbox row, and the attempt fails again with the same code, attempts 0. Matches AC-67 and AC-79 as written, but a retry can never succeed for this failure; the operator must issue a new request with a new idempotency key. Worth a line in the owner-facing notes.

## Hostile inputs

All in the new QA files, each one asserting the stored or refused result rather than "no exception":

- Template injection: a value of `{{v}}`, `{{{v}}}`, `{{#v}}x{{/v}}`, `{{ v }}`, `}}` is stored literally in subject and body; one value cannot reveal another variable (`{{w}}` stays literal, `SECRET-W` appears only where `{{w}}` was written in the template).
- Escaping: `&lt;b&gt;` becomes `&amp;lt;b&amp;gt;` (once), `<script>` and quotes are escaped in the body and left alone in the subject.
- Header and line injection: `x\r\nBcc: a@b.test` gives subject `S xBcc: a@b.test` (no CR, LF, U+2028, U+2029); bidi overrides and isolates, tab, C1 control are removed or replaced.
- Oversize: sms 1,600 accepted and 1,601 refused, e-mail body over 20,000 and subject over 255 refused `rendered_too_long`, the escaped size counts (250 `<` per placeholder).
- Look-alike and shaped keys, locales, channel, category, recipient types and ids (trailing newline, Cyrillic a, full-width t, NUL, 81 and 80 characters, `en_GB`, `en-gb`, an address or SQL as an id, 25 and 27 character ids): 23 shapes refused with nothing written in `deliveries` or `outbox_events`.
- Cross-tenant: a tenant A customer in tenant B is `recipient_not_found` and writes nothing in either tenant; consent for a foreign customer is refused.
- Secrets: settings keys `API_KEY`, `Password`, `tokenizer`, `credential_ref`, `client_secret` refused; credentials never in the stored column in clear, never in get, list, audit (before and after rotation), refusal message and context; both raw and JSON-escaped ciphertext checked.
- Forged cursors: 21 shapes (empty, integer, array, bad characters, base64 of text and of an object, two parts, SQL fragment, leading zero, `0`, negative, 20 digits, beyond int64, exponent, nested, over 1,024) all `cursor_invalid`; a three-part template cursor of the wrong width is refused; page sizes 0, -1, 101, "25", 25.0, true, an array and PHP_INT_MAX refused on all four lists.
- Sender and address: CR/LF, display name, comma list, trailing newline, leading space, 192 characters, empty; sms control character and 51 characters.
- URL variables: 17 shapes (javascript, data, http, `//host`, relative, user-info and the `@` trick, no host, space, newline, tab, no-break space, upper-case scheme, 501 characters).

## Defects

None.

## Rulings and risks for the lead (not defects)

- **RULING-1 (AC-56, minor).** An in-app request that omits `priority`, replayed with an explicit `normal`, is refused `idempotency_key_conflict` although both store the same outcome. The spec says the payload hash is over "a canonical normalised form", and an omitted locale against `en` is normalised (and tested) while an omitted priority is not. Whether `PayloadHash` should map null to `normal` is a lead call. Pinned by `Qa/QaNotificationsDefectsAndGapsTest` ("RULING-1"), green today; if the lead rules it a defect the fix is one line in `PayloadHash::of` and the test flips.
- **RISK-1 (latent, minor, no AC).** The address snapshot is taken verbatim from the customer record and never checked. The customers module only trims, so an e-mail of `x@b.test\r\nBcc: z` is stored on the delivery and passed to the driver. With the `log` driver it is harmless to the message, but `Masking::address` keeps everything after the last `@`, so the logged "masked" recipient was measured as `x***@b.test\r\nBcc: z` (CR/LF and the injected text in the log context). Before any real driver ships the snapshot step should refuse or fail such an address (suggested `recipient_address_missing` or a new code), and `Masking` should drop control characters. No test pins this; no AC covers it.
- **Gap closed, not a defect.** No developer test attempted an sms, whatsapp or push delivery (every attempt test uses e-mail), so three mutants that routed every channel through the e-mail config or the e-mail driver survived. `Qa/QaNotificationsDefectsAndGapsTest` now attempts all three through their own config and the log driver built for that channel (one log line, `channel` = the delivery's), and fails an sms delivery whose own channel is inactive while e-mail is active.
- **PlainText scope.** The removal set is exactly the spec's: control characters, U+2028/9, U+202A..E, U+2066..9. U+200E/U+200F (direction marks), U+061C, zero-width characters and U+FEFF are not removed. Per spec; noted for a future hardening row.
- **Pest trap found in my own first draft.** `expect($x)->not->toContain($needle, 'message')` passes unless BOTH arguments are present (the message is treated as a second needle), so a message argument makes a leak check vacuous. Mutant S4 survived because of it until fixed. The shipped developer tests have no such use (checked by grep).
- **No scheduler (FP-319).** Retries, deferrals and lost-event recovery fire only when `notifications:dispatch-due` is run by hand (Assumption 9).
- The tests in `Qa/` spawn no child process, so none needs registering in the toolchain group registry.

## Files created by QA

- `packages/notifications/tests/Qa/QaNotificationsHostileRequestTest.php` (request boundary: injection, escaping, shapes, urls, oversize, cross-tenant)
- `packages/notifications/tests/Qa/QaNotificationsHostileAdminTest.php` (config, credentials, forged cursors, page sizes, consent)
- `packages/notifications/tests/Qa/QaNotificationsDefectsAndGapsTest.php` (RULING-1 characterisation, non-e-mail attempts, item (f))
- `modules/host/tests/Feature/QaNotificationsTableDoorsTest.php` (one door per notification table)
- This report.

Scratch (not in the repository, kept in the session scratchpad): the mutation driver, bootstrap and the seven mutant lists. A throwaway tree on `D:\Flexiata\t040q_scratch` (migrations copy and a planted insert) was created and deleted; no scratch test file remains in the tree.

## History

Run 1: PASS (0 defects; RULING-1 and RISK-1 raised for the lead; gate 10 baseline failures / 5573 warnings / 1715 passed, 1630.71 s).

---

# Round 2: review-fix commit `9601faf` (diff `5904a99..9601faf`)

## Verdict: FAIL

1 defect (BUG-1, minor in nature, but it turns the lint step of the gate red). Every behavioural fix held: 38 mutants over the fixes, all killed (5 of them only by QA tests added this round); no regression; the Pest suite shows only the 10 baseline failures.

### Defects

BUG-1 | AC-110 | failing step: `composer lint` (Pint `--test`) | expected: lint passes, no new gate failure | actual: `{"tool":"pint","result":"fail"}` for three files of the fix commit:
- `packages/notifications/src/Channels/ChannelConfigDraft.php` (fixers braces_position, single_line_empty_body, no_extra_blank_lines, ordered_imports);
- `packages/notifications/src/Channels/CredentialVault.php` (the same four plus unary_operator_spaces, not_operator_with_successor_space);
- `packages/notifications/tests/Features/AttemptDelivery/AttemptDeliveryTest.php` (class_definition, braces_position, ordered_imports; the new W-5 trace test's anonymous classes).

Cause: the S-1 change put `use SensitiveParameter;` ahead of the `Flexipos\...` imports, and the W-5 test is not in Pint's layout. Severity minor (formatting only), gate-blocking. Fix: `composer lint:fix` on those three files. QA did not fix it (production source and the developer's test are not QA's). Reproduced twice (in the gate, and alone with `pint --test ../../packages`: the same three files, none of QA's).

### Gate (one closing run, one PHP tool at a time, throwaway key checked against the base64 pattern, no `.env`)

| Step | Result |
|---|---|
| `composer lint` | **FAIL**, BUG-1 (three files, none of them QA's) |
| `phpstan clear-result-cache` then `composer stan` | `[OK] No errors` |
| `composer deptrac` | exit 0 |
| `composer test` (full, background) | **10 failed, 5610 warnings, 1748 passed (41367 assertions), 2556.90 s** (round 1: 10 / 5573 / 1715, 1630.71 s; the machine was slower this time, the package-only run took 602 s against 81 s) |

The 10 failures are the same as round 1: the 9 env-only child-Pest cases (HostTestSuiteCollection, ModuleMakeAtomicGeneration, QaGeneratedModuleTestDiscovery, QaHostSuiteCollectionProof x2, QaModuleConnectionRemoval, QaRegenerationGuard x2, QaTestSuiteIsolation) and `QaVocabularyRenameSweepTest` with exactly its 2 baseline hits (a T-026 developer memory note line 43 and `frontend/package-lock.json:2371`). No new failure, no load flake, no `config:cache` timeout. Targeted before the gate: `packages/notifications/tests` plus the table-doors host test, 766 passed, 862 warnings, 0 failed.

No production file changed: `git status` after all mutation work shows none, and `diff -rq` of the `notifications` and `customers` source trees against copies saved before the first mutant is identical. Mutants were served from copies ahead of the autoloader, never written into the tree.

### QA cases flipped or added

- Flipped: `Qa/QaNotificationsDefectsAndGapsTest` "RULING-1 (fixed)": an in-app replay naming `normal` after an omitted priority returns the same delivery, `replayed = true`, one row; naming `high` is still `idempotency_key_conflict`. No other round-1 QA case pinned old behaviour (the hostile-request, hostile-admin and table-doors cases passed unchanged on the new tip). Round 1 had no RISK-1 test, only a probe.
- New `Qa/QaNotificationsRound2Test.php` (15 cases): W-2 end to end (an unreadable channel is failed once with `delivery_corrupt`, attempts 0, no stored value in `error`; the sweep re-emits it once before and never after); W-7 (a secret-shaped credential key name appears nowhere in message, context, field or trace; the context is exactly count and declared names); S-3 (seven shapes: CR LF, bare LF, NUL, DEL, C1, tab, invalid UTF-8 give failed `recipient_address_invalid`, recipient null, attempts 0, no outbox row, and a replay returns the same receipt); masking of invalid UTF-8 with CR/LF/NUL; the S-4 and S-2 characterisations below.
- No new test spawns a child process, so nothing to register in `toolchainGroupFiles()`.

### Mutation (38 distinct, none equivalent)

| Fix | Mutants | Result |
|---|---|---|
| W-1 limits read before the driver | W1a read moved back after the driver call; W1b `all()` instead of `retryLimits()`; W1c cap-below-base check removed | all killed by the developer suite |
| W-2 corrupt rows | W2a, W2b, W2c each null-check removed (channel, recipient type, category); W2d the `LogicException` catch narrowed; W2e wrong error code; W2f the fixed channel dropped from the move; W2g the `markCorrupt` call removed | W2a to W2f killed by the developer suite; W2g killed by QA's end-to-end case |
| W-5 lock order | W5a delivery lock taken only after the driver (unlocked read first); W5b config lock replaced by an unlocked read; W5c config lock taken after the driver | all killed by the trace test (the mutant the developer had not run) |
| W-7 | W7a and W7c caller key names back in the context; W7b back in the message | all killed (W7c by QA's case) |
| S-3 address | S3a detection off; S3b invalid UTF-8 slips; S3c address still stored; S3d wrong reason; S3e byte pass of Masking off; S3f Unicode pass off; S3g only C0 controls detected | S3a, S3c, S3d, S3f, S3g killed by the developer suite; **S3b and S3e survived it** and are killed by QA's invalid-UTF-8 cases |
| S-5 | S5 unknown consent status read as "no row" | killed |
| S-2 | S2a, S2b range ends; S2c U+061C; S2d U+FEFF removed; S2e range widened to U+2010 | all killed (S2e by QA's neighbour check) |
| S-4 | S4a to S4f each of `pass`, `pwd`, `auth`, `bearer`, `sid`, `api` removed | all killed |
| RULING-1 | R1a fix reverted; R1b default applied to every channel | both killed. For a non-in_app channel an omitted priority is the only legal value, so the hash cannot differ; R1b is caught through the developer's e-mail request test |
| W-4, S-1 | W4 `withoutOverlapping(10)` back to the default; S1 `#[SensitiveParameter]` removed from `seal` | both killed |

Tally: 38 mutants, 33 killed by the developer suite, 5 killed only by QA tests (S3b, S3e survived the developer suite; W2g, W7c, S2e were added with QA's cases). Not mutated: W-3 (docblocks and two nested-transaction characterisation tests; read, they pass) and S-6 (a UTC assertion; read).

### Probes (reported, none a defect)

- **RISK, S-4 false positives.** Confirmed by running (pinned in `Qa/QaNotificationsRound2Test`). Refused with `secret_in_settings` although innocent: `capital`, `author`, `bypass`, `rapid`, `inside`, `passenger`, `compass`, `passport`, `residence`, `consider`, `sidebar`, `monkey`, `keyboard`, `apiary`, `therapist`, `authority`, `sid`, `api_version`, `Auth_mode`, `password_hint` (20 of 20 tried). Accepted: `region`, `retries`, `dry_run`, `timeout`, `locale`, `sender_name`, `reply_to`, `language`, `brand`, `currency`, `mode`, `endpoint`, `host`, `port`, `sandbox`, `priority` (16 of 16). The match is a case-insensitive substring; the owner renames the key.
- **RISK, `secret_in_settings` context.** A secret VALUE never lands in message, field or context (checked with a sentinel value). The offending KEY names do: `context = ['keys' => [...]]`. A secret pasted as a key name that also contains one of the words is echoed back verbatim (pinned); the wider list makes that slightly more likely. W-7 closed the same path for credential keys but not for settings keys. Suggest the same treatment (a count, not the names).
- **Report only, S-2.** U+200D is stripped from plain-text output (an e-mail subject, sms, whatsapp, push, an in-app title and body), so a three-person ZWJ family emoji becomes three separate emoji. The neighbours U+200A, U+2010, U+061B, U+061D, U+FEFE and U+FF00 stay. An e-mail body is only HTML-escaped and keeps the joiner.
- **RISK, S-3 stops at control characters.** An address such as a display name plus a comma list, a string with no at sign, or one with an inner space is still queued as given (pinned). Syntax validation of the snapshot is still not done; harmless with `log` and `null`, to settle before a real driver.
- **Not an issue.** A `delivery_corrupt` row can be retried by hand: the retry queues it and the next attempt fails it at once with attempts 0, so there is no loop.

### NOT VERIFIED in round 2 (ENGINE_HOLD, nothing connected)

All round-1 engine items remain (AC-17, AC-57 and AC-72 races, the unique-index and collation clauses, `SET NULL`, the generated `active_channel` column, real Redis redelivery, the tie order of `orderBy('id')`). W-5 proves the order of calls on the stand-in through a recording subclass, not InnoDB lock acquisition. New: the retry-once on a real `DeadlockException` (W-3 characterises it with a thrown exception, not an engine deadlock); `withoutOverlapping(10)` against a real cache lock store; the `delivery_corrupt` write committing under real engine transaction semantics (the lead-accepted deviation: it relies on the handler returning, not throwing).

## History (round 2)

Run 2: PASS -> FAIL (BUG-1, lint on three files of `9601faf`; every behavioural fix verified; gate otherwise at the baseline).
