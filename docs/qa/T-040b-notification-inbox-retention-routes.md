# QA Report: T-040b (notification inbox, retention purge, owed delivery column, 22 routes)

Scope: `79a81a7..HEAD` (`decac27`, `a406e11`, docs commit). Worktree branch `ai/T-040-notification-channels`. Spec B1 to B17, plan corrections C-1 to C-32 and the lead rulings (expired rows are deleted by a later run, never the one that expired them; bare `not_found`; envelope errors; no status rule in DeliveryLinks; no refusal context over HTTP; unreadable channel or status on retry is `delivery_corrupt`).

## Verdict: PASS (conditional on one minor ruling)

No criterion fails and no existing test is red beyond the expected baseline. One minor defect (BUG-1) sits on the literal wording of B13 ("every refusal names the field"); it follows from the lead's "no refusal context over HTTP" ruling, so it needs a decision, not necessarily a fix. If the lead reads B13 strictly, this report becomes FAIL until BUG-1 is fixed. Everything engine-bound is NOT VERIFIED (ENGINE_HOLD), listed below.

## Acceptance criteria coverage

Developer tests (D) and QA tests (Q). Q files: `modules/host/tests/Feature/QaNotificationsInboxHttpHostileTest.php` (QH), `modules/host/tests/Feature/QaNotificationsT040bContractsTest.php` (QC), `packages/notifications/tests/Qa/QaNotificationsT040bPurgeTest.php` (QP).

| AC | Test(s) | Result |
|----|---------|--------|
| B1 inbox list, own rows only, paging 25/100, `unread`, `unread_total`, other's id `not_found`, no key `not_permitted` | D `ListMyNotificationsTest` (own rows, keyset ties, page sizes, filter, total, cursor, authz); D `NotificationsRoutesTest` B1; Q QH IDOR as the owner holding every key (list, 3 id spellings, forged foreign cursor), 16 malformed page sizes on inbox and delivery list, 10 bad `unread` values, 7 bad cursors incl. a 60,000-char one, 1 and 100 accepted | PASS |
| B2 mark read once, no audit, mark-all own unread only with count | D `MarkNotificationReadTest`, `MarkAllNotificationsReadTest`, routes; Q QH (IDOR leaves victim rows byte-identical and audit count unchanged; read-all re-stamps nothing already read; second mark keeps first `read_at`; body naming another employee changes nothing) | PASS |
| B3 in-app rows never purged, link nulled | D `PurgeDeliveriesTest` (in-app row survives, link null); Q QP (tenant isolation keeps in-app rows) | PASS (FK behaviour on stand-in only) |
| B4 retention 7 to 3,650, batches, expire then delete, audit once, empty run, command, `--tenant`, one tenant's failure | D `PurgeDeliveriesTest` (5 terminal statuses, boundary, expire, same-run exclusion, batches, unknown status, bad settings, command output, failing tenant, 7 and 3,650); Q QP (queued boundary at the cutoff and 1 ms older, batch sizes 1/2/3/7/500 for the expire phase, three-run lifecycle, tenant isolation, `--tenant=*` literal, no-option fleet sweep) | PASS |
| B5 both FKs `ON DELETE SET NULL` | D stand-in cases in `PurgeDeliveriesTest`, `OwedDeliveryColumnMigrationsTest`; engine file `NotificationsSchemaEngineTest` | stand-in PASS; engine NOT VERIFIED |
| B6 expand migration `004006` | D `OwedDeliveryColumnMigrationsTest` (nullable, no default, index, existing rows null); Q QC (catalogue 82 is `expand`, non-destructive; `.env.example` = 83 = catalogue top; gapless 1..83) | PASS |
| B7 contract migration `004007`, pre-check count never id, never combined | D `OwedDeliveryColumnMigrationsTest` (orphan pre-check, retry-safe re-run, one key, SourceRules, mutation S1); Q QC (83 is `contract`, sorts last) | PASS; engine half NOT VERIFIED |
| B8 both columns unsigned | D `OwedDeliveryColumnMigrationsTest` declaration check | PASS; engine rejection NOT VERIFIED |
| B9 `delivery_id` validation, customer and channel checks, `delivery_not_found`, audit row carries it | D `LogCustomerCommunicationTest` B9 cases (link, 3 refusals, inbound refused, 6 bad types, customer before link); D `NotificationsDeliveryLinksTest` | PASS |
| B10 two communications, one delivery | D `OwedDeliveryColumnMigrationsTest` (no unique), `LogCustomerCommunicationTest` | PASS |
| B11 merge keeps `delivery_id` | D `MergeCustomersKeepsDeliveryIdTest` | PASS |
| B12 no automatic communication on `sent` | D `NotificationsDeliveryLinksTest` B12 | PASS |
| B13 token + exactly one permission on 22 routes, body-only input, wire codes, no send, no template delete, sentinel over HTTP, sweeps extended, OpenAPI | D `NotificationsRoutesTest` (22 routes, 401 on all, 403 on all, envelopes), `QaNotificationsNoSendRouteTest`, `NotificationsErrorCodesTest`, sentinel over HTTP, the five sweeps; Q QH (types and arrays in body, 6 raw non-object bodies, 13 wrong-typed config bodies, 14 bad delivery ids on get and retry, hostile filters, id-of-the-wrong-kind 404, credential against the REAL application log, audit table and every response); Q QC (committed OpenAPI holds exactly 22 operations behind bearer auth, none a send, no template delete; every one of the refusal cases is declared once as `notifications.<value>` with the status derived from plan rule C-23, not copied from the production `match`) | PASS, except BUG-1 |
| B14 `DeliveryLinks` | D `NotificationsDeliveryLinksTest` (outside a transaction, shared lock, three refusals, channel map, case-insensitive ids) | PASS; real lock NOT VERIFIED |
| B15 only the allowed customers edits | D (plan C-19 and the lead-accepted third edit), full customers suite inside the gate | PASS |
| B16 audit action `notifications_deliveries_purged` | D `PurgeDeliveriesTest`, provider test (13 actions); Q QP (audit holds counts and cutoff, never subject, body or recipient; one row per run that changed something) | PASS |
| B17 docs and gate | `docs/database.md` 6.9 edited by `architect`; gate below | see gate |

