# T-015: Print agent - pairing, printer registry, durable queue and ESC/POS output

Covers the **print-agent half of backlog row FP-239**. Builds on FP-220/T-013 (the bootstrap in `print-agent/`:
loopback-only host, `/health`, `/v1/info`, loopback guard, empty-by-default CORS origin list). It adds no PHP and no
Angular code. The backend printer tables, routing rules, template editing and the browser-side integration stay in
FP-239 and consume the HTTP contract this task publishes. Decisions D-1 to D-39 are in
`docs/decisions/T-015-print-agent-pairing-and-queue.md`; each AC below that rests on one names it.

**Authority.** `docs/print-agent-contract.md` is authoritative for wire names (routes, field names, error and detail
codes, byte sequences). Where this spec and the contract differ on a name, the contract wins; the ACs below have been
aligned to it. The spec is authoritative for behaviour. The design is in `docs/plans/T-015-print-agent-pairing-and-queue.md`.

**Proof strength.** Five criteria are proven in a weaker form than their plain reading suggests, and each says so where
it occurs: AC-12, AC-13, AC-21, AC-29 and AC-41. No CI pipeline exists in the repository at the time of writing
(plan, measurement M12, 2026-10-22), so "[AUTO] in CI" currently means `dotnet test` run by a developer or QA.

## Problem / goal

The agent today answers `/health` and `/v1/info` and nothing else, and nothing is authenticated. A till cannot yet print
through it. The goal is an agent that:

1. Pairs with exactly one browser by a one-time code, and refuses every other request without the issued credential.
2. Knows its printers: discovers the Windows spooler's printers, registers network (raw TCP) printers, and reports each
   one's health.
3. Accepts a print job, writes it to disk, answers immediately, and prints in the background with retry, so a sale
   completes even when the printer is jammed. Jobs are idempotent by id and observable.
4. Produces ESC/POS for receipt, kitchen (KOT) and bar (BOT) output from a structured document, or sends pre-rendered
   bytes unchanged.
5. Is documented by a published HTTP contract that the backend and Angular tasks can build against without reading the
   agent's source.

## Users affected

- **Cashier / waiter** - the sale must finish and the receipt or ticket must still come out when the printer recovers.
- **Shop owner / administrator** - pairs the till's browser with the agent, adds printers, sees which are healthy.
- **Backend and Angular developers (FP-239 consumers)** - build against the contract.
- **Installer / support** - generates the pairing code on the till PC and reads the print log to diagnose a jam.

## Current behaviour

- `GET /health` -> `{status:"ok"}`; `GET /v1/info` -> name and version. Both unauthenticated.
- Listener is `127.0.0.1` only; a non-loopback remote address gets 403; CORS allows no origin until
  `PrintAgent:AllowedOrigins` lists one.
- No pairing, no credential, no printer knowledge, no queue, no output. `print-agent/README.md` states "Nothing is
  authenticated yet".
- The bootstrap has automated tests only; there is no printer or spooler code to test.

## User stories

- As an administrator, I want to pair the till's browser with the agent using a one-time code, so that no other web page
  or local process can print or read printer state.
- As an administrator, I want to see the Windows printers on the till and register a network printer by address, so that
  I can tell FlexiPOS which devices it may print to.
- As an administrator, I want each printer's status (online, offline, error, unknown) and last error, so that I can tell a
  jammed printer from a mis-typed address.
- As a cashier, I want a sale to finish immediately even if the receipt printer is out of paper, so that the queue of
  customers does not stop.
- As a cashier, I want a stuck receipt to print by itself once the paper is refilled, so that I do not have to ring the
  sale again.
- As a developer of the till, I want to resubmit a print job with the same id after a timeout and be sure it prints once,
  so that retries are safe.
- As a kitchen cook, I want KOT and BOT tickets to come out in the order they were sent, so that dishes are made in
  order.
- As a developer, I want to send either a structured document or raw ESC/POS bytes, so that ordinary receipts need no
  printer knowledge and special output is not blocked.
- As a developer, I want a published contract, so that the backend and Angular tasks do not reverse-engineer the agent.

