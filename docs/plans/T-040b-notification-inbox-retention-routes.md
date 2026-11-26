# Plan: T-040b Notification inbox, retention purge, owed delivery column and HTTP routes

Spec: `docs/specs/T-040b-notification-inbox-retention-routes.md` (B1 to B17). Decisions: `docs/decisions/T-040b-notification-inbox-retention-routes.md` (D-1 to D-7) and T-040's (D-1 to D-78). Base steps: `docs/plans/T-040-notification-channels.md` section 6, PART 2, steps 22 to 28. **This file supersedes that PART 2 wherever the two differ**: the chunking (there F, G, H; here F and G) and every correction in section 1 below. Branch `ai/T-040-notification-channels`, after T-040 part 1 closed at `4cc88f8`.

## Approach summary

Same design as the T-040 plan, PART 2, reconciled with the code as it stands after the review fix round (`9601faf`, `4cc88f8`). Three inbox slices read and mark the actor's own `notifications` rows through a new rows class. The purge expires stale queued deliveries and deletes old terminal ones, with every status change and every delete going through `DeliveryWriter`. Two migrations follow the `003009`/`003010` pair: `004006` adds `customer_communications.delivery_id` (expand, catalogue version 82), and `004007` adds its `ON DELETE SET NULL` key (contract, version 83). The published `DeliveryLinks` contract lets `LogCustomerCommunication` check a delivery under a shared lock without reading `deliveries`. Then come 22 tenant routes on the T-021 envelope (`ApiResponse`, with the provider declaring every reason code through `DeclaresErrorCodes`), invokable host controllers, and the six route sweeps extended. T-040's no-route test is replaced by a no-send-route test. Nothing sends a real message, and no new dependency is added.

## Alternatives rejected

