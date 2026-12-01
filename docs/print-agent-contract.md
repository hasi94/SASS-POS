# FlexiPOS Print Agent - HTTP contract, API version 1

The published contract between the print agent (`print-agent/`) and its clients: the Angular till and, through it, the
backend (FP-239). Behaviour is fixed by `docs/specs/T-015-print-agent-pairing-and-queue.md`; design by
`docs/plans/T-015-print-agent-pairing-and-queue.md`. Build against this document, not the agent's source.

An automated test (`ContractDocumentTests`, AC-44) reads the **Routes** table below and the agent's registered route
table, and fails if a method, path or credential column differs in either direction. Edit the table only together with
the code.

## 1. Basics

| Item | Value |
|---|---|
| Base URL | `http://127.0.0.1:9631` (port: `PrintAgent:Port`). The agent listens on the loopback interface only |
| API version | `1`, reported as `api_version` by `GET /v1/info`. Additive changes (new optional fields, new routes, new block types) keep version 1; removals and renames bump it and the path prefix |
| Encoding | Request and response bodies are UTF-8 JSON. Field names are `snake_case` |
| Timestamps | UTC, ISO 8601 with milliseconds and `Z`, e.g. `2026-10-22T08:15:30.123Z`. `null` when not set |
| Identifiers | `printerId` and `job_id`: 1 to 64 characters from `A-Za-z0-9_-`, chosen by the client. A backend ULID fits. A path id that breaks this rule names nothing, so it is 404 (`printer_not_found` / `job_not_found`); only `PUT /v1/printers/{printerId}` answers 422, because only a PUT creates something under that name |
| Query parameters | Each may be given at most once; a repeated parameter is 422 `invalid` at its name |
| Request body | At most 1 MiB. A request that carries a body must send `Content-Type: application/json` |
| Unknown fields | A request body field the route does not define is rejected (422, detail code `unknown_field`). This catches misspelt fields that would otherwise fall back to a default silently |

### Guards that run before any route

1. **Loopback.** A request whose remote address is not loopback is refused: 403 `forbidden`.
2. **Host header.** The `Host` header must name `127.0.0.1`, `localhost` or `[::1]` (any port). Anything else is 403
   `forbidden`. This defeats DNS-rebinding pages that would otherwise reach the agent as a same-origin request.
3. **CORS.** Only origins listed in `PrintAgent:AllowedOrigins` receive CORS headers. A preflight (`OPTIONS` with
   `Access-Control-Request-Method`) is answered by the CORS layer without a credential; for a listed origin it allows
   any method and header, including `Authorization`. Responses to other origins carry no CORS headers.
4. **Credential.** Every route not marked `none` in the Routes table needs `Authorization: Bearer <token>`. Without a
   valid one the answer is 401 `unauthorized` with `WWW-Authenticate: Bearer`. A path that matches no route is also
   401 without a credential, and 404 `not_found` with one.

## 2. Pairing and the credential

Pairing proves that whoever controls the browser also controls the till PC.

1. On the till PC, an administrator opens an **elevated** prompt in the agent's install folder and runs
   `FlexiPOS.PrintAgent.exe pair-code`. It prints an 8-digit code such as `4821-0937`, valid for 10 minutes and for one
   use. Generating a code voids any earlier unused code. No HTTP route can create a code.
2. The browser calls `POST /v1/pair` with the code and receives a token. The token is shown only in that response.
3. Every later call sends `Authorization: Bearer <token>`.

Exactly one token is valid at a time. Pairing again (with a new code) replaces it and the old token stops working.
`FlexiPOS.PrintAgent.exe unpair` (elevated) revokes the token and voids any unused code.