## Acceptance criteria

Verification tags: **[AUTO]** = automated xUnit test, no real printer, no network beyond loopback, no administrator
rights, run in CI. **[HW]** = manual with real hardware, **NOT VERIFIABLE IN CI**.

All hardware access (Windows spooler, discovery, TCP to a printer) sits behind interfaces with fakes in the test project;
time (clock, delays) is injectable so retry and expiry tests do not sleep. Each [AUTO] test below uses those fakes.

### Pairing and credential

- AC-1: Given an agent that has never been paired, When `GET /v1/info` is called with no credential, Then it returns 200
  with `name`, `version`, `api_version` and `paired:false`, and `GET /health` is unchanged. [AUTO]
- AC-2: Given any agent state, When any route other than `GET /health`, `GET /v1/info` and `POST /v1/pair` is called
  without a valid credential, Then the response is 401 with error code `unauthorized` and a `WWW-Authenticate: Bearer`
  header. A path that matches no route is also 401 without a credential (and 404 `not_found` with one). A test enumerates
  every route the host registers and fails if an unlisted route answers without a credential, so a route added later
  cannot be forgotten. (D-4) [AUTO]
- AC-3: Given the operator runs the `pair-code` command of the agent executable in an elevated prompt on the till PC,
  When it completes, Then it shows an 8-digit code (displayed `1234-5678`) valid for 10 minutes and for one use, and any
  earlier unused code is void. No HTTP route can create a code, and the code is not returned by `/v1/info` or any other
  endpoint. A non-elevated user cannot run it (it exits non-zero with a message). (D-3, D-28) [AUTO for generation,
  expiry, voiding and the absence of any route that mints a code; the console display and the elevation refusal are
  [HW]]
- AC-4: Given a valid unexpired code, When `POST /v1/pair` is called with `{code}` (written with or without the hyphen,
  D-24) (and an optional `client_name`), Then
  it returns 200 with a `token` of 256 random bits, shown only in this response; `GET /v1/info` then reports
  `paired:true`; and a later call carrying `Authorization: Bearer <token>` is accepted. (D-4) [AUTO]
- AC-5: Given a code already used, or past its 10 minutes, or never issued, or malformed (not 8 digits), When
  `POST /v1/pair` is called, Then it returns 401 `invalid_code` (expired: `code_expired`, malformed: 422
  `validation_failed`) and issues no token. [AUTO]
- AC-6: Given an active code, When five consecutive wrong codes are submitted, Then the active code is invalidated, the
  fifth and every later attempt returns 429 `too_many_attempts`, and the correct code is also refused until the operator
  generates a new one. (D-15) [AUTO]
- AC-7: Given a request with a missing, malformed, wrong or revoked token, When it reaches a protected route, Then it is
  401 `unauthorized`, and neither the response body nor a log line contains the submitted value. [AUTO]
- AC-8: Given a paired agent, When the host process is stopped and started again, Then the same token is still accepted,
  and the agent's data directory contains no copy of the token (only a hash). (D-4, D-17) [AUTO]
- AC-9: Given a paired agent, When a new code is generated and used to pair again, Then a new token is issued and the
  previous token is rejected with 401. A code is the only way to pair: `POST /v1/pair` without one never succeeds even
  if the agent is unpaired. (D-4) [AUTO]
- AC-10: Given a paired agent, When the operator runs the `unpair` command (elevated), Then the token is rejected with 401 and
  `/v1/info` reports `paired:false`. [AUTO]
- AC-11: Given a complete pairing, an authenticated session, a failed authentication and a handled error, When all
  captured log output of the host is searched, Then it contains no token, no pairing code and no `Authorization` header
  value, and no document content or raw bytes (job id, printer id, status and byte count only). (D-16) [AUTO]