- Delete in `PurgeDeliveriesHandler` (the T-040 plan's wording): the built writer rule forbids any write verb, `delete` included, in a file other than `DeliveryWriter` that names `deliveries` (C-1).
- The organization-style refusal mapper (`OrganizationRefusals`, bare `{"error": ...}` bodies): `docs/architecture.md` (as built, T-021) says new module code uses `ApiResponse` and `DeclaresErrorCodes`; the old shape waits for FP-369 (Q-2).
- A route constraint (`whereNumber`) on `{delivery}`: the router would answer 404 before the token middleware and the handler, so the authorization order and the named refusal would not be tested (C-25).

## 1. Build-time corrections before coding (2026-11-26)

Measured against the tree at `79a81a7`. Each item says what the T-040 plan's PART 2 text gets wrong or leaves out, and what to build instead. Spec ambiguities are in "Questions"; the plan builds the recommended answer, so none of them blocks a step.

### Chunk F (steps 22 to 24)

- **C-1. The purge deletes through `DeliveryWriter`, not in its handler.** `notifScanDeliveriesWriter` (`modules/host/tests/Support/notifications-source-scanner.php:205`) reports any file other than `DeliveryWriter` that names `deliveries` and calls a write verb, and `delete` is one of those verbs. Add `DeliveryWriter::deletePurgeable(list<int> $ids): int`. Step 24's "one deleter" rule therefore becomes: on `deliveries`, `delete(` appears only in `DeliveryWriter`, only inside `deletePurgeable`, and `deletePurgeable` has no caller under `src/` except `PurgeDeliveriesHandler`. This follows the shape of the `recordProviderOutcome` caller rule. `notifScanDeliveriesDelete` and its "writer deleting" control change accordingly: a delete in the writer outside that method is still reported.
- **C-2. Expiry has its own writer method, with a fixed channel.** Add `DeliveryWriter::markExpired(object $row, CarbonImmutable $now)`. It moves `queued` to `failed`, sets `error_code = expired` and `error = null`, counts no attempt, and passes the fixed channel exactly as `markCorrupt` does (`DeliveryWriter.php:157`). `markFailed` would call `Channel::from()` on the stored value, so one queued row with an unreadable channel would throw `ValueError` and fail the tenant's whole purge.
- **C-3. "Purged next cycle" (T-040 D-30) and the order of B4's two phases.** An expired row's `created_at` is already older than the cutoff. Read literally, B4's second phase would therefore delete the rows its first phase has just expired, and D-30 says it must not. The whole run uses one clock value, `$now`. The delete phase selects terminal rows older than the cutoff but skips rows that have `error_code = expired` and `updated_at >= $now`, so they are deleted by the next run. Q-1.
- **C-4. Rows the fix round introduced.** A `delivery_corrupt` row, a `recipient_address_invalid` row and a `recipient_address_missing` row are all `failed`, which is terminal, so they are deleted on age like any other failed row. Their recipient may be empty, which the purge never reads. The purge selects **ids only** and never decodes `status`, `channel` or `category` from the rows it deletes. A row whose `status` holds a value this code does not know is matched by neither phase, so it is never expired and never deleted. This is a stated limit, not a defect. The test seeds one such row and asserts it survives.
- **C-5. Settings.** The purge reads only `retention_days` and `purge_batch`, each with `NotificationsSettings::int()`, before the first tenant is entered, as `notifications:dispatch-due` does. It never calls `all()`, so an unrelated invalid setting does not stop it (the W-1 lesson). Both keys and their ranges already exist (D-59: 7 to 3,650 and 1 to 5,000; the defaults 90 and 500 are in `config/notifications.php`), so no config change is needed.
- **C-6. `--tenant`.** Use dispatch-due's signature, `{--tenant=* : ...}`. With no option the command visits the whole serving fleet, and `--tenant=<id>` may be repeated. The spec's "`--tenant=*`" is read as this array option, not as a literal asterisk. As in dispatch-due, a failing tenant is logged with its id and exception class, and the command exits 1 when any tenant failed.
- **C-7. Schedule.** Register the purge command beside dispatch-due. Schedule it `->daily()->withoutOverlapping(60)`: the expiry is always explicit, never the 24-hour default (D-75). It stays inert until FP-319, as D-6 says. `NotificationsProviderTest` gains the command and the schedule entry.
- **C-8. Audit.** `PurgeDeliveriesHandler::ACTION = 'notifications_deliveries_purged'` joins `NotificationsAuditActions::ALL`, making 13. `NotificationsProviderTest` changes from twelve to thirteen in both the title and `toHaveCount`. The actor is null. The subject is `deliveries_purge` with a fresh ULID per tenant run (the T-040 plan's open question 4 for `ba`, built as recommended). `after` holds `{cutoff, expired, deleted}`. Each batch is its own transaction, and the audit row goes in one more transaction after the last batch, only if something changed. If a batch throws after earlier batches have committed, the handler first writes the audit row for the committed counts, then rethrows, so no committed delete is ever left unaudited.
- **C-9. Write slices read nothing themselves.** `notifScanWriteSlices` treats any slice whose name does not begin `List`, `Get` or `Count` as a write slice. That covers `MarkNotificationRead`, `MarkAllNotificationsRead` and `PurgeDeliveries`. Their reads go through rows classes:
  - new `packages/notifications/src/Inbox/InboxRows.php`, with `ownForUpdate(id, employeeId)` locked, plus `pageUnlocked(...)` and `unreadCountUnlocked(employeeId)`;
  - `DeliveryRows` gains `expirableIdsForUpdate(cutoff, limit)` and `purgeableIdsForUpdate(cutoff, now, limit)`, both locked.

  `InboxRows` joins the hard-coded rows list in `QaNotificationsSourceRulesTest.php:98-103`, which grows from four to five. Mark-all is a single `update()` filtered by the actor and `read_at IS NULL`, and its affected-row count is the result.
- **C-10. `not_found` does not exist in the vocabulary.** `NotificationRefusal` has `delivery_not_found`, `config_not_found` and similar codes, but no bare `not_found`, which is what B1 names. Add `case NotFound = 'not_found'`, used only by the inbox. `NotificationsEnumsTest`'s exact list (`notificationsSpecReasonCodes()`) gains it, which is a predicted-red edit in step 22. A notification id that is not a ULID is refused `validation`, naming `notification_id`; that discloses no existence. Q-6.
- **C-11. Inbox read shape.** New `Inbox/NotificationView.php`: `id`, `type`, `title`, `body`, `data`, `priority`, `action_url`, `read_at` and `created_at`. An empty `data` stays an object, as `DeliveryWriter::encodeInApp` stores it. Neither `recipient_employee_id` (always the actor) nor `delivery_id` (which reads as null after a purge and means nothing without `deliveries.view`) is returned. The list returns `{items, next_cursor, unread_total}` and reuses `PageSize` and `Cursor`, with a keyset on (`created_at` desc, `id` desc). The `unread` filter takes a PHP bool or null, and anything else is `validation`.
- **C-12. Authorization matrix.** The three inbox slices join `NotificationsAuthorizationMatrixTest`'s slice table under `INBOX_READ`. `PurgeDeliveries` has no actor and is listed as an explicit, commented exclusion, a console sweep like `DispatchDueDeliveries`.
- **C-13. Expired retry is already built.** `RetryDeliveryHandler` already refuses `delivery_expired`, so step 23 adds only the end-to-end case from purge to retry. No code changes.

### Chunk G (steps 25 to 28)

- **C-14. Catalogue numbers.** The catalogue's top entry is now 81 (`004005`). `004006` becomes version 82 (expand) and `004007` becomes 83 (contract). Republish only with `php artisan schema:publish --write-fixture`; the JSON is never edited by hand. In `modules/host/.env.example`, the `APP_REQUIRED_SCHEMA_VERSION` line changes from 81 to 83 and must equal the catalogue's top entry. `IdempotencyKeysSchemaTest.php:120-124`: the top entry becomes 83 with migration `2026_11_20_004007_add_customer_communication_delivery_foreign_key`, and the comment is updated.
- **C-15. Both "to the top" runs gain a stop.** `BranchForeignKeysContractRunTest` has two such tests: "exactly four runs" at `:299` and "five runs" at `:367`. Every contract step makes a fleet stop at the version before it. Both tests therefore gain a stop at `bfkRunT040bV() - 1`, becoming five runs and six runs, and their titles change. `bfkRunT040bV()` finds the version by migration name, as `bfkRunT030V()` does. The T-040 plan named only the second test.
- **C-16. The scope guard's migration list.** `QaNotificationsScopeGuardTest.php:210-222` globs `2026_11_20_0040*` and asserts exactly five names, so both new files enter it. The list becomes seven names, and its title says seven. This edit was missing from the T-040 plan's section 9. The scan also reads both files for mail, HTTP and SDK words, so the error text in `004007` must contain none of them.
- **C-17. The table-name rule and `004007`.** `004007` names `deliveries` twice, in its pre-check and in `->on('deliveries')`. It does not match `notifScanOwnMigrations` (`00400[1-5]_create_`), so `notifScanTableNames` would report it. Exempt `004007` from **that rule only**, by exact file name, through a new constant in the scanner support file. `notifScanOwnMigrations` stays at five, because it also feeds the seeds-nothing rule and the writer rule. Red-first: the same body under another migration name is reported. `004006` names no notification table (measured: its only literals are `customer_communications` and `delivery_id`).
- **C-18. The migration files.**
  - `004006` (`@phase expand`): `unsignedBigInteger('delivery_id')->nullable()` and `index('delivery_id')`, with no default and no key. It must not use `IdentifierColumn`, which is the ULID helper. It has no `change()`, drop or rename: `SourceRules::expandOnlyAdds` rejects column changes in an expand file, and `foreignKeysOnlyInContract` rejects a key there.
  - `004007` (`@phase contract`): the `003010` shape. A pre-check runs `whereNotNull` plus `whereNotExists` on `deliveries` and refuses with the table, the column and `N row(s)`, never an id. It is retry-safe through `hasKey()`, has no `down()`, has no driver gate, and adds `->nullOnDelete()`. `is_destructive = false`.
  - Committed migrations (`003009`, `003010`, `004001` to `004005`) are never edited.
- **C-19. B15, measured.** `LogCustomerCommunicationTest` has **no** whole-row audit expectation. It uses `toMatchArray` on module, action, subject and `before`, so the new column turns nothing red there. The handler records `(array) $row` as `after`, so `delivery_id` appears in the audit row by itself once `004006` lands. B9's "the audit row includes `delivery_id`" therefore needs no code; only an assertion. The second allowed customers test edit is to add the new B9 and B10 cases plus that assertion to this file. The first allowed edit is `CustomersTenantSchemaTest.php:197-203`, where the assertion that the column is absent becomes one that it is present. No other customers test may change.
- **C-20. Keys and tables.** `TenantBaselineBuildsTest` gains one key, `customer_communications.delivery_id -> deliveries.id`, beside `:352-353`. `tenantTreeTables()` and `MigrationTreeDisciplineTest` need **no** edit: no table is added, and the count of files that create no table is derived from the files. Run them to verify.
- **C-21. `DeliveryLinks`.**
  - New contract files in `packages/contracts/src/Notifications/`:
    - `DeliveryLinks.php`;
    - `DeliveryLinkRefused.php`, which carries `reason` and `field = 'delivery_id'`;
    - `DeliveryLinkRefusal.php`, an enum with `delivery_not_found`, `delivery_customer_mismatch` and `delivery_channel_mismatch`. It is kept out of `NotificationRefusal`, as that enum's docblock and the enums test at `:132` already require.
  - `DatabaseDeliveryLinks` reads through a new `DeliveryRows::forShare(int $id)` with `sharedLock()`, which the locked-read rule accepts. If `transactionLevel()` is 0 it throws `LogicException`.
  - It is bound with `bind()` in `register()`.
  - The channel map is `email` to `email`, `sms` to `sms` and `whatsapp` to `whatsapp`. Every other pair is `delivery_channel_mismatch`, including a communication channel of `call`, `visit` or `campaign`.
- **C-22. Customers.**
  - `delivery_id` joins `FIELDS`. An explicit null means the field was not supplied, the way `employee_id` is read.
  - Its type is checked inline (`is_int($v) && $v >= 1`); `Customers\Support\Fields` has no integer helper. A bad value is `CustomersRefused::validation` with a message naming `delivery_id`.
  - Direction `in` with a delivery is refused `delivery_requires_outbound` (the T-040 plan's open question 1 for `ba`, built as recommended). This adds one `CustomersRefusal` case and its constructor. No test enumerates that enum's cases (measured).
  - `DeliveryLinkRefused` propagates unwrapped.
  - Order: the shape checks, then inside the existing transaction the customer lookup, the employee check, `assertLinkable`, and finally the insert.
- **C-23. Error codes.**
  - The catalogue requires `<module>.<snake_case>`, with the module key equal to the prefix (`ErrorCatalogue.php:134-142`). Codes on the wire are therefore `notifications.` followed by the enum value, while the enum value stays the stable code inside the package.
  - `NotificationsServiceProvider` implements `Flexipos\Kernel\Api\DeclaresErrorCodes`. Deptrac already allows `Package_Kernel`.
  - The declaration is built from `NotificationRefusal::cases()` through a `match` with **no default**. That forces the two codes from the fix round (`delivery_corrupt`, `recipient_address_invalid`), the new `not_found`, and any future case to be declared. In non-production, `ApiResponse::failure()` throws `UnknownErrorCode` for an undeclared code.
  - Status rule:
    - 422: shape, validation and input-content codes;
    - 403: `not_permitted`;
    - 404: every code ending `_not_found`, and `not_found`;
    - 409: state conflicts (`*_exists`, `already_*`, `channel_already_active`, `config_active`, `invalid_transition`, `delivery_expired`, `idempotency_key_conflict`, `delivery_corrupt`);
    - 503: `encryption_unavailable`;
    - 500: `credentials_undecryptable`;
    - 422: codes only stored on a row, declared for completeness.
  - A test iterates every case.
  - `detail` is the catalogue message, never the exception message. `context` is not rendered (Q-5; FP-489 is still open for `secret_in_settings`).
- **C-24. The OpenAPI document.** The committed `docs/api/openapi.v1.json` is generated from the router **and** the `ErrorCatalogue`. Declaring error codes therefore changes it even before any route exists, so `DeclaresErrorCodes` lands in step 27 together with the routes. Regenerate with `php artisan api:openapi --output=<repo>/docs/api/openapi.v1.json` under the same boot the test uses (the demo module). `OpenApiCompletenessTest` compares bytes, so the file is never edited by hand.
- **C-25. URL values are strings.** `Input::integer()` and `PageSize` accept only a PHP `int`, and route segments and query values always arrive as strings. Controllers convert a value matching `\A[1-9][0-9]{0,18}\z` to `int` and pass anything else through unchanged, so the handler refuses it (`validation` naming the field, or `page_size_invalid`). `unread`: `1` or `true` becomes true, `0` or `false` becomes false, absent becomes null, and anything else is passed through and refused. JSON bodies go to the handler untouched, so a JSON string `"5"` is still refused (B1).
- **C-26. The route table**, prefix `api/v1/notifications`, each route with `RequireTenantToken` and exactly one `RequireTenantPermission:<constant>`, named `notifications.<area>.<verb>`:

  | Method and path | Key | Slice |
  |---|---|---|
  | GET, POST `/channel-configs` | channels.view, channels.manage | List, Create |
  | GET, PATCH, DELETE `/channel-configs/{config}` | view, manage, manage | Get, Update, Delete |
  | POST `/channel-configs/{config}/activate`, `/deactivate` | channels.manage | Activate, Deactivate |
  | GET, POST `/templates` | templates.view, templates.manage | List, Create |
  | GET, PATCH `/templates/{template}` | view, manage | Get, Update (no DELETE route, T-040 AC-38) |
  | POST `/templates/{template}/activate`, `/deactivate` | templates.manage | Activate, Deactivate |
  | GET, POST `/customers/{customer}/consents` | consents.view, consents.manage | List, Record |
  | GET `/deliveries`, GET `/delivery-counts` | deliveries.view | List, Count |
  | GET `/deliveries/{delivery}` | deliveries.view (content decided by the handler through `view_content`) | Get |
  | POST `/deliveries/{delivery}/retry` | deliveries.retry | Retry |
  | GET `/inbox`, POST `/inbox/read-all`, POST `/inbox/{notification}/read` | inbox.read | ListMy, MarkAll, MarkRead |

  That is 22 routes. Counts are at `/delivery-counts`, so `/deliveries/{delivery}` can never capture them, whether the routes are cached or not. No route sends anything.
- **C-27. Cross-tenant sweep and integer ids.** `deliveries.id` auto-increments in each tenant, so both fixture tenants hold a delivery with id 1. The by-id attempt (`QaRouteCrossTenantSweepTest.php:241`) would then get its own row back with a 200, and that counts as a finding. `qaRouteSweepSeed` must give each tenant's deliveries explicit ids that the other tenant does not hold (tenant A 7001 and up, tenant B 8001 and up). It seeds, per tenant by raw insert: one config, one template, one failed delivery, one in-app notification for the owner, and the customer. 13 write recipes are added, one per non-GET route. The owner holds every key after the registry sync (measured, `SyncPermissionRegistryHandler`), so no grant is seeded.
- **C-28. Placeholders.** `{config}`, `{template}`, `{delivery}`, `{notification}` and `{customer}` go into **three** substitution lists: `QaAccessHttpSurfaceTest.php:434` and `:525`, and `QaAccessGuardIsolationHttpTest.php:269`. The T-040 plan named one line per file.
- **C-29. Deleting the no-route test.** `QaNotificationsNoHttpSurfaceTest.php` is named by no registry, config or list (measured), so deleting it edits nothing else. `QaNotificationsNoSendRouteTest.php` is added in the same step. It and `NotificationsRoutesTest.php` spawn no child process, so neither joins `toolchainGroupFiles()`. **Any new test that does spawn one (for example `Process` or `artisan` in a subprocess) must be added to `toolchainGroupFiles()` in `modules/host/tests/Helpers.php` in the same change.** `RouteCachingTest` is already in that group, so `composer test:fast` skips it; run it by path.
- **C-30. Step 28's boundary rule.** The rule that customers names no notification table is already enforced by `notifScanTableNames`, which scans everything outside the package. Only the symbol half is new: `packages/customers/src` names no `Flexipos\Notifications\` symbol.
- **C-31. Read shapes with an empty recipient.** `DeliveryView` keeps the `recipient` key with the value `null` in both projections, masked and with content. `NotificationsRoutesTest` reads a failed `recipient_address_invalid` row and a `delivery_corrupt` row over GET (list and by id) and asserts 200, `recipient: null`, the stored `error_code`, and no 500. In-app rows have no recipient field at all (C-11).
- **C-32. Retrying an unreadable row over HTTP.** `RetryDeliveryHandler` calls `Channel::from()` on the stored channel. A `delivery_corrupt` row whose channel is unreadable therefore throws `ValueError`, and its retry route would answer 500. QA's note that such a row "can be retried" holds only when the unreadable part is the category or the recipient type. Q-3.

## Files to change / create

Chunk F (steps 22 to 24):
- `packages/contracts/src/Notifications/NotificationRefusal.php`: add the `not_found` case (C-10).
- `packages/notifications/src/Inbox/{InboxRows,NotificationView}.php` (new, C-9, C-11).
- `packages/notifications/src/Features/{ListMyNotifications,MarkNotificationRead,MarkAllNotificationsRead}/*` (new: command, handler, result).
- `packages/notifications/src/Features/PurgeDeliveries/{PurgeDeliveries,PurgeDeliveriesHandler,PurgeDeliveriesResult,PurgeDeliveriesCommand}.php` (new).
- `packages/notifications/src/Deliveries/DeliveryWriter.php`: `markExpired`, `deletePurgeable` (C-1, C-2). `DeliveryRows.php`: two locked id selects (C-9).
- `packages/notifications/src/Registry/NotificationsAuditActions.php` (+1, C-8). `NotificationsServiceProvider.php`: the command and its schedule (C-7).
- Tests (new): `packages/notifications/tests/Features/{ListMyNotifications,MarkNotificationRead,MarkAllNotificationsRead,PurgeDeliveries}/<X>Test.php`.
- Tests (edited): `tests/Support/NotificationsProviderTest.php`, `tests/Contracts/NotificationsEnumsTest.php`, `tests/Features/RetryDelivery/RetryDeliveryTest.php` (one end-to-end case), `tests/Security/NotificationsAuthorizationMatrixTest.php`, `modules/host/tests/Feature/QaNotificationsSourceRulesTest.php`, `modules/host/tests/Support/notifications-source-scanner*.php`.

Chunk G (steps 25 to 28):
- `modules/host/database/migrations-tenant/2026_11_20_004006_add_delivery_id_to_customer_communications_table.php`, `…_004007_add_customer_communication_delivery_foreign_key.php` (new).
- `modules/host/database/catalogue/tenant_schema_versions.json` (republished only), `modules/host/.env.example` (the version line only).
- `packages/contracts/src/Notifications/{DeliveryLinks,DeliveryLinkRefused,DeliveryLinkRefusal}.php` (new). `packages/notifications/src/Deliveries/DatabaseDeliveryLinks.php` (new). `DeliveryRows::forShare`.
- `packages/customers/src/Features/LogCustomerCommunication/LogCustomerCommunicationHandler.php`, `packages/customers/src/Exceptions/{CustomersRefusal,CustomersRefused}.php` (one case, C-22).
- `packages/notifications/routes/api.php` (new). `NotificationsServiceProvider`: `loadRoutesFrom`, `DeclaresErrorCodes`. `packages/notifications/src/Registry/NotificationsErrorCodes.php` (new: the exhaustive `match`).
- `modules/host/app/Http/Controllers/Notifications/*Controller.php` (22, invokable) and `modules/host/app/Http/Requests/NotificationsInput.php` (new: the string-to-int conversions of C-25, plus the body read `AccessInput::fields` already does).
- `docs/api/openapi.v1.json` (regenerated). `docs/database.md` §6.9 (`architect`, step 28).
- Tests: see the step list.

## Data / API changes

- Schema: `customer_communications.delivery_id BIGINT UNSIGNED NULL` plus an index (82), then a key to `deliveries.id` `ON DELETE SET NULL` (83). Master unchanged.
- Contracts: `DeliveryLinks`, `DeliveryLinkRefused`, `DeliveryLinkRefusal`; `NotificationRefusal::NotFound`.
- Command: `notifications:purge-deliveries {--tenant=*}`, scheduled daily, inert until FP-319.
- Audit: `notifications_deliveries_purged` (13th action).
- HTTP: the 22 routes of C-26, on the T-021 envelope, with codes `notifications.*`.
- Config: none new.

## Implementation steps

The red-list rule applies after steps 22, 25 and 27: anything red that is not named here or in the T-040 plan's section 9 (as amended by section 2 below) means stop and report to `architect`. Targeted tests run from `modules/host` as `"E:\xampp\php\php.exe" vendor/bin/pest <paths>` (Git Bash: `/e/xampp/php/php.exe vendor/bin/pest <paths>`). Below, `N/` is `../../packages/notifications/tests/`, `C/` is `../../packages/customers/tests/` and `H/` is `tests/`.

### Chunk F: inbox and retention

- [x] **Step 22: inbox slices** (B1, B2; C-9, C-10, C-11). As in T-040 step 22, plus `InboxRows`, `NotificationView` and the `not_found` case.
  - Tests: `N/Features/ListMyNotifications/ListMyNotificationsTest.php`, `N/Features/MarkNotificationRead/MarkNotificationReadTest.php`, `N/Features/MarkAllNotificationsRead/MarkAllNotificationsReadTest.php`, `N/Contracts/NotificationsEnumsTest.php`.
- [x] **Step 23: purge and command** (B3, B4, B5 notifications half on the stand-in, B16; C-1 to C-8, C-13). Cases beyond the T-040 plan:
  - an expired row survives the run that expired it and is deleted by the next (C-3);
  - a queued row with an unreadable channel expires without throwing (C-2);
  - `delivery_corrupt`, `recipient_address_invalid` and empty-recipient failed rows are deleted on age (C-4);
  - an unknown status survives (C-4);
  - an invalid `notifications.page_size` does not stop the purge (C-5);
  - a failure after one committed batch still writes the audit row (C-8).
  - Tests: `N/Features/PurgeDeliveries/PurgeDeliveriesTest.php`, `N/Support/NotificationsProviderTest.php`, `N/Features/RetryDelivery/RetryDeliveryTest.php`, `N/Deliveries/NotificationsDeliveryWriterTest.php`.
- [x] **Step 24: chunk F close** (C-1, C-9, C-12).
  - The one-deleter rule (C-1).
  - The inbox actor rule (from T-040 step 24).
  - `InboxRows` joins the rows list.
  - The matrix gains the three inbox slices and the purge exclusion.
  - Every new rule is proved red-first with a planted file.
  - Tests: `H/Feature/QaNotificationsSourceRulesTest.php`, `H/Feature/QaNotificationsTableDoorsTest.php` (verify only), `N/Security/NotificationsAuthorizationMatrixTest.php`, then `N/` whole once.
  - Gate for `lead`: `composer lint`, `composer stan`, `composer deptrac`, `composer check`.

### Chunk G: owed column, link contract, routes, close-out

- [x] **Step 25: `004006` and `004007`** (B6 to B8, B10, B15 schema half; C-14 to C-18, C-20).
  - Republish the catalogue, then `.env.example` 81 to 83.
  - Edit `IdempotencyKeysSchemaTest`, `BranchForeignKeysContractRunTest` (both tests), `QaNotificationsScopeGuardTest`, the C-17 exemption, `TenantBaselineBuildsTest` and `CustomersTenantSchemaTest:197-203`.
  - Mutation S1: the key combined into `004006` is reported.
  - Tests: `H/Feature/OwedDeliveryColumnMigrationsTest.php` (new), `C/Schema/CustomersTenantSchemaTest.php`, `H/Feature/IdempotencyKeysSchemaTest.php`, `H/Feature/TenantBaselineBuildsTest.php`, `H/Feature/BranchForeignKeysContractRunTest.php`, `H/Feature/MigrationTreeDisciplineTest.php`, `H/Feature/MigrationSourceRulesTest.php`, `H/Feature/SchemaCataloguePublishTest.php`, `H/Feature/QaNotificationsScopeGuardTest.php`, `H/Feature/QaNotificationsSourceRulesTest.php`, `../../packages/kernel/tests/Schema/Features/PlanMigrationRun/ShippedTenantTreeTest.php`, `../../packages/sales/tests/Schema/LoyaltySaleIdMigrationsTest.php`, `C/Features/LogCustomerCommunication/LogCustomerCommunicationTest.php` (must stay green unedited at this step, C-19).
- [x] **Step 26: `DeliveryLinks` and `LogCustomerCommunication`** (B5 communications half, B9 to B12, B14, B15; C-19, C-21, C-22). As in T-040 step 26.
  - Tests: `N/Deliveries/NotificationsDeliveryLinksTest.php` (new), `C/Features/LogCustomerCommunication/LogCustomerCommunicationTest.php`, `C/Features/MergeCustomers/MergeCustomersKeepsDeliveryIdTest.php` (new), `N/Features/PurgeDeliveries/PurgeDeliveriesTest.php`, `N/Contracts/NotificationsEnumsTest.php`, then `C/` whole once (the B15 red-list check).
- [x] **Step 27: routes, controllers, error codes, OpenAPI** (B1, B2 and B13 over HTTP, T-040 AC-20 HTTP half, T-040 AC-105; C-23 to C-29, C-31, C-32 as ruled).
  - Delete `H/Feature/QaNotificationsNoHttpSurfaceTest.php` and add `H/Feature/QaNotificationsNoSendRouteTest.php` in the same change. Deleting without the replacement is a stop condition.
  - Tests: `H/Feature/NotificationsRoutesTest.php` (new), `H/Feature/NotificationsErrorCodesTest.php` (new, every case declared once with a 4xx/5xx status), `H/Feature/QaNotificationsNoSendRouteTest.php`, `N/Security/NotificationsSentinelTest.php`, `H/Feature/QaAccessHttpSurfaceTest.php`, `H/Feature/QaAccessGuardIsolationHttpTest.php`, `H/Feature/QaRouteCrossTenantSweepTest.php`, `H/Feature/OpenApiCompletenessTest.php`, `../../packages/kernel/tests/Api/ErrorCatalogueTest.php`, `../../packages/kernel/tests/Api/Features/ListErrorCodes/ListErrorCodesTest.php`, `H/Feature/RouteCachingTest.php` (toolchain, by path).
- [x] **Step 28: scans, engine, documents, final** (B5, B7, B9 `[ENGINE]` halves NOT VERIFIED, B17; C-30).
  - Add `DeliveryLinks`' shared lock to the rules and the customers symbol rule.
  - Extend the engine file.
  - `architect` applies §6.9 from the T-040 plan's section 4.3.
  - Tests: `H/Feature/QaNotificationsSourceRulesTest.php`, `H/Engine/NotificationsSchemaEngineTest.php` (skips under `ENGINE_HOLD`), `H/Feature/QaVocabularyRenameSweepTest.php`.
  - Gate for `lead`: `composer check`, with counts and `test` seconds compared with `4cc88f8`.

### Built as (2026-11-27, `decac27` chunk F, `a406e11` chunk G)

Checked against the code at `a406e11`. Where the build differs from the text above:

- **Inbox results.** `ListMyNotificationsResult(items, nextCursor, unreadTotal)`, on the wire `{items, next_cursor, unread_total}`, with `unread_total` counting all the actor's unread rows whatever the filter. `MarkNotificationReadResult(notification, changed)`: an already-read row returns its view with `changed = false` and writes nothing. `MarkAllNotificationsReadResult(marked)`, the affected-row count of the one `update()`.
- **The expire phase re-reads each selected row.** `expirableIdsForUpdate` returns ids only; for each id the handler re-reads the row with `DeliveryRows::forUpdate`, skips it unless its stored status is still the queued value (compared as a string, never decoded), and passes it to `markExpired`. The delete phase stays ids only (C-4).
- **Retention boundary.** Both selects use `created_at < cutoff`, so a row created exactly at the cutoff is kept.
- **Q-3, ruled by `lead`: built.** `RetryDeliveryHandler` reads the stored channel **and** status with `tryFrom`, and refuses either one unreadable as `delivery_corrupt` naming `delivery_id` (409 over HTTP), before the state machine is asked. C-32's 500 no longer exists.
- **A third customers test edit, accepted by `lead`.** Besides the two B15 allows, `CustomersTenantSchemaTest`'s foreign-key list grows from 18 to 19 (`customer_communications.delivery_id -> deliveries.id`).
- **The sentinel's HTTP half lives in `NotificationsRoutesTest`**, which drives the routes through `SentinelHarness`; `NotificationsSentinelTest` gains only the control that the harness detects a planted value in a body, a header and a base64 copy.
- **The cross-tenant sweep seeds more than one config and template per tenant**: one extra row per write recipe that changes state (delete, activate, deactivate), so each recipe's own-tenant control acts on its own row. C-27's ids (7001, 8001) are as written.
- `docs/database.md` §6.9 (both edits) applied by `architect`; `docs/architecture.md` row "Notification" no longer says there is no route, and names the routes, the purge command and its daily schedule.

## 2. Additions to the T-040 plan's section 9 (the predicted-red list)

| File | Edit | Step |
|---|---|---|
| `packages/notifications/tests/Contracts/NotificationsEnumsTest.php` | `not_found` joins the exact list | 22 |
| `packages/notifications/tests/Support/NotificationsProviderTest.php` | 12 to 13 actions; command and schedule | 23 |
| `modules/host/tests/Support/notifications-source-scanner*.php`, `QaNotificationsSourceRulesTest.php` | C-1 rule, C-9 rows list, C-17 exemption | 24, 25 |
| `modules/host/tests/Feature/QaNotificationsScopeGuardTest.php:210-222` | five to seven migration names | 25 |
| `modules/host/tests/Feature/BranchForeignKeysContractRunTest.php:299`, `:367` | each gains one stop and a new finder | 25 |
| `QaAccessHttpSurfaceTest.php:434` **and** `:525` | placeholders (C-28) | 27 |
| `docs/api/openapi.v1.json` | regenerated, routes and error codes | 27 |

Unchanged rows of that section still apply. `MigrationTreeDisciplineTest` and `tenantTreeTables()` need no edit (C-20).

## Test strategy

- Unit and integration on the SQLite stand-in, through `AccessTenantFixture`, as in T-040 section 7. HTTP is tested through the host's `json()` helper with real tokens (`AccessSeed::tokenClaims` plus `IssueTokenPair`).
- Which tests prove which criteria: as in the T-040 plan's T-040b table, with B13 also proved by `NotificationsErrorCodesTest`, and C-31 by `NotificationsRoutesTest`.
- `[ENGINE]` clauses (B5, B7, the B9 lock, and C-3's "next run" on a real clock) are NOT VERIFIED under ENGINE_HOLD.
- Mutations, once each and reverted:
  - the delete moved into the handler (C-1 rule reports it);
  - `markExpired` without the fixed channel (C-2 case);
  - the C-3 exclusion removed;
  - a declaration missing for `delivery_corrupt` (the error-code test);
  - the disjoint delivery ids removed (the sweep reports it);
  - `004007` combined into `004006` (S1).

## Risks & rollback

1. Mixed error bodies on one route until FP-369: the middleware's refusals keep their existing shape, and handler refusals use the envelope (Q-2).
2. Route sweep churn: six sweep files plus the seed. Mitigated by C-27 and C-28, and by running each sweep by path at step 27.
3. Parallel migration branches: if another branch takes 82 or 83 first, regenerate the catalogue, `.env.example`, `IdempotencyKeysSchemaTest` and `BranchForeignKeysContractRunTest`; never hand-merge.
4. No scheduler (FP-319): the purge runs only by hand.
5. Rollback: every file is new except the edits listed. The migrations have run on no real tenant; abandon the branch tip.

## Questions for the human

None blocking; team mode applies. For `lead` and `ba` (each is built as recommended unless ruled otherwise before the step named):

- **Q-1 (`ba`, step 23).** B4 orders "expire, then delete", but D-30 says expired rows are "purged next cycle". **Recommended:** the delete phase skips rows expired by the same run (C-3), and the next run deletes them, however soon it comes (a second run by hand one minute later deletes them).
- **Q-2 (`lead`, step 27).** Notifications would be the first real module on the T-021 envelope, while `RequireTenantToken` and `RequireTenantPermission` still answer with the old bodies. **Recommended:** use the envelope, as `docs/architecture.md` directs, and assert each shape as built. The alternative is the organization-style mapper until FP-369.
- **Q-3 (`lead`, step 27).** A retry of a `delivery_corrupt` row with an unreadable channel throws `ValueError`, which becomes a 500 once the route exists (C-32). This is measured from the code (`RetryDeliveryHandler`, the `Channel::from` call before `assertMove`). **Recommended:** in step 27, read the stored channel with `Channel::tryFrom` and refuse `delivery_corrupt` (409) naming `delivery_id`, with one test. This is a one-line edit to a T-040 slice, outside the spec's "no change to T-040 slices". The alternative is a follow-up row and accepting the 500.
- **Q-4 (`ba`, step 26).** B9 lists three link checks and no status rule, so a communication may link to a `failed` or `suppressed` delivery whose recipient is empty. **Recommended:** build as specified, with no status check. The link records the attempt truthfully, and refusing is a product rule `ba` may add later.
- **Q-5 (`lead`, step 27).** Should a refusal's `context` reach HTTP? Some contexts help a caller (missing variable names, the id of a config that already exists), but `secret_in_settings` echoes key names (FP-489). **Recommended:** render no context in T-040b; a follow-up allows specific contexts one at a time.
- **Q-6 (`ba`, step 22).** B1 names a bare `not_found`; the package's other codes say what was not found. **Recommended:** `not_found`, as the spec says (C-10).
- Carried, still unanswered, from the T-040 plan's "Questions for `ba`": 1 (`delivery_requires_outbound`), 3 (B13 names no replacement for the no-route test) and 4 (the purge audit subject). Each is built as recommended there.