## Test run summary

Commands (from `modules/host`, throwaway `APP_KEY` in the process environment, outputs in the session scratchpad as `t040b-qa-*`):

- `composer lint`: `{"tool":"pint","result":"passed"}` (rc 0).
- `vendor/bin/phpstan clear-result-cache` then `composer stan`: the first run was **red on two of my own new files** (dataset shape `array{1, 100}`); fixed in the QA files, cache cleared, re-run: `[OK] No errors`.
- `composer deptrac`: Violations 0, Skipped 0, Errors 0, Warnings 0 (rc 0).
- `composer test` (full Pest, one run, 1,638 s test step, 1,760 s whole gate): **10 failed, 5,952 warnings (DB-backed passes print as warnings), 1,749 passed, 45,688 assertions.** The 10 failures are exactly the expected non-defects: 9 env-only child-Pest cases (HostTestSuiteCollectionTest, ModuleMakeAtomicGenerationTest, QaGeneratedModuleTestDiscoveryTest, QaHostSuiteCollectionProofTest x2, QaModuleConnectionRemovalTest, QaRegenerationGuardTest x2, QaTestSuiteIsolationTest) and `QaVocabularyRenameSweepTest` with exactly 2 hits (an old developer memory note line 43 and `frontend/package-lock.json:2371`). No `config:cache` timeout occurred.
- After fixing the two datasets: `QaNotificationsInboxHttpHostileTest`, `QaNotificationsT040bContractsTest`, `QaNotificationsT040bPurgeTest`, `QaNotificationsSourceRulesTest`, `QaNotificationsScopeGuardTest`, `ToolchainGroupCoverageTest`: 206 passed (warnings), 0 failed, 1,709 assertions. The full Pest run above executed the pre-fix dataset shape of the two files (same cases, same count; only the data-set labels differ).
- None of my new files spawns a child process, so none is registered in `toolchainGroupFiles()`.