- AC-12: Given the guards from FP-220, When the new routes are added, Then: a non-loopback remote address is still 403
  `forbidden` even with a valid token; a request whose `Host` header does not name `127.0.0.1`, `localhost` or `[::1]`
  (any port) is 403 `forbidden`, which defeats DNS-rebinding pages (D-29); an origin not in `PrintAgent:AllowedOrigins`
  still receives no CORS headers; and a CORS preflight carrying `Authorization` from a listed origin succeeds without a
  credential. **Proof strength:** the three FP-220 test files (`AgentEndpointsTests.cs`, `CorsTests.cs`,
  `KestrelBindingTests.cs`) stay byte-identical and keep passing, but the shared helper `AgentFactory.cs` must change
  (a temporary data directory and a fake spooler per test host, otherwise those tests would write to `%ProgramData%`
  and break AC-46). "Unchanged" therefore applies to the test files, not to the helper. [AUTO]

### Printer registry and health

- AC-13: Given a discovery fake that returns two spooler printers, When `GET /v1/discovered-printers` is called, Then it
  returns both with their Windows name (`name`), whether it is the default printer (`is_default`), and driver name
  (`driver_name`); with none installed it returns an empty list, not an error; and a host with the non-Windows spooler
  implementation returns an empty list. (D-19) **Proof strength:** the non-Windows branch is tested by injecting that
  spooler implementation; no non-Windows runner exists, so the operating-system selection itself is not exercised.
  [AUTO]. Against the real Windows spooler: [HW]
- AC-14: Given a valid body, When `PUT /v1/printers/{printerId}` is called for a network printer (`name`, `type`,
  `connection:"network"`, `address`, optional `model`, `paper_width_mm`, `chars_per_line`, `language`), Then it returns
  201 (200 on update) with the stored record including `status:"unknown"`, `GET /v1/printers/{printerId}` and
  `GET /v1/printers` return it, and it survives a restart. Defaults: port 9100 if the address has none; `language`
  `escpos`; `paper_width_mm` 80; `chars_per_line` 42 for 80 mm and 32 for 58 mm. Field names and enums follow
  `printers` in database.md section 6.17. (D-10) [AUTO]
- AC-15: Given a Windows printer discovered in AC-13, When it is registered with `connection:"usb"` or
  `"os_driver"` and `address` = its Windows name, Then it is accepted and its jobs are delivered through the spooler
  (AC-40). An `address` naming no installed printer is accepted (the printer may be unplugged) and reports `offline` or
  `unknown`, not a registration error. (D-10) [AUTO]
- AC-16: Given invalid input, When `PUT /v1/printers/{printerId}` is called, Then it returns 422 `validation_failed`
  naming the field in `path` and carrying a detail `code` (D-30), for each of: `type` `label` or `a4` (detail
  `not_supported`) or any non-enum value (`invalid`); `connection` `bluetooth` (`not_supported`) or non-enum;
  `language` `zpl` or `pdf` (`not_supported`) or non-enum; a field the route does not define (`unknown_field`, D-22);
  `paper_width_mm` other than 58 or 80; `chars_per_line` outside 20 to 80; empty or over-long `name`; a `printerId` outside
  1 to 64 characters of `A-Za-z0-9_-`; a network `address` that is empty, malformed or has a port outside 1 to 65535;
  and a network address that is public, link-local, multicast, loopback or IPv6 (detail `address_not_allowed`). The loopback case is
  accepted only when `PrintAgent:AllowLoopbackPrinterAddresses` is true, which only tests set. Nothing is stored when a
  request is rejected. (D-10, D-11) [AUTO]
- AC-17: Given a registered printer, When `PUT` is called again with the same `printerId` and changed fields, Then the
  record is updated in place, its current `status`, `last_seen_at` and `last_error` and its queued jobs are kept, and a
  fresh probe is triggered. [AUTO]
- AC-18: Given a registered printer, When `DELETE /v1/printers/{printerId}` is called, Then with no job `queued` or
  `sent` for it the response is 204 and the printer is gone; with such jobs it is 409 `printer_has_pending_jobs` and
  nothing is removed; for an unknown id it is 404 `printer_not_found`. [AUTO]