| Property | Value |
|---|---|
| Code | 8 decimal digits. Submitted as `"48210937"` or `"4821-0937"` (one hyphen after the fourth digit) |
| Code lifetime | 10 minutes (`PrintAgent:PairingCodeLifetimeMinutes`) |
| Wrong attempts | The 5th consecutive wrong code for the active code voids it; that attempt and every later one answer 429 `too_many_attempts` until a new code is generated (`PrintAgent:PairingMaxFailedAttempts`) |
| Token | 256 random bits, base64url without padding: exactly 43 characters of `A-Za-z0-9_-` |
| Storage | The agent stores a SHA-256 hash of the token and a salted PBKDF2 hash of the code, never either value |
| Logging | The token, the code and the `Authorization` header value are never logged or echoed in an error |

## 3. Error envelope

Every error response, including those from the guards, has this body:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "The request is invalid.",
    "details": [
      { "path": "content.blocks[2].align", "code": "invalid", "message": "Must be one of left, center, right." }
    ]
  }
}
```

`details` is present only for `validation_failed`. `path` names a body field in dotted form with array indexes
(`content.blocks[2].align`), a query parameter by its name (`limit`), or a route parameter by its placeholder
(`printerId`). Messages never repeat the submitted value. A 500 carries no stack trace, exception message, file path or
request content.

### Error codes

| HTTP | `code` | When |
|---|---|---|
| 400 | `bad_request` | The HTTP request itself is malformed (rejected by the server before any route) |
| 401 | `unauthorized` | Missing, malformed, wrong or revoked token. Always with `WWW-Authenticate: Bearer` |
| 401 | `invalid_code` | Pairing code wrong, already used, voided, or none was ever issued |
| 401 | `code_expired` | The pairing code matches but is older than its lifetime |
| 403 | `forbidden` | Remote address not loopback, or `Host` header not a loopback name |
| 404 | `not_found` | No such route (with a valid credential) |
| 404 | `printer_not_found` | No printer with that id |
| 404 | `job_not_found` | No job with that id |
| 405 | `method_not_allowed` | The path exists but not with this method (with a valid credential) |
| 409 | `printer_has_pending_jobs` | `DELETE` of a printer that still has jobs `queued` or `sent` |
| 409 | `job_id_conflict` | `job_id` already used with a different printer, document type, copies or content |
| 409 | `invalid_state` | Retry of a job that is not `failed` (or whose content has been purged); cancel of a job that is not `queued` |
| 413 | `payload_too_large` | Body over 1 MiB |
| 415 | `unsupported_media_type` | A body was sent without `Content-Type: application/json` |
| 422 | `validation_failed` | Any field, query or route-parameter error; see detail codes |
| 429 | `too_many_attempts` | Pairing locked after 5 consecutive wrong codes |
| 500 | `internal_error` | Unhandled failure inside the agent |
| 503 | `queue_full` | The printer already holds 1000 jobs `queued` or `sent` |

### Detail codes inside `validation_failed`

| Detail `code` | Meaning |
|---|---|
| `required` | Field missing or `null` |
| `invalid` | Wrong JSON type, malformed value, value outside an enumeration, or JSON that does not parse (`path` `$`) |
| `out_of_range` | Number or port outside its allowed range |
| `too_long` | Text longer than its limit. An empty string where text is needed is `required` |
| `not_supported` | A value the schema names but this agent does not implement: `type` `label`/`a4`, `connection` `bluetooth`, `language` `zpl`/`pdf` |
| `address_not_allowed` | Network printer address that is public, link-local, multicast, loopback or IPv6 |
| `unknown_field` | Field not defined for this route or block type |

## 4. Routes

| Method | Path | Credential | Success | Purpose |
|---|---|---|---|---|
| GET | `/health` | none | 200 | Liveness |
| GET | `/v1/info` | none | 200 | Name, version, API version, paired flag |
| POST | `/v1/pair` | none | 200 | Exchange a one-time code for the token |
| GET | `/v1/status` | bearer | 200 | Agent and printer health, for the heartbeat |
| GET | `/v1/discovered-printers` | bearer | 200 | Printers installed in the Windows spooler |
| GET | `/v1/printers` | bearer | 200 | Registered printers |
| GET | `/v1/printers/{printerId}` | bearer | 200 | One registered printer, optionally re-probed |
| PUT | `/v1/printers/{printerId}` | bearer | 201 / 200 | Register or update a printer |
| DELETE | `/v1/printers/{printerId}` | bearer | 204 | Remove a printer with no pending jobs |
| POST | `/v1/jobs` | bearer | 202 / 200 | Submit a print job |
| GET | `/v1/jobs` | bearer | 200 | Print log, newest first |
| GET | `/v1/jobs/{jobId}` | bearer | 200 | One job with its attempt history |
| POST | `/v1/jobs/{jobId}/retry` | bearer | 200 | Return a `failed` job to the queue |
| POST | `/v1/jobs/{jobId}/cancel` | bearer | 200 | Cancel a `queued` job |

### GET /health

200 `{"status":"ok"}`. No other errors than the guards.

### GET /v1/info

200:

```json
{ "name": "FlexiPOS Print Agent", "version": "0.1.0", "api_version": 1, "paired": false }
```

### POST /v1/pair

Request: `{"code": "4821-0937", "client_name": "Till 1 - Chrome"}`. `code` required; `client_name` optional, 1 to 100
characters, stored for diagnostics only.

200 (with `Cache-Control: no-store`):

```json
{ "token": "q3Jx...43 characters...", "paired_at": "2026-10-22T08:15:30.123Z" }
```

Errors: 401 `invalid_code`, 401 `code_expired`, 429 `too_many_attempts`, 422 `validation_failed` (missing code, or not 8
digits), 415, 413. A request with no code never pairs, even when the agent is unpaired.

### GET /v1/status

200:

```json
{
  "agent_version": "0.1.0",
  "os": "Microsoft Windows 10.0.26300",
  "queue_depth": 3,
  "last_error": "connect_refused: No connection could be made ...",
  "printers": [
    { "id": "01JB8X...", "status": "online", "last_seen_at": "2026-10-22T08:15:00.000Z", "last_error": null }
  ]
}
```

`queue_depth` counts jobs `queued` or `sent` across all printers. `last_error` is the error of the most recent failed
delivery attempt still on record, or `null`. The client relays this object as the `agent_heartbeats` row
(database.md section 6.17); `printers` is that row's JSON column.

### GET /v1/discovered-printers

200 `{"printers":[{"name":"EPSON TM-T82III Receipt","is_default":true,"driver_name":"EPSON TM-T82III Receipt5"}]}`.
An empty list when none are installed and on a non-Windows host; never an error for "none".

### GET /v1/printers

200 `{"printers":[Printer, ...]}`, ordered by `created_at`, then `id`.

### GET /v1/printers/{printerId}

Query `refresh=true` probes the printer before answering (skipped if a delivery to it is in progress, in which case the
stored state is returned). `refresh` accepts only `true` or `false`; any other value, or the parameter given twice, is
422 `invalid` at path `refresh` (checked before the printer is looked up). 200 `Printer`. 404 `printer_not_found`,
including for a malformed `printerId`.

### PUT /v1/printers/{printerId}

Request (an idempotent upsert; send the whole record each time):

```json
{
  "name": "Front counter",
  "type": "receipt",
  "connection": "network",
  "address": "192.168.1.50",
  "model": "TM-T82III",
  "language": "escpos",
  "paper_width_mm": 80,
  "chars_per_line": 42
}
```

| Field | Rule |
|---|---|
| `name` | Required, 1 to 100 characters |
| `type` | Required: `receipt`, `kitchen`, `bar`. `label`, `a4`: `not_supported` |
| `connection` | Required: `network`, `usb`, `os_driver`. `bluetooth`: `not_supported`. `usb` and `os_driver` both print through the Windows spooler |
| `address` | Required. `network`: `host` or `host:port`, port 1 to 65535, default 9100; host is an IPv4 literal in 10/8, 172.16/12 or 192.168/16, or a hostname that must resolve only to such addresses when the agent connects. `usb`/`os_driver`: the Windows printer name, 1 to 255 characters; a name not currently installed is accepted |
| `model` | Optional, up to 100 characters |
| `language` | Optional, default `escpos`. `zpl`, `pdf`: `not_supported` |
| `paper_width_mm` | Optional, `58` or `80`, default `80` |
| `chars_per_line` | Optional, 20 to 80; default 42 for 80 mm, 32 for 58 mm |

`printerId` (route) must match the identifier rule, otherwise 422 with `path` `printerId` (PUT only; every other route
answers a malformed id with 404). Network addresses are stored
and returned normalised to `host:port`. Loopback addresses are accepted only when
`PrintAgent:AllowLoopbackPrinterAddresses` is true, which only tests set.

201 `Printer` on create (with `Location: /v1/printers/{printerId}`), 200 `Printer` on update. An update keeps the
printer's current `status`, `last_seen_at`, `last_error` and its queued jobs. Every accepted PUT, create or update,
starts a probe in the background and answers without waiting for it: the response is the stored record with the status
as it was (`unknown` for a new printer), and the probe result appears on a later read. Nothing is stored when the
request is rejected.

### DELETE /v1/printers/{printerId}

204 with no body. 409 `printer_has_pending_jobs` if any job for it is `queued` or `sent` (nothing removed).
404 `printer_not_found`, including for a malformed `printerId`. Job records for a deleted printer stay in the log until retention removes them.

### POST /v1/jobs

Request:

```json
{
  "job_id": "01JB8Z7Q4M2R5T9V0W1X2Y3Z4A",
  "printer_id": "01JB8X1C2D3E4F5G6H7J8K9M0N",
  "document_type": "receipt",
  "copies": 1,
  "content": { "format": "document", "blocks": [ { "type": "text", "text": "Thank you" }, { "type": "cut" } ] }
}
```

| Field | Rule |
|---|---|
| `job_id` | Required, identifier rule. The idempotency key |
| `printer_id` | Required; must name a registered printer (else 404 `printer_not_found`) |
| `document_type` | Required: `receipt`, `kot`, `bot`, `drawer` |
| `copies` | Optional, 1 to 10, default 1 |
| `content` | Required; see section 6 |

202 `Job` with `status` `queued`: the job is committed to disk before this response. The agent never waits for the
printer.

Idempotency: if `job_id` already exists and `printer_id`, `document_type`, `copies` and `content` are all the same
(compared after parsing, so whitespace and key order do not matter), the answer is **200** with the existing `Job` in its
current state and nothing more is printed. If any of them differs: 409 `job_id_conflict`, original unchanged. The
guarantee lasts as long as the job record (30 days after it finishes); after that the id is new again.

Errors: 404 `printer_not_found`, 409 `job_id_conflict`, 413, 415, 422 `validation_failed` (with the path of the
offending field, e.g. `content.blocks[3].lines`), 503 `queue_full`. Nothing is stored when a request is rejected. A
document that passes validation always renders, so rendering never turns into a later `failed` job.

### GET /v1/jobs

Query: `status` (one job status), `printer_id`, `limit` (1 to 200, default 50), each at most once. Errors are 422 with
the parameter name as `path`: an unknown status, a malformed `printer_id` or a `limit` that is not a whole number is
`invalid`; a `limit` outside 1 to 200 is `out_of_range`; a repeated parameter is `invalid`. 200 `{"jobs":[Job, ...]}`,
newest submission first. No paging beyond `limit` in version 1.

### GET /v1/jobs/{jobId}

200 `Job`. 404 `job_not_found`, including for a malformed `jobId`.

### POST /v1/jobs/{jobId}/retry

No body. For a `failed` job: back to `queued` with a fresh full set of attempts, earlier history kept; 200 `Job`. A
retry is **not** subject to the 1000-pending limit: the job is already stored, so it is re-queued even if the printer
then holds more than 1000 jobs `queued` or `sent`; only new submissions get 503 `queue_full`. Any other state, or a job
whose content has been purged (24 hours after it failed): 409 `invalid_state`. 404 `job_not_found`, including for a
malformed `jobId`.

### POST /v1/jobs/{jobId}/cancel

No body. For a `queued` job (including one waiting out a retry delay): `cancelled`, never delivered; 200 `Job`. `sent`,
`printed`, `failed`, `cancelled`: 409 `invalid_state`, unchanged. 404 `job_not_found`, including for a malformed
`jobId`.

## 5. Models

### Printer

```json
{
  "id": "01JB8X1C2D3E4F5G6H7J8K9M0N",
  "name": "Front counter",
  "type": "receipt",
  "connection": "network",
  "address": "192.168.1.50:9100",
  "model": "TM-T82III",
  "language": "escpos",
  "paper_width_mm": 80,
  "chars_per_line": 42,
  "status": "online",
  "last_seen_at": "2026-10-22T08:15:00.000Z",
  "last_error": null,
  "created_at": "2026-10-20T09:00:00.000Z",
  "updated_at": "2026-10-20T09:00:00.000Z"
}
```

Field names and enumerations follow `printers` in database.md section 6.17.

**Printer status** (`unknown`, `online`, `offline`, `error`):

| Status | Network printer | Spooler printer (`usb`, `os_driver`) |
|---|---|---|
| `unknown` | Never probed; or a probe failed unexpectedly inside the agent (`io_error`) | Never probed; spooler state not mapped; the spooler could not be asked (`spooler_error`); or the host has no Windows spooler (no error text) |
| `online` | TCP connect succeeded, or the last delivery succeeded | Spooler reports ready, idle or printing |
| `offline` | Connect refused or timed out; any other connect failure; or the host name could not be resolved (`io_error`) | Spooler reports work-offline or offline; or no installed printer has that name |
| `error` | Connected, then the printer stopped taking data (`write_timeout`) or the connection failed during the write (`io_error`); the address is not allowed when the agent connects (`address_not_allowed`); or the stored address no longer parses (`io_error`) | Spooler reports paper out, paper jam, door open or error |

Health is refreshed every 30 seconds (`PrintAgent:ProbeIntervalSeconds`), after every delivery attempt, after every
`PUT`, and on `?refresh=true`. For a network printer the delivery attempt itself is the probe, so the agent never opens
a second connection to a printer it is printing to. A probe is a TCP connect and close only; it does not query the
device. A spooler printer is probed by asking the Windows spooler for its state, including after a delivery attempt.

`last_seen_at` is set whenever the printer is found `online`. `last_error` follows these rules:

- `offline` and `error` set it to the text that explains them (see "Error text" below).
- `online` clears it, unless the same update supplies one. The one case that does: after a **failed delivery to a
  spooler printer**, the delivery's error text is kept as `last_error` whatever the spooler probe that follows finds,
  even `online`.
- `unknown` sets it to the explaining text if there is one, and clears it otherwise (a probe on a host with no spooler).

Spooler `last_error` texts, so a client can show them as they are:

| Spooler state | `status` | `last_error` |
|---|---|---|
| Paper out / paper jam / door open / other error | `error` | `spooler_error: paper out`, `spooler_error: paper jam`, `spooler_error: door open`, `spooler_error: the printer driver reports an error` |
| Offline or work-offline | `offline` | `spooler_error: the printer is offline in Windows.` |
| No installed printer with that name | `offline` | `spooler_error: no installed printer is named '<name>'.` |
| The spooler could not be asked | `unknown` | `spooler_error: could not read the printer state: <detail>` |
| No Windows spooler on this host | `unknown` | `null` |

### Job

```json
{
  "job_id": "01JB8Z7Q4M2R5T9V0W1X2Y3Z4A",
  "printer_id": "01JB8X1C2D3E4F5G6H7J8K9M0N",
  "document_type": "receipt",
  "copies": 1,
  "status": "printed",
  "attempts": 2,
  "last_error": null,
  "next_attempt_at": null,
  "created_at": "2026-10-22T08:15:30.123Z",
  "printed_at": "2026-10-22T08:15:32.140Z",
  "history": [
    { "attempt": 1, "at": "2026-10-22T08:15:30.130Z", "outcome": "failed", "error": "connect_refused: ..." },
    { "attempt": 2, "at": "2026-10-22T08:15:32.135Z", "outcome": "succeeded", "error": null }
  ]
}
```

The job view never contains the document or the raw bytes.

**Job status** - the same enumeration as `print_jobs.status`:

| Status | Meaning | Next |
|---|---|---|
| `queued` | Accepted and on disk; waiting for its turn or for `next_attempt_at` | `sent`, `cancelled` |
| `sent` | A delivery attempt is in progress | `printed`, `queued` (retry delay), `failed` |
| `printed` | The transport accepted the whole job. Network printer: the printer's own TCP stack accepted every byte (the agent sends with no kernel send buffer, so a write completes only as the printer takes the data; a printer that stops reading ends in `write_timeout`, not `printed`). Spooler printer: the Windows spooler accepted the document. **Not** proof that paper came out | terminal |
| `failed` | All attempts used. No further automatic attempt | `queued` via retry |
| `cancelled` | Cancelled while `queued`; never delivered | terminal |

**Attempt outcome**: `succeeded`, `failed`, `interrupted` (the attempt never recorded an outcome: the agent stopped
while it was in progress, or the agent could not record its result. The job was put back in the queue, either when the
agent started again or when its printer's queue next found it still `sent` at the head. It may be delivered again).

**Error text** (`last_error`, `history[].error`, printer `last_error`) starts with a stable code followed by `: ` and a
human-readable detail. Only the code is stable; the detail is for people. Every code below is a transient failure: the
job is retried as described under "Delivery semantics".

For a **network** printer the failure also sets the printer's status, as in the last column. For a **spooler** printer
the status after any attempt comes from the spooler probe that follows it, and a failure's text is kept as the
printer's `last_error`.

| Code | Cause | Network printer status set |
|---|---|---|
| `connect_refused` | The network printer refused the connection | `offline` |
| `connect_timeout` | No answer to the connect within the connect timeout | `offline` |
| `write_timeout` | Network: connected but the printer stopped taking data. Spooler: the spooler did not accept the document in time | `error` |
| `address_not_allowed` | At connect time the address, or any address the host name resolves to, is outside the allowed ranges | `error` |
| `io_error` | Host name not resolvable or resolving to nothing, or another connect failure | `offline` |
| `io_error` | The connection failed during the write, or the stored address no longer parses | `error` |
| `io_error` | Job-side problems: the printer is no longer registered, the job's content is no longer stored, an unexpected failure inside the agent | job only |
| `spooler_error` | The spooler refused the document (delivery), or reported the states listed above (probe) | spooler printers only |
| `spooler_unavailable` | Delivery to a spooler printer on a host with no Windows spooler | spooler printers only (`unknown`) |
| `interrupted` | See attempt outcome | job only |

### Delivery semantics

- **At-least-once.** A job that was `sent` when the agent stopped or crashed is re-queued on start and delivered again,
  so a crash mid-write can print a receipt twice. The same applies to a `sent` job a printer's queue finds at its head
  with no delivery behind it. An accepted job is never silently dropped.
- **Retry.** Transient failures (every failure above) retry after 2 s, 5 s, 15 s, 60 s, 300 s, at most 6 attempts in
  total (`PrintAgent:RetryDelaysSeconds`, `PrintAgent:MaxAttempts`). `attempts` counts every attempt over the job's life,
  including those before a manual retry.
- **Order.** Strict first-in-first-out per printer. A job waiting out a retry delay holds back later jobs for the same
  printer; a `failed` or `cancelled` job does not. Printers are independent: a jammed printer never delays another.
- **Copies.** The rendered document (or the raw bytes) is repeated `copies` times and sent as one write, so a job is
  delivered whole or not at all.
- **Network printers.** `printed` means the printer's TCP stack accepted every byte; the data may still be in the
  printer's own buffer. A stalled printer blocks the write and the attempt fails with `write_timeout` after the write
  timeout, so the job stays in the agent's queue.
- **Spooler printers.** `printed` means the Windows spooler accepted the document. Windows then holds it in its own queue
  until the device takes it, so a paper-out USB printer often still reports `printed` from the agent's side.

## 6. Content

`content.format` is `document` (structured, rendered by the agent) or `raw` (bytes sent unchanged).

### 6.1 Raw

```json
{ "format": "raw", "data_base64": "G0AbYQFIZWxsbwoKHVZCAA==" }
```

`data_base64` is standard base64 (RFC 4648 section 4, with padding). Empty or invalid: 422. The decoded bytes are sent
exactly as given, `copies` times, with nothing added: no initialise, no code page, no cut.

### 6.2 Document

```json
{
  "format": "document",
  "blocks": [
    { "type": "text", "text": "FLEXIPOS DEMO", "align": "center", "bold": true },
    { "type": "row", "left": "Tea x2", "right": "300.00" },
    { "type": "rule", "char": "=" },
    { "type": "feed", "lines": 3 },
    { "type": "cut", "mode": "partial" },
    { "type": "drawer" }
  ]
}
```

`blocks` must hold at least one block. Each block allows only its own fields. Rendering uses the printer's
`chars_per_line` at delivery time.

| Block | Fields | Layout |
|---|---|---|
| `text` | `text` (required, non-empty), `align` (`left` default, `center`, `right`), `bold` (default `false`) | Wrapped at word boundaries to `chars_per_line`; a word longer than the line is split at the line width; `\n` starts a new line; the printer aligns each line |
| `row` | `left`, `right` (strings, at least one non-empty), `bold` (default `false`) | If both fit with one space between, the right part ends exactly at the last column. Otherwise the left part wraps at `chars_per_line - len(right) - 1` and the right part stays on the first line. If the right part alone is longer than `chars_per_line - 2`, the left part is printed wrapped to the full width, then the right part wrapped and padded on the left so each of its lines ends at the last column |
| `rule` | `char` (exactly one character, default `-`; anything else is 422 `invalid` at `content.blocks[i].char`) | The character repeated `chars_per_line` times. Carriage return and every other control character print as a line of `?`; tab and `\n` print as a line of spaces |
| `feed` | `lines` (0 to 20, required) | That many empty lines |
| `cut` | `mode` (`partial` default, `full`) | Feeds to the cutter and cuts |
| `drawer` | none | Cash drawer kick on pin 2 |

No printed line is ever longer than `chars_per_line`. A document is not cut unless it contains a `cut` block.

### 6.3 Bytes the renderer emits

| Where | Bytes (hex) | ESC/POS |
|---|---|---|
| Start of each copy | `1B 40` | `ESC @` initialise |
| Start of each copy | `1B 74 13` | `ESC t 19` select code page PC858 |
| `text` block | `1B 61 n` then `1B 45 b`, then each line's bytes followed by `0A` | `ESC a n` (0 left, 1 center, 2 right), `ESC E b` (0 off, 1 on), LF |
| `row` block | `1B 61 00`, `1B 45 b`, then each line followed by `0A` | left alignment, bold, LF |
| `rule` block | `1B 61 00`, `1B 45 00`, the character `chars_per_line` times, `0A` | |
| `feed` block | `0A` repeated `lines` times | LF |
| `cut` partial | `1D 56 42 00` | `GS V 66 0` feed to cut position, partial cut |
| `cut` full | `1D 56 41 00` | `GS V 65 0` feed to cut position, full cut |
| `drawer` | `1B 70 00 19 FA` | `ESC p 0 25 250` pulse pin 2, 50 ms on, 500 ms off |

### 6.4 Text encoding

Text is encoded in code page 858 (Latin-1 with the euro sign). A letter followed by a combining accent is first composed
into one character where Unicode allows (`e` + combining acute becomes `é`). Each Unicode character that CP858 cannot
represent is printed as one `?`: this includes **Sinhala and Tamil**, emoji and most symbols. Tab becomes a space,
carriage return is removed, and every other control character becomes `?`, so text can never inject printer commands.
In `text` blocks `\n` starts a new line; in `row` parts and a `rule` character it becomes a space. A `rule` character
that is a carriage return prints as `?`, because removing it would leave nothing to repeat. Rendering never fails. To print Sinhala or Tamil today, render the text to an ESC/POS raster image on the client and send it as `raw`.

## 7. Defaults and limits

| Setting | Default | Configuration key |
|---|---|---|
| Listening port | 9631 | `PrintAgent:Port` |
| Allowed browser origins | none | `PrintAgent:AllowedOrigins` |
| Data directory | `%ProgramData%\FlexiPOS\PrintAgent` | `PrintAgent:DataDirectory` |
| Loopback printer addresses | refused | `PrintAgent:AllowLoopbackPrinterAddresses` (tests only) |
| Pairing code lifetime | 10 minutes | `PrintAgent:PairingCodeLifetimeMinutes` |
| Wrong pairing codes before lock | 5 | `PrintAgent:PairingMaxFailedAttempts` |
| Request body | 1 MiB | `PrintAgent:MaxRequestBodyBytes` |
| Copies per job | 1 to 10 | fixed |
| Pending jobs per printer (`queued` + `sent`) | 1000 | `PrintAgent:MaxPendingJobsPerPrinter` |
| Attempts per job (per round) | 6 | `PrintAgent:MaxAttempts` |
| Retry delays | 2, 5, 15, 60, 300 s (the last repeats if attempts exceed delays + 1) | `PrintAgent:RetryDelaysSeconds` |
| Probe interval | 30 s | `PrintAgent:ProbeIntervalSeconds` |
| Network connect timeout | 5 s | `PrintAgent:ConnectTimeoutSeconds` |
| Write timeout (network and spooler) | 10 s | `PrintAgent:WriteTimeoutSeconds` |
| Job content kept after finishing | 24 hours | `PrintAgent:ContentRetentionHours` |
| Job record and history kept after finishing | 30 days | `PrintAgent:RecordRetentionDays` |
| Default network port | 9100 | fixed |
| Paper width | 80 mm (58 allowed) | per printer |
| Characters per line | 42 at 80 mm, 32 at 58 mm (20 to 80 allowed) | per printer |
| Feed lines per block | 0 to 20 | fixed |

"Finishing" means reaching `printed`, `failed` or `cancelled`.

## 8. Limitations in API version 1

- Label printing (ZPL) and A4/PDF output: `type` `label`/`a4` and `language` `zpl`/`pdf` are `not_supported`.
- Bluetooth printers are `not_supported`.
- **Sinhala and Tamil text print as `?`** (section 6.4). Rasterised text is a follow-up.
- No barcodes, QR codes, logos, images or double-size text in the document model; use `raw`.
- `printed` means the transport accepted the job (a network printer's TCP stack took every byte, or the Windows
  spooler took the document), not that paper came out. No ESC/POS real-time status (`DLE EOT`).
- The cash drawer pin (2) and the code page (PC858, `ESC t 19`) are fixed; per-printer `settings` are a follow-up. Some
  non-Epson printers number PC858 differently.
- IPv6 printer addresses are not accepted.
- One paired browser per agent; no named or multiple credentials.
- No routing rules: the client chooses the printer for each job.
- No server push: clients poll `GET /v1/jobs/{jobId}` or `GET /v1/status`.
- The agent does not answer Private Network Access / Local Network Access preflight headers; any browser permission for
  a public origin to reach `127.0.0.1` is the client task's concern (FP-239).
- No MSI installer, auto-update, code signing or backend relay jobs yet.