QA tests added: 95 (QH) + 4 (QC) + 10 (QP) = 109 cases, all green.

## Defects

### BUG-1 (minor, ruling needed) | B13 | pinned by `QaNotificationsInboxHttpHostileTest.php` ("BUG-1 (characterisation, ruling needed)")
- Steps: `POST /api/v1/notifications/channel-configs` with `{"channel":"email","provider":"log","is_admin":true}` and an owner token.
- Expected (B13: "every refusal names the field and a stable code"): `errors[0].field` names the offending key.
- Actual: 422, `notifications.validation`, `field: null`, detail "Validation." The package knows the keys (`context.fields`), but the lead's "no refusal context over HTTP" ruling drops them, so the client cannot tell which key was refused. All 13 wrong-type cases do name their field.
- Suspected location: `modules/host/app/Http/Responses/NotificationsRefusals.php` (only `$refused->field` is passed on; for an unknown-key refusal the field is null and the names live in `context['fields']`).
- The test pins today's behaviour so the gate stays honest; flip its `->toBeNull()` to the first unknown key when ruled.

No other defect. Observations (not defects, no test fails):
- O-1. The framework trims surrounding whitespace and control bytes from query values before the controller, so `limit=%205`, `5%20`, `5%0A`, `5%00` are accepted as 5. Pinned as a characterisation (honoured as exactly 5, not clamped or defaulted). Inner whitespace is refused.
- O-2. The spec text says `--tenant=*`; as built (C-6) the option is a repeatable array and a literal `*` is an unknown tenant id (exit 1, named in the output). Pinned in QP. Documentation only.
- O-3. (Superseded in Round 2 by S-1.) Round 1: 19-digit ids above int64 were 404 because the cast saturates. Now every digit string above the integer maximum is 422 `validation` naming `delivery_id`; the maximum itself is 404; none is a 500.
- O-4. The purge treats `sent` as terminal and deletable, as B4 states.

## Mutation testing

Method: each mutant applied to production in place by a driver, the targeted suites run, the file restored byte-for-byte (driver compares bytes; every record `restored: true`), and `git status` checked at the end: **no production file differs from HEAD** (only the three new QA files are untracked, plus the pre-existing memory-note changes). Phase 1 ran developer tests only; phase 2 re-ran selected mutants against QA tests only.