- AC-19: Given a registered network printer and a fake transport, When the printer is probed, Then status is `online`
  and `last_seen_at` is set when the connection succeeds; `offline` when it is refused or times out; `error` with
  `last_error` set when the transport reports a device fault; and `unknown` before any probe. For a spooler printer,
  the fake spooler states map: ready, idle or printing to `online`; work-offline to `offline`; paper-out, jam,
  door-open or error to `error`; anything unmapped to `unknown`. Probes run in the background at a configurable
  interval (default 30 s), after every delivery attempt, and on `GET /v1/printers/{printerId}?refresh=true`. For a
  network printer the delivery attempt itself is the probe (success `online`; refused or connect timeout `offline`;
  write timeout `error`), and no second connection is opened to a printer that is being printed to; a background or
  refresh probe skips a printer that is mid-delivery. (D-12, D-27) [AUTO]. With a real printer powered off, unplugged, out of paper: [HW]
- AC-20: Given a paired agent, When `GET /v1/status` is called, Then it returns `agent_version`, `os`, `queue_depth`
  (jobs `queued` or `sent`), `last_error` and, per registered printer, `id`, `status`, `last_seen_at`, `last_error`,
  so the client can relay it as the `agent_heartbeats` row of database.md section 6.17. [AUTO]

### Durable queue

- AC-21: Given a registered printer and a valid job (`job_id`, `printer_id`, `document_type` one of `receipt`, `kot`,
  `bot`, `drawer`, optional `copies` defaulting to 1 (D-20), `content`), When `POST /v1/jobs` is called, Then the job is
  committed to the agent's database **before** the response, and the response is 202 with `job_id` and
  `status:"queued"`. **Proof strength:** a fresh queue store opened over the same data directory after the response
  (without a graceful shutdown) contains the job, which proves the write is committed and visible to another
  connection. It does not prove that the operating system flushed the write to the physical medium; that rests on the
  database's full-synchronous setting and cannot be tested in-process. [AUTO]
- AC-22: Given a transport whose send never completes, When `POST /v1/jobs` is called, Then the 202 is returned while
  that send is still pending, and a second job to a different printer with a working transport is delivered meanwhile.
  This is the "sale completes even when the printer is jammed" property. [AUTO]
- AC-23: Given a job with id X already accepted, When the same `job_id` is submitted again with the same printer,
  document type, copies and content (compared after parsing, so whitespace and key order do not matter), Then the
  response is 200 with the existing job in its current state, and the transport receives exactly one delivery in total;
  and when it is submitted with a different printer, document type, copies or content, Then it is 409 `job_id_conflict`
  and the original job is unchanged. (D-6, D-21) [AUTO]
- AC-24: Given a working fake transport, When a job is accepted, Then a background worker delivers the rendered bytes,
  the job passes `queued` -> `sent` -> `printed`, `attempts` is 1, `printed_at` is set, and the bytes received equal the
  bytes the renderer produced. `printed` means the transport accepted the whole job. For a network printer that means
  the printer's TCP stack accepted every byte: the production connector sets the socket send buffer to zero, so a
  write completes only once the peer has taken the data, and a printer that has stopped reading is reported as a
  write timeout, not as `printed`. For a spooler printer it means the Windows spooler accepted the document. It is not
  proof that paper came out. (D-7, D-31) [AUTO]
- AC-25: Given a transport that fails transiently N times and then succeeds, When the job is processed with an injected
  clock, Then attempts are spaced by the configured backoff (default 2 s, 5 s, 15 s, 60 s, 300 s), each attempt is
  recorded with time, outcome and error text, and the job ends `printed` with `attempts` = N+1. (D-8) [AUTO]
- AC-26: Given a transport that always fails, When the job has used its attempts (default 6), Then it is `failed` with
  `last_error` set and no further automatic attempt occurs; and `POST /v1/jobs/{jobId}/retry` returns it to `queued`
  with a fresh full set of attempts, with earlier attempts kept in its history. Retrying a job that is not `failed` is
  409 `invalid_state`. (D-8) [AUTO]
- AC-27: Given a `queued` job, When `POST /v1/jobs/{jobId}/cancel` is called, Then it becomes `cancelled` and is never
  delivered; for a job that is `sent`, `printed`, `failed` or already `cancelled` the response is 409 `invalid_state` and
  the job is unchanged; for an unknown id it is 404 `job_not_found`. [AUTO]
- AC-28: Given three jobs submitted in order to one printer and one job to another, When all run, Then the first
  printer receives its three in submission order, and a printer whose first job is waiting out a backoff or has
  `failed` never delays the other printer; a `failed` job no longer holds back the next job for its own printer.
  (D-9) [AUTO]
- AC-29: Given jobs `queued` and one `sent` when the host stops without finishing, When the host starts again, Then all
  of them are processed to completion, `attempts` and history are preserved (the interrupted attempt is recorded as
  `interrupted`), and none is lost. A job that was `sent` may be delivered a second time (at-least-once). (D-8)
  **Proof strength:** a test cannot kill its own process, so the crash is simulated two ways: the exact post-crash
  state is seeded (`sent`, one attempt, no outcome) and a host is started over it; and a host is stopped while a
  delivery hangs and a second host is started on the same data directory. A real power cut or process kill is not
  exercised. [AUTO, simulated]
- AC-30: Given limits, When a request breaks one, Then: a body over 1 MiB is 413 `payload_too_large`; a body not sent
  as `application/json` is 415 `unsupported_media_type`; an unknown `printer_id` is 404 `printer_not_found`; `copies`
  outside 1 to 10, an unsupported `document_type`, a missing field, a field the route does not define (D-22), JSON
  that does not parse (path `$`, D-23) or an invalid document is 422 `validation_failed` with the path of the
  offending field; and a printer already holding
  1000 jobs `queued` or `sent` makes the next submission 503 `queue_full`. Nothing is stored when a request is
  rejected. (D-9, D-15) [AUTO]
- AC-31: Given jobs in several states, When `GET /v1/jobs/{jobId}` or `GET /v1/jobs` is called, Then the job view shows
  `job_id`, `printer_id`, `document_type`, `copies`, `status`, `attempts`, `last_error`, `next_attempt_at`,
  `created_at`, `printed_at` and the attempt history (`history`: attempt, time, outcome, error), and never the document content or raw bytes. The list is newest first, filters by
  `status` and `printer_id`, defaults to 50 entries and allows at most 200; an unknown id is 404 `job_not_found`. (D-16)
  [AUTO]
- AC-32: Given an injected clock, When a job has been terminal for 24 hours, Then its content is deleted but its record
  remains; when it has been terminal for 30 days, Then its record and history are deleted, and resubmitting that job id
  is treated as a new job. (D-14) [AUTO]

### ESC/POS output

- AC-33: Given a `document` with blocks of text aligned `left`, `center` and `right`, bold on and off, a rule, feed
  lines and a cut, rendered for `chars_per_line` 42, When rendered, Then the output equals the checked-in golden byte
  file exactly: initialise (`ESC @`), select code page PC858 (`ESC t 19`, D-25), alignment (`ESC a n`), bold
  (`ESC E n`), cut (`GS V`), each line ending in LF. Block types and fields are `text` (`text`, `align`, `bold`),
  `row` (`left`, `right`, `bold`; for item and price), `rule` (`char`, one character, default `-`, repeated to
  full width), `feed` (`lines`, 0 to 20), `cut` (`mode` `partial` default or `full`) and `drawer`; the exact bytes
  per block are in the contract. A second golden file covers `chars_per_line` 32. The golden files are compared both to
  the renderer and to a hand-written byte expectation, so a regenerated golden file cannot pass by itself. (D-5)
  [AUTO]
- AC-34: Given text longer than the line, When rendered, Then it wraps at word boundaries; a single word longer than
  the line is split at the line width; a `row` whose two parts fit is padded so the right part ends exactly at the last
  column; a `row` whose parts do not fit wraps the left part, keeping the right part on its first line. For every
  generated output, no printed line is longer than `chars_per_line`. [AUTO]