| Id | Mutant | Dev tests | QA tests |
|----|--------|-----------|----------|
| M01 | inbox `own()` loses the actor filter | killed | killed |
| M02 | mark-all loses `read_at IS NULL` | killed | killed (new read-all case) |
| M03 | unread total counts read rows | killed | survives QA-only (killed by dev) |
| M04 | keyset `<` to `<=` | killed | n/a |
| M05 | keyset tie `id <` to `>` | killed | n/a |
| M06 | unread filter inverted | killed | n/a |
| M07 | mark-read ignores already-read | killed | killed |
| M08 | `not_found` becomes `not_permitted` | killed | killed |
| M09 | purge delete boundary `<` to `<=` | killed | survives QA-only (killed by dev) |
| M10 | **expire boundary `<` to `<=`** | **SURVIVED** | **killed (QP queued boundary)** |
| M11 | same-run exclusion `updated_at <` to `<=` | killed | killed |
| M11b | same-run exclusion removed | killed | n/a |
| M12 | `queued` added to the purgeable list | killed | survives QA-only (killed by dev) |
| M13 | `bounced` dropped from the purgeable list | killed | n/a |
| M14 | expire selects every status | killed | killed |
| M15 | audit written on an empty run | killed | killed |
| M16 | audit-on-failure catch emptied | killed | n/a |
| M17 | audit `deleted` count zeroed | killed | survives QA-only (killed by dev) |
| M18 | delete phase uses a far-future `$now` | killed | n/a |
| M19 | `deletePurgeable` loses its status guard | killed | n/a |
| M20 | DeliveryLinks transaction check removed | killed | n/a |
| M21 | DeliveryLinks customer-id check removed | killed | n/a |
| M22 | DeliveryLinks recipient-type check removed | killed | n/a |
| M23 | DeliveryLinks channel check removed | killed | n/a |
| M24 | channel map whatsapp to sms | killed | n/a |
| M25 | inbound-with-delivery check removed | killed | n/a |
| M26 | explicit null treated as invalid | killed | n/a |
| M27 | `delivery_id >= 1` check dropped | killed | n/a |
| M28 | read-all route holds the wrong permission | killed | survives QA-only (killed by dev) |
| M29 | retry route holds the wrong permission | killed | n/a |
| M30 | URL integer regex accepts `0` and leading zeros | killed | killed |
| M31 | `unread=0` converted to true | killed | survives QA-only (killed by dev) |
| M32 | `not_found` mapped to 403 | killed | killed (QC status table) |
| M33 | list authorizes the wrong key | killed | killed |
| M34 | cursor `created_at` shape check bypassed | killed | survives QA-only (killed by dev) |
| M35 | migration pre-check disabled | killed | n/a |
| M36 | migration `hasKey()` re-run guard removed | killed | n/a |
| M37 | `nullOnDelete` to `cascadeOnDelete` | killed | n/a |
| M38 | a `POST /send-now` route added | killed | killed |
| M39 | a template DELETE route added | killed | n/a |
| P1 | planted file: `table('deliveries')->delete()` under `packages/notifications/src` | `QaNotificationsSourceRulesTest` red (two rules) | n/a |
| P2 | planted file in `packages/customers/src` importing a notifications class | `QaNotificationsSourceRulesTest` red (C-30 rule) | n/a |

Result: 40 mutants and 2 planted files, **39 mutants and both plants killed by the developer suite, 1 survivor (M10) killed by a new QA test**. No survivor remains. Equivalent mutants on the stand-in: none claimed. The status-guard in `deletePurgeable` (M19) is killed on the stand-in; its race value (a status changing between the locked select and the delete) is engine-only.

Note on M10: the developer pinned the cutoff boundary for terminal rows only. A queued row created exactly at the cutoff was never tested, so expiring one that is not yet older than the period went unnoticed.

## Regression risks / notes

- Route caching (`RouteCachingTest`, toolchain group) ran inside the full gate and passed; the 22 routes survive the cache.
- The status of a thrown `ValueError` on retry (C-32) no longer exists: the `delivery_corrupt` 409 holds for an unreadable channel or status (developer test, routes file).
- New host tests that name notification tables did not trip the source scanners (`QaNotificationsSourceRulesTest`, `QaNotificationsScopeGuardTest`, `ToolchainGroupCoverageTest` green after adding them).
- Developer-suite strength: 39 of 40 mutants died in the existing suite. Future QA effort is better spent on boundary values of the second phase of a two-phase operation.

## NOT VERIFIED (ENGINE_HOLD: no real MySQL or MariaDB was contacted; every test ran on the SQLite stand-in)

1. B5: `ON DELETE SET NULL` on `customer_communications.delivery_id` and `notifications.delivery_id` on a real engine (stand-in cases pass; `NotificationsSchemaEngineTest` skips under the hold).
2. B7: the foreign key itself on a real engine, and the engine's rejection of a signed or ULID mismatch (B8; only the declaration check ran).
3. B14 and B9: the shared lock (`LOCK IN SHARE MODE`) really making a concurrent purge wait; only the compiled SQL is asserted on the stand-in.
4. B4: `FOR UPDATE` row locking of the purge batches, and behaviour under concurrent purge runs.
5. B6: expand-step behaviour on a large real `customer_communications` table (no table rewrite, index build time).
6. Collation-dependent behaviour of the ULID comparisons in the inbox (case folding relies on `strtoupper` in the handler; the stand-in compares bytes).
7. Real mail, SMS and third-party calls: none made, none possible.