- AC-35: Given characters outside the printer code page (including Sinhala and Tamil), When rendered, Then the output is
  encoded in CP858, each unmappable character becomes `?`, and rendering never throws. A tab becomes a space, a
  carriage return is removed and every other control character becomes `?`, so document text can never inject printer
  commands. The limitation is stated in the contract. (D-13, D-26) [AUTO]
- AC-36: Given a `drawer` block, When rendered, Then the output contains the pulse `ESC p 0 25 250` at that block's
  position, and a document of only a `drawer` block with `document_type:"drawer"` is accepted. (D-18) [AUTO for bytes;
  the drawer actually opening is [HW]]
- AC-37: Given `copies` of N, When a job is delivered, Then the rendered document is repeated N times, each ending with
  its own cut as authored, in one transport write, so a job is delivered whole or not at all. [AUTO]
- AC-38: Given `content` of `{format:"raw", data_base64}`, When delivered, Then the transport receives exactly the decoded
  bytes, unmodified, with no initialise, cut or other byte added; invalid base64 or empty data is 422
  `validation_failed`. `copies` repeats the bytes as in AC-37. (D-5) [AUTO]
- AC-39: Given a document with an unknown block type, an empty block list, a `text` with no text, an unknown alignment,
  or a `feed` outside 0 to 20, When submitted, Then it is 422 `validation_failed` pointing at the block index and field.
  Rendering errors are therefore caught at submission, never as a later `failed` job. [AUTO]

### Transports and hardware

- AC-40: Given a spooler printer, When a job is delivered, Then the bytes go to the spooler interface as a **raw**
  document named after the job id, to the printer named by `address`; a spooler error is a transient failure (AC-25).
  [AUTO against the fake spooler]. Printing to a real Windows printer through a USB receipt printer's driver: [HW]
- AC-41: Given a network printer, When a job is delivered, Then the transport opens a TCP connection to `address:port`,
  writes all bytes, flushes and closes; a refused connection (`connect_refused`), a connect timeout (default 5 s,
  `connect_timeout`) and a write timeout (default 10 s, `write_timeout`) are transient failures. **Proof strength:**
  delivery and refusal are proven against a real `TcpListener` on loopback with `AllowLoopbackPrinterAddresses` set; the
  write timeout is proven against a loopback listener that accepts and never reads, with a payload far larger than the
  socket buffers, plus a control in which the same payload to a reading listener succeeds. The **connect timeout cannot
  be produced on loopback** (a loopback connect is accepted or refused at once) without administrator rights or a
  non-loopback address, both barred by AC-46, so it is proven only through an injected connector that never completes.
  The real-socket connect timeout is not exercised in CI. [AUTO, connect timeout via injection]
- AC-42: **Hardware acceptance, NOT VERIFIABLE IN CI.** On a till PC with a real 80 mm ESC/POS receipt printer
  attached by USB through its Windows driver, and a second one on the LAN at port 9100: (a) a receipt document prints
  with correct alignment, bold and a cut; (b) a drawer kick opens a connected drawer; (c) with the paper cover open or
  the printer off, the job is accepted at once, the status shows `offline` or `error`, and after the fault is cleared the
  job prints with no operator action; (d) a KOT and a BOT print on kitchen and bar printers; (e) discovery lists the
  installed printers. Results go in the QA report as manual evidence. [HW]

### Contract and hygiene

- AC-43: Given any error from the agent, including those from the guards, When the response is read, Then it is JSON
  `{"error":{"code","message"}}` with `details` (a list of `path`, `code`, `message`) present only for
  `validation_failed`, and the code is one of those in the contract's error table: `bad_request` (400), `unauthorized`,
  `invalid_code`, `code_expired` (401), `forbidden` (403, for the loopback and Host-header guards), `not_found`,
  `printer_not_found`, `job_not_found` (404), `method_not_allowed` (405), `printer_has_pending_jobs`,
  `job_id_conflict`, `invalid_state` (409), `payload_too_large` (413), `unsupported_media_type` (415),
  `validation_failed` (422), `too_many_attempts` (429), `internal_error` (500), `queue_full` (503).
  `not_supported`, `address_not_allowed`, `unknown_field`, `required`, `invalid`, `out_of_range` and `too_long` are
  **detail** codes inside a 422 `validation_failed`, never top-level codes (D-30). An unhandled exception is 500
  `internal_error` with no stack trace, inner message, path or request content, and no message repeats a submitted
  value. [AUTO]
- AC-44: Given the published contract `docs/print-agent-contract.md`, Then it documents every route (method, path,
  whether a credential is needed, request fields, success response, error codes), the error envelope, the job and printer
  state models, the block types with the ESC/POS bytes each emits, the defaults and limits in this spec, and the
  limitations in the follow-ups list. An automated test compares the routes the host registers with the routes the
  document lists and fails on any route in one and not the other. (D-2) [AUTO]
- AC-45: Given `print-agent/README.md`, Then its security posture and "not done yet" sections describe the pairing
  requirement and no longer say that nothing is authenticated; it lists `PrintAgent:DataDirectory`,
  `AllowLoopbackPrinterAddresses`, the retry and probe settings, and the `pair-code` and `unpair` commands. [review]
- AC-46: Given a clean checkout on a machine with no printers, no administrator rights and no network access beyond
  loopback, When `dotnet build` and `dotnet test` are run in `print-agent/`, Then both succeed, no test touches a real
  spooler or a non-loopback address, and the test project does not write outside a temporary directory. [AUTO]

## Out of scope

Follow-ups to be added to the backlog when this task closes:

- Label printing (ZPL) and A4/PDF output (`type` `label`, `a4`; `language` `zpl`, `pdf`); returned as `not_supported`.
- Bluetooth connections.
- Sinhala and Tamil text on receipts (needs rasterising text to an image; D-13). **This is the largest functional gap for
  the stated market.**
- Barcodes, QR codes, logos/images and double-size text in the document model (raw format covers them meanwhile).
- Real-time device status (ESC/POS `DLE EOT`) so `printed` could mean more than "the transport accepted it" (D-7).
- Choice of cash-drawer pin and of code page per printer (`settings` JSON).
- Routing rules (which document goes to which printer; the client resolves them from its replica), template editing,
  the browser print-dialog fallback, and the browser/backend side of pairing and heartbeats (FP-239).
- MSI installer, auto-update via heartbeat, code signing, relay jobs from the backend (`print_jobs.payload`).
- Multiple concurrent pairings or named credentials (D-4).

## Non-functional requirements

- **Security.** Loopback-only is unchanged. Tokens are 256-bit random, compared in constant time, and stored only as a
  hash. The token, the pairing code and the `Authorization` header value must never be written to a log, an error body
  or the print log (AC-7, AC-11). Network printer addresses are limited to private ranges (D-11).
- **Resilience.** An accepted job survives process restart and an unclean shutdown (AC-21, AC-29). The submit call does not
  wait for the printer (AC-22).
- **Privacy.** Document content is kept 24 hours after completion and records 30 days (D-14).
- **Portability.** Builds and tests on the .NET 8 target without Windows-only APIs on the test path (D-19).
- **Performance.** No numeric target is set. The only requirement is the one stated in AC-22: submission latency does not
  depend on the printer.

## Open questions

None. Decisions D-1 to D-39 are logged (D-31 to D-39 are implementation-time decisions). The architect has confirmed D-3 (as amended by D-28), D-5 (as amended by D-25
and D-26), D-8 and D-12 (as amended by D-27) in `docs/plans/T-015-print-agent-pairing-and-queue.md`.

## Assumptions

1. Each till PC runs one agent and one browser profile pairs with it (D-4).
2. Printers are ESC/POS-compatible; the agent does not detect the printer's command set.
3. The Windows spooler delivers bytes unchanged when the document data type is RAW.
4. The browser can store the token in the till PWA's storage; how it does so is a client task.
5. The backend's `printers.id` is a ULID of 26 characters, which fits the identifier rules in D-6 and D-10.
6. The test project can start the host in-process and use a real `TcpListener` on loopback, as FP-220's one real-listener
   test already does.