## Round 2: review fix round (`fa601b9..4fc3c97`)

### Verdict: FAIL (one minor defect, BUG-2, in a developer test file)

Every fix verified; BUG-1 is closed as ruled. The only red is that the vocabulary sweep reports 3 hits instead of the baseline 2.

### Ruled, not a defect: BUG-1
An unknown body key answers 422 `notifications.validation` with `field: null`; caller-supplied key names are never echoed back (lead ruling, logged as a decision). My characterisation case is renamed accordingly and stays green.

### Defects
BUG-2 (minor) | sweep | failing test: `modules/host/tests/Feature/QaVocabularyRenameSweepTest.php` ("has no file whose name or contents carries the old vocabulary") | expected exactly 2 baseline hits (an old developer memory note line 43, `frontend/package-lock.json:2371`) | actual 3: the new hit is `modules/host/tests/Feature/QaNotificationsNoSendRouteTest.php:223` (the `$servicePath` assignment, flagged as the former singular path helper), introduced by commit `4fc3c97` (S-4). Fix: rename the variable in that file (a developer file; not touched by QA). The failure count stays 10 because the sweep was already a baseline failure, so a count comparison would hide it.

### Fix verification
- S-1: digit strings above the integer maximum (`9223372036854775808`, `9999999999999999999`) now 422 `notifications.validation` naming `delivery_id` on get and retry; `9223372036854775807` stays 404. Dataset rows and test title updated; the earlier observation about 404 for those is superseded.
- W-1, S-2: my purge tests (batch sizes 1/2/3/7/500, three-run lifecycle, queued boundary, tenant isolation) hold unchanged with the new order and per-status delete.
- Mutants (production edited in place, restored byte-for-byte, `git status` shows no production change):

| Id | Mutant | Result |
|----|--------|--------|
| R1 | expire select ordered by id only | killed |
| R2 | per-status delete select ordered by id only | killed |
| R2b | per-status delete select drops the id tie-break | killed |
| R3 | per-status limit uses the whole batch instead of the room left (merge exceeds the batch) | killed |
| R4 | first status dropped from the per-status loop | killed |
| R4b | last status dropped from the per-status loop | killed |
| R5 | expire select no longer filters on `queued` (non-queued row selected) | killed (31 failures) |
| R6 | S-1 round-trip check removed | killed |
| S-3 | counts leaking across tenants | not mutated: no practical one-line mutant; covered by value in the sweep, which asserts each tenant sees only its own counts |

### Gate (final tree, run after every edit)
- `composer lint` passed; phpstan after `clear-result-cache`: `[OK] No errors`; deptrac 0 violations.
- Targeted runs (`packages/notifications/tests`, `packages/customers/tests`, host `Notifications*`, `QaNotifications*`, cross-tenant sweep, access surface, guard isolation, owed-column migrations, toolchain coverage, vocabulary sweep): 767 passed, 1 failed (the sweep, BUG-2).
- Full Pest: 10 failed, 5,963 warnings, 1,749 passed, 45,853 assertions, 1,555 s. The 10 are the same 9 env-only child-Pest cases plus the vocabulary sweep (3 hits, BUG-2).

### NOT VERIFIED (additions)
- W-1: the actual index plan (the `(status, created_at)` range scan stopping at `LIMIT`) and the lock footprint of the purge selects on a real engine; the held engine case was never run.
- Everything in the Run 1 list.

History: Run 1: PASS (conditional) -> Run 2: FAIL (BUG-2, vocabulary sweep 3 hits).
