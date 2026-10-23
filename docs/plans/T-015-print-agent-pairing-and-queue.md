# Plan: T-015 Print agent - pairing, printer registry, durable queue and ESC/POS output

Spec: `docs/specs/T-015-print-agent-pairing-and-queue.md` (AC-1 to AC-46) · Decisions:
`docs/decisions/T-015-print-agent-pairing-and-queue.md` (D-1 to D-19) · Contract (deliverable of this task, written
with this plan): `docs/print-agent-contract.md` · Backlog: FP-239, print-agent half · Branch
`ai/T-015-print-agent-pairing-and-queue`.

## Measured on this machine, 2026-10-22, by `architect`

Everything else in this plan is design, not measurement.

| # | What | Command / method | Result |
|---|---|---|---|
| M1 | Baseline | `dotnet test` in `print-agent/` | 10 passed, 0 failed |
| M2 | NuGet reachable | `curl https://api.nuget.org/v3-flatcontainer/microsoft.data.sqlite/index.json` | HTTP 200 |
| M3 | SQLite restores and runs on net8.0 with `TreatWarningsAsErrors` | scratch console project with `Microsoft.Data.Sqlite` 8.0.11, WAL + `synchronous=FULL` | restored, built, ran |
| M4 | **SQLite native library advisory** | `dotnet list package --vulnerable --include-transitive` on M3 | transitive `SQLitePCLRaw.lib.e_sqlite3` 2.1.6: **High**, GHSA-2m69-gcr7-jv3q. Restore did not fail, so the build would not have caught it |
| M5 | Advisory fix | same, after adding a direct `SQLitePCLRaw.bundle_e_sqlite3` 2.1.14 reference | "no vulnerable packages"; all four SQLitePCLRaw packages resolve to 2.1.14; ran |
| M6 | CP858 | `Encoding.GetEncoding(858, new EncoderReplacementFallback("?"), ...)` after registering `CodePagesEncodingProvider` (in the shared framework, no package) | `€` -> `0xD5`; Sinhala and Tamil -> `?` each; an emoji -> `??` (one per UTF-16 unit) |
| M7 | CP858 default fallback | `Encoding.GetEncoding(858)` with no fallback argument | **best-fit**: `ā` -> `a`, `ł` -> `l`. The default would silently change text, so the explicit fallback is mandatory |
| M8 | Directory ACL without elevation | `DirectorySecurity`, protected, SYSTEM + Administrators + current user, inheritable; then write and read a file | worked, non-elevated |
| M9 | Platform analyzer | the same ACL code inside a lambda reachable outside `OperatingSystem.IsWindows()` | **CA1416 is a build error** here (`TreatWarningsAsErrors`) |
| M10 | Test clock | `Microsoft.Extensions.TimeProvider.Testing` 8.10.0; `Task.Delay(300 s, fake)` then `fake.Advance(300 s)` | restored; the delay completed with no real wait |
| M11 | Existing advisories | `dotnet list package --vulnerable --include-transitive` on `print-agent/` | agent project clean; **test project** already has transitive `System.Net.Http` 4.3.0 and `System.Text.RegularExpressions` 4.3.0 (High). Pre-existing, test-only, not this task's |
| M12 | CI | `ls .github/workflows` | **no workflows exist**. "[AUTO] run in CI" today means `dotnet test` on this machine |

Not measured, and not to be quoted as measured: PBKDF2 cost per verify, `publish.ps1` single-file output with the
native SQLite library inside, any real spooler or printer behaviour, the Windows delay before a refused loopback
connect reports failure, ASP.NET Core's CORS preflight short-circuit (from framework knowledge; step 4 tests it).

## As built: where the implementation departs from this plan (added 2026-10-23, after `e65d479`)

The steps below are kept as planned. Where the built agent differs, the decision log (D-31 to D-38) and
`docs/print-agent-contract.md` are authoritative; this list only points at them.

- **D-31, network `printed`.** The production TCP connector sets `SendBufferSize = 0`, so a network job is `printed`
  only when the printer's TCP stack has accepted every byte. The plan's "written and flushed to the socket" (answer 4,
  step 8) understated the problem. The lead measured that a stalled peer otherwise lets a 32 MiB or 256 MiB send
  complete in milliseconds. That is the lead's measurement, not one of M1 to M12.
- **D-32.** Retry does not check the 1000-pending limit.
- **D-33.** `refresh` accepts only `true`/`false`; a repeated `refresh`, `status`, `printer_id` or `limit` is 422.
- **D-34.** Every PUT probes in the background, not only one that changes `connection` or `address` (step 6 amended).
- **D-35.** An `online` result clears `last_error` unless the same update supplies one (step 9's rule was incomplete).
- **D-36.** Besides start-up recovery (A-6), a lane that finds a leftover `sent` job at its head records it
  `interrupted` and re-queues it.
- **D-37.** A `rule.char` of carriage return prints as `?`.
- **D-38.** A malformed path id is 404 on every route except `PUT /v1/printers/{printerId}` (422).
- **Failure mapping.** Unresolvable host and other connect failures are `io_error`/offline. A failure while writing,
  and a stored address that no longer parses, are `io_error`/error. `address_not_allowed` at connect time is error.
  Spooler failures and probe texts are as listed in contract section 5.

## Approach summary

One project plus the test project, as today. The ASP.NET Core host gains feature folders (`Http`, `Storage`, `Pairing`,
`Printers`, `Transports`, `Rendering`, `Queue`) wired from `Program.cs`. All state lives in **one SQLite database**
(`agent.db`) in `PrintAgent:DataDirectory`, opened with WAL, `synchronous=FULL` and `secure_delete=ON`, through plain
ADO.NET (`Microsoft.Data.Sqlite`), no ORM. A job is committed to that file before `POST /v1/jobs` answers.

The **local pairing and unpair commands are verbs on the same executable** (`FlexiPOS.PrintAgent.exe pair-code`,
`unpair`). They do not talk to the running service at all: they open the same database, which sits in a data directory
whose ACL admits only SYSTEM, Administrators (elevated) and the agent's own account. The code is stored only as a salted
PBKDF2 hash; the service reads pairing state from the database on every request, so a new code or an unpair takes
effect at once. The class that mints codes is **not registered in the web host's container**, so no endpoint can reach
it.

Authentication is **default-deny**: a middleware after routing demands a valid bearer token unless the matched
endpoint carries a `PublicEndpoint` marker, which only `/health`, `/v1/info` and `/v1/pair` have. Delivery runs in one
**lane per printer** (a long-running task, FIFO by insertion order, independent of other lanes), driven by an injected
`TimeProvider`. Hardware sits behind `IPrinterTransportFactory` and `ISpooler`; network printers use a real TCP
transport that tests aim at a loopback `TcpListener`. ESC/POS rendering is a pure function with golden files.

## Answers to `ba`'s FOR ARCHITECT notes

**(1) How the local commands reach the running service (D-3).** They do not need to. `pair-code` and `unpair` are
command-line verbs of the agent executable that open the agent's SQLite database directly and write the pairing row in a
transaction; the service reads that row per request. Access control is the data directory's ACL (D-17): SYSTEM,
BUILTIN\Administrators and the identity the process runs as, inheritance off. A non-elevated user cannot open the file,
so the command fails with "run from an elevated prompt", which is exactly D-3's "run by a Windows administrator".

- *No plaintext code on disk:* the code is held in memory by the command, printed to its console, and stored as
  `PBKDF2-SHA256(salt, code)` with a random 16-byte salt. The token is stored as `SHA-256(token)`. AC-8's test scans
  every file in the data directory (including `-wal` and `-shm`) for the token and the code.
- *No endpoint issues codes:* the minting class `PairingCodeIssuer` is constructed only by `AdminCli`; it is not in
  DI. A test asserts the web host cannot resolve it, and the route-set test (AC-2/AC-44) pins the full route list.
- *Honest limit:* an 8-digit code has 10^8 values, so anyone who can read the database during the code's 10 minutes
  could brute-force the hash offline; PBKDF2 slows this but does not prevent it. Reading the database already requires
  the rights to run `pair-code`, so this is not an escalation. The real control is the ACL.
- *Rejected:* a named pipe with an ACL (more code, Windows-only ACL APIs on the hot path, the service must be running to
  pair, and a pre-created pipe can be squatted); a request-file drop (no reply channel without writing the code to
  disk); an HTTP admin route restricted to loopback (any web page the till browses can reach loopback - the exact thing
  D-3 forbids).

**(2) D-5 and D-8.** Both confirmed. D-5 amended in three small ways, all in the contract: the renderer emits
`ESC t 19` (select PC858) after `ESC @`, without which the euro sign and most accented letters print as the printer's
default code page; alignment is spelt `center`; tab, CR and every control character are neutralised so document text
can never inject printer commands. D-8 confirmed as written; `attempts` counts every attempt over the job's life and a
manual retry opens a fresh round of `MaxAttempts`.

**(3) D-11 address policy, injectable.** `IPrinterAddressPolicy.IsAllowed(IPAddress)`; the default
`PrivateNetworkAddressPolicy` allows 10/8, 172.16/12, 192.168/16 and, only when
`PrintAgent:AllowLoopbackPrinterAddresses` is true, 127/8. It unwraps IPv4-mapped IPv6 first and refuses all other
IPv6. It is applied twice: at registration to IPv4 literals and to the name `localhost`; and at connect time to
**every** address a hostname resolves to, after which the transport connects to the vetted address itself, so a DNS
answer cannot change between check and connect. The resolver is injectable too (`IHostResolver`), so no test resolves a
real name.

**(4) D-7 and D-12.** D-7 confirmed, with one sentence added to the contract: for spooler printers `printed` means the
Windows spooler accepted the document, and Windows then queues it itself. D-12 confirmed with one amendment: for a
**network** printer the delivery attempt itself is the post-delivery probe (success -> `online`; refused or connect
timeout -> `offline`; write timeout -> `error`), because many ESC/POS network printers accept one TCP connection at a
time and a probe opened beside a delivery would report a false `offline`. Background probes and `?refresh=true` skip a
printer whose lane is mid-delivery (a per-printer gate). Spooler printers are probed by asking the spooler.

**(5) AC-44's test.** `ContractDocumentTests` reads the real `docs/print-agent-contract.md`, located by walking up from
the test assembly's directory until `docs/print-agent-contract.md` exists (failing, not skipping, if it is not found),
parses the rows of the **Routes** table only, and reads the real `EndpointDataSource` of the in-memory host. It compares
the sets of `(method, path, credential)`. Negative controls, on the real data, not fixtures: remove one parsed row and
assert the diff names it; remove one registered route and assert the diff names it; flip one credential cell and assert
the diff names it. It also asserts the parsed table has 14 rows, so a broken parser cannot yield a vacuous pass.

**(6) Wire names.** Changed from the spec's proposals; `ba` should align the spec text:

| Spec says | Contract says | Why |
|---|---|---|
| `GET /v1/printers/discovered` | `GET /v1/discovered-printers` | With the spec's path, `PUT /v1/printers/discovered` would register a printer whose `GET` then answers discovery. Literal and parameter segments must not overlap |
| `apiVersion` (AC-1) | `api_version` | D-10 sets `snake_case` on the wire; one convention |
| `jobId` in bodies (AC-21, 23, 31) | `job_id` | Same. The path placeholders stay `{printerId}` and `{jobId}`; they are not on the wire |
| (unnamed) feed count, cut kind, rule character | `lines`, `mode`, `char` | Contract section 6.2 |
| (unnamed) raw data field | `data_base64` | As the spec already wrote in AC-38 |

## Decisions made in this plan

| # | Decision | Reason |
|---|---|---|
| A-1 | Storage: one SQLite file via `Microsoft.Data.Sqlite` 8.0.11 **plus a direct `SQLitePCLRaw.bundle_e_sqlite3` 2.1.14** reference | Durable, transactional, cross-process safe (needed by the CLI verbs), queryable for the log and retention. M3-M5. The direct pin exists only to clear M4 |
| A-2 | Connections opened per operation with `Pooling=False`; pragmas `journal_mode=WAL` (persistent), `synchronous=FULL`, `foreign_keys=ON`, `busy_timeout=5000`, `secure_delete=ON` per connection | No file handle outlives an operation, so test directories delete cleanly and the CLI never contends with a cached handle. `secure_delete` zeroes purged receipt content (D-14) |
| A-3 | Local commands share the database; no IPC (answer 1) | Smallest mechanism meeting D-3 |
| A-4 | Data directory secured at startup on Windows: protected DACL with SYSTEM, Administrators, current identity, inheritable; refuse to start if it already exists with an owner outside those three. Off Windows: create with mode 0700 | D-17. Including the current identity is what lets tests and a developer's `dotnet run` work without elevation (M8) |
| A-5 | Single-instance lock file `agent.lock` (opened `FileShare.None`) held by the service for its lifetime; the CLI does not take it | Recovery re-queues `sent` jobs at start; a second instance on the same directory must not re-queue a job the first is printing |
| A-6 | Interrupted-job recovery runs in the DI factory of the service's `JobStore` singleton, after taking the lock; never in the CLI | Runs exactly once, before any job is read, whatever order hosted services and the server start in |
| A-7 | Default-deny auth middleware keyed on a `PublicEndpoint` metadata marker; unmatched paths need a credential too | A route added later without thought is protected (AC-2) |
| A-8 | Host-header check (`localhost`, `127.0.0.1`, `[::1]`) added to `LoopbackOnlyMiddleware`; 403 `forbidden` with the envelope | Defeats DNS rebinding, which would otherwise make a hostile page same-origin with the agent |
| A-9 | Requests with a body must be `application/json` (415 otherwise) | A cross-origin "simple" `text/plain` POST skips the CORS preflight; this forces one, so a web page cannot burn pairing attempts |
| A-10 | Bodies are parsed by hand from `JsonDocument` into domain records with a path-tagged error list; unknown fields rejected; malformed JSON is 422 `validation_failed` at path `$` | Exact paths for AC-30/AC-39, no framework 400 problem-details bodies, and a misspelt optional field cannot fall back to a default silently |
| A-11 | `copies` optional, default 1. Idempotency fingerprint = SHA-256 over printer, document type, copies, format and the canonical content (parsed model with defaults filled, re-serialised in fixed order; raw = decoded bytes) | "Identical" means semantically identical; a key-order difference is not a conflict |
| A-12 | Render at delivery, using the printer's current `chars_per_line`; validation at submission guarantees rendering cannot fail | Content stored once; a corrected printer width applies to queued jobs |
| A-13 | Lane per printer; head = lowest `seq` with status `queued` or `sent`; claim by conditional `UPDATE ... WHERE status='queued'` | FIFO with no head-of-line blocking from `failed`/`cancelled` (D-9), and an atomic race with cancel |
| A-14 | Shutdown leaves an in-flight job `sent` with no attempt outcome; recovery at next start records outcome `interrupted` and re-queues it | One code path for crash and stop; at-least-once (D-8) |
| A-15 | Pairing: code `RandomNumberGenerator.GetInt32(0, 10^8)` formatted 8 digits; stored as PBKDF2-SHA256, 100 000 iterations, 16-byte salt; token 32 random bytes as 43-character base64url; stored SHA-256; compared with `CryptographicOperations.FixedTimeEquals`. Pair attempts serialised by a `SemaphoreSlim` plus a write transaction | D-3, D-4, D-15; parallel guesses cannot exceed the attempt limit |
| A-16 | Code accepted as `12345678` or `1234-5678` | It is displayed with the hyphen |
| A-17 | Golden files are checked against a hand-written expected-bytes builder in the test project as well as the renderer, and `.gitattributes` marks `*.bin` binary | A golden file regenerated from the renderer would prove nothing; `* text=auto eol=lf` must never touch it |
| A-18 | `TimeProvider` (in .NET 8) everywhere time is read or waited on; tests use `FakeTimeProvider` (test-only package) | No sleeps for backoff or expiry |
| A-19 | Options stay flat on `PrintAgentOptions` (`PrintAgent:*`), matching the names the spec already uses | One options class; `RetryDelaysSeconds` defaults to `null` and is filled after binding, because the configuration binder appends to a pre-filled array instead of replacing it |
| A-20 | Version stays 0.1.0 | The FP-220 test asserts `0.1.0` and AC-12 requires it to pass unchanged. `api_version` 1 is the contract's version |

## Alternatives rejected

- Named pipe or request-file channel for the local commands: see answer (1).
- A JSON-file queue with fsync: would need hand-written locking, compaction and querying that SQLite gives for free.
- EF Core or Dapper: an ORM for six tables is weight without payoff; Dapper adds a dependency to save a few lines.
- `System.Drawing.Printing` for discovery: needs `System.Drawing.Common` (Windows-only) and still lacks the driver name.
- A second project for transports or rendering: no consumer outside the agent; a folder is enough.
- Rendering at submission: rejected per A-12.

## Spec conflicts and criteria that cannot be met exactly as written

`ba` should align the spec where marked; none blocks the work.

| # | AC | Issue | Plan |
|---|---|---|---|
| C-1 | AC-1, 13, 21, 23, 31 | Wire names (answer 6) | Contract names are authoritative; spec to follow |
| C-2 | AC-43 | Codes beyond the spec: `forbidden` (403, the FP-220 guard now has a body), `unsupported_media_type` (415), `not_found`, `method_not_allowed`, `bad_request` | Listed in the contract |
| C-3 | AC-16, D-11 | `not_supported` and `address_not_allowed` read as error codes | They are **detail** codes inside a 422 `validation_failed`, so every 422 has one top-level code |
| C-4 | AC-17 | "status history" - no status history exists anywhere in the spec | Read as the current `status`, `last_seen_at`, `last_error`, which an update keeps |
| C-5 | AC-41 | A connect **timeout** cannot be produced on loopback without administrator rights or a non-loopback address (both barred by AC-46): loopback either accepts or refuses | Refused connect and write timeout are proven against a real loopback `TcpListener`; connect timeout through an injected connector that never completes. **Not provable as written** |
| C-6 | AC-29 | "the host is killed": an in-process test cannot kill its own process | Simulated two ways: seed the exact crash state (`sent`, attempts 1) and start a host; and stop a host while a delivery hangs, then start another on the same directory |
| C-7 | AC-21 | "written to disk" | Provable: committed and visible to a fresh store before the response. Not provable in a test: that the OS flushed it to the medium. `synchronous=FULL` is the mechanism |
| C-8 | AC-12 | "bootstrap tests keep passing unchanged" | The three FP-220 test **files** stay byte-identical; the shared helper `AgentFactory.cs` must change (temporary data directory, fake spooler), or those tests would write to `%ProgramData%` and break AC-46 |
| C-9 | AC-13, D-19 | "on a non-Windows host returns an empty list" | Tested by injecting the non-Windows spooler implementation. No non-Windows runner exists (M12), so the OS branch itself is not exercised |
| C-10 | AC-19, D-12 | Probe "after every delivery attempt" | For network printers the attempt is the probe (answer 4) |
| C-11 | AC-33 | Golden bytes | Adds `ESC t 19` after `ESC @`; compatible with the AC's list, which does not claim to be exhaustive |
| C-12 | all [AUTO] | "run in CI" | No CI exists (M12). Adding a workflow is out of this task's scope; suggest a backlog row |

## Files to change / create

All paths under `print-agent/` unless absolute.

Changed:
- `src/FlexiPOS.PrintAgent/FlexiPOS.PrintAgent.csproj` - add `Microsoft.Data.Sqlite` 8.0.11 and `SQLitePCLRaw.bundle_e_sqlite3` 2.1.14 (A-1).
- `src/FlexiPOS.PrintAgent/Program.cs` - CLI dispatch, service registration, middleware order, endpoint mapping. Stays a thin composition root.
- `src/FlexiPOS.PrintAgent/PrintAgentOptions.cs` - new settings (contract section 7), effective-value helpers.
- `src/FlexiPOS.PrintAgent/LoopbackOnlyMiddleware.cs` - envelope body on 403, Host-header check (A-8).
- `src/FlexiPOS.PrintAgent/KestrelBinding.cs` - `Limits.MaxRequestBodySize` from options (defence in depth; `TestServer` does not enforce it, so the JSON reader enforces it too).
- `src/FlexiPOS.PrintAgent/appsettings.json` - document the new keys with defaults.
- `tests/FlexiPOS.PrintAgent.Tests/FlexiPOS.PrintAgent.Tests.csproj` - add `Microsoft.Extensions.TimeProvider.Testing` 8.10.0; copy `Golden/*.bin` to output.
- `tests/FlexiPOS.PrintAgent.Tests/AgentFactory.cs` - same constructor signature; adds a per-instance temporary data directory, a mutable remote address, option overrides, service overrides, a fake spooler by default, captured logs, and cleanup on dispose.
- `README.md` (print-agent) - security posture, configuration, local commands, not-done-yet (AC-45).
- `/.gitattributes` (repo root) - `*.bin binary` (A-17).

Created in `src/FlexiPOS.PrintAgent/`:
- `Http/ApiError.cs` (envelope writer, code constants), `Http/ValidationError.cs` (path, code, message list), `Http/JsonBody.cs` (content type, size limit, parse), `Http/AgentJson.cs` (snake_case serializer options, timestamp formatting), `Http/PublicEndpoint.cs` (metadata marker and `.AllowWithoutToken()` extension), `Http/ErrorPipeline.cs` (exception handler and status-code envelope).
- `Storage/DataDirectory.cs` (resolve default, create, secure, owner check), `Storage/AgentDatabase.cs` (open with pragmas, schema v1 via `PRAGMA user_version`), `Storage/InstanceLock.cs` (A-5).
- `Pairing/Secrets.cs` (token, code, hashing), `Pairing/PairingStore.cs`, `Pairing/PairingCodeIssuer.cs` (not in DI), `Pairing/PairingService.cs` (pair, validate token, used by the host), `Pairing/BearerTokenMiddleware.cs`, `Pairing/PairingEndpoints.cs` (`/v1/info`, `/v1/pair`), `Pairing/AdminCli.cs` (verbs).
- `Printers/Printer.cs` (record and enums), `Printers/PrinterValidator.cs`, `Printers/PrinterAddress.cs` (parse `host[:port]`), `Printers/PrinterAddressPolicy.cs` (`IPrinterAddressPolicy`, `PrivateNetworkAddressPolicy`, `IHostResolver`), `Printers/PrinterStore.cs`, `Printers/PrinterEndpoints.cs`, `Printers/PrinterGate.cs` (per-printer `SemaphoreSlim` registry), `Printers/PrinterHealthService.cs`, `Printers/ProbeService.cs` (`BackgroundService`), `Printers/StatusEndpoint.cs`.
- `Transports/IPrinterTransport.cs` (interface, `PrinterTransportFactory`, `DeliveryFailure` exception carrying a stable code and a health hint), `Transports/NetworkTransport.cs`, `Transports/SpoolerTransport.cs`, `Transports/ISpooler.cs` (interface, `SpoolerPrinter`, `SpoolerState`), `Transports/SpoolerStatusMap.cs` (pure Win32 flags -> `SpoolerState`), `Transports/WindowsSpooler.cs` (`[SupportedOSPlatform("windows")]`, winspool P/Invoke), `Transports/UnavailableSpooler.cs`.
- `Rendering/PrintDocument.cs` (block records, content union), `Rendering/ContentParser.cs` (JSON -> model + errors, canonical form), `Rendering/PrinterText.cs` (sanitise and CP858 encode), `Rendering/TextLayout.cs` (wrap, row), `Rendering/EscPosRenderer.cs`.
- `Queue/Job.cs` (record, status enum, attempt), `Queue/JobStore.cs`, `Queue/JobSubmission.cs` (validation, fingerprint), `Queue/JobEndpoints.cs`, `Queue/RetryPolicy.cs`, `Queue/PrintScheduler.cs` (`BackgroundService`, lane registry), `Queue/PrinterLane.cs`, `Queue/RetentionService.cs` (`BackgroundService`).

Created in `tests/FlexiPOS.PrintAgent.Tests/` (layout under "Test strategy").

Unchanged: `AgentEndpointsTests.cs`, `CorsTests.cs`, `KestrelBindingTests.cs` (C-8), `packaging/*.ps1`.

## Data / API changes

**HTTP API:** as `docs/print-agent-contract.md`. 14 routes, 3 public.

**Configuration** (all `PrintAgent:*`, flat): `DataDirectory`, `AllowLoopbackPrinterAddresses`,
`PairingCodeLifetimeMinutes`, `PairingMaxFailedAttempts`, `MaxRequestBodyBytes`, `MaxPendingJobsPerPrinter`,
`MaxAttempts`, `RetryDelaysSeconds`, `ProbeIntervalSeconds`, `ConnectTimeoutSeconds`, `WriteTimeoutSeconds`,
`ContentRetentionHours`, `RecordRetentionDays`. Defaults in contract section 7.

**Database** `agent.db`, schema version 1 (`PRAGMA user_version = 1`). Times are Unix milliseconds (`INTEGER`).

```sql
CREATE TABLE pairing (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  token_hash BLOB NULL, client_name TEXT NULL, paired_at INTEGER NULL,
  code_hash BLOB NULL, code_salt BLOB NULL, code_expires_at INTEGER NULL,
  code_state TEXT NULL,               -- active | used | locked
  code_failures INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE printers (
  id TEXT PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL, connection TEXT NOT NULL,
  address TEXT NOT NULL, model TEXT NULL, language TEXT NOT NULL,
  paper_width_mm INTEGER NOT NULL, chars_per_line INTEGER NOT NULL,
  status TEXT NOT NULL, last_seen_at INTEGER NULL, last_error TEXT NULL,
  created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE TABLE jobs (
  seq INTEGER PRIMARY KEY AUTOINCREMENT,      -- FIFO order
  id TEXT NOT NULL UNIQUE, printer_id TEXT NOT NULL, document_type TEXT NOT NULL,
  copies INTEGER NOT NULL, content_format TEXT NOT NULL,
  content BLOB NULL,                          -- canonical document JSON or raw bytes; NULL after purge
  fingerprint BLOB NOT NULL,
  status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
  round_start INTEGER NOT NULL DEFAULT 0,     -- attempts value when the current round began
  next_attempt_at INTEGER NULL, last_error TEXT NULL,
  created_at INTEGER NOT NULL, printed_at INTEGER NULL, finished_at INTEGER NULL
);
CREATE INDEX jobs_lane ON jobs (printer_id, status, seq);
CREATE INDEX jobs_finished ON jobs (finished_at);
CREATE TABLE job_attempts (
  job_seq INTEGER NOT NULL REFERENCES jobs (seq) ON DELETE CASCADE,
  n INTEGER NOT NULL, at INTEGER NOT NULL, outcome TEXT NOT NULL, error TEXT NULL,
  PRIMARY KEY (job_seq, n)
);
```

No foreign key from `jobs` to `printers`: job records outlive a deleted printer (contract, DELETE). The backend schema is
untouched.

**Dependencies (new):** `Microsoft.Data.Sqlite` 8.0.11 and `SQLitePCLRaw.bundle_e_sqlite3` 2.1.14 in the agent (A-1;
the native library ships inside the single-file exe through the existing `IncludeNativeLibrariesForSelfExtract=true`,
which step 16 must confirm by running `publish.ps1`); `Microsoft.Extensions.TimeProvider.Testing` 8.10.0 in the tests
only. Encoding uses `CodePagesEncodingProvider`, already in the shared framework.

## Implementation steps

Each step ends with `dotnet build` and `dotnet test` green in `print-agent/`, all earlier tests included.

- [x] **Step 0: Packages, options, test harness.** Add the three packages; extend `PrintAgentOptions` with every key above
  and effective-value helpers (default data directory `%ProgramData%\FlexiPOS\PrintAgent` from
  `Environment.SpecialFolder.CommonApplicationData`; retry delays default when null or empty). Rework `AgentFactory`
  keeping its constructor: a unique directory under `Path.GetTempPath()` set as `PrintAgent:DataDirectory`; a mutable
  `RemoteAddress`; `With(key, value)` setting overrides; `ConfigureTestServices` hook; `FakeSpooler` replacing `ISpooler`
  by default once it exists (step 7); a `CapturingLoggerProvider` at `Trace`; on dispose, delete the directory. Add
  `Support/` with `TempDirectory`, `Eventually` (polls a condition every 10 ms for up to 5 s of real time),
  `WindowsFactAttribute` (sets `Skip` off Windows), `RepoPaths`. Add `*.bin binary` to `/.gitattributes`. Prove: the 10
  FP-220 tests pass with their files untouched; a guard test asserts every `AgentFactory` data directory is under the
  temp path. (AC-12 baseline, AC-46)

- [x] **Step 1: Error envelope and HTTP plumbing.** `ApiError`, `AgentJson` (`JsonNamingPolicy.SnakeCaseLower`, also
  applied through `ConfigureHttpJsonOptions`), `ValidationError`, `JsonBody.ReadAsync` (415 unless
  `application/json`; 413 when `Content-Length` exceeds the limit or more than the limit is read; 422 `$` on parse
  failure; depth limit 32), `PublicEndpoint`, `ErrorPipeline`. Middleware order in `Program.cs`:
  `UseExceptionHandler` (500 `internal_error`, fixed message) -> `UseStatusCodePages` (envelope for 400/404/405 when no
  body was written) -> `LoopbackOnlyMiddleware` (now writes the 403 envelope and checks the Host header) -> `UseCors` ->
  `UseRouting` -> (step 4 adds auth here) -> endpoints. Mark `/health` and `/v1/info` public. Kestrel body limit. Tests:
  403 body shape; Host `evil.example` -> 403; 413 and 415 through a test-only `TestServer` app built from the same
  plumbing (not a route on the real host, which would break AC-2/AC-44). (AC-43 part, AC-12 part)

- [x] **Step 2: Data directory and database.** `DataDirectory.Prepare(path)`: create; on Windows set the protected DACL
  (A-4) in a `[SupportedOSPlatform("windows")]` method (M9); refuse with a clear message when an existing directory's
  owner is outside the three identities; off Windows create with `UnixFileMode` 0700. `AgentDatabase`: connection string
  with `Pooling=False`, pragmas per open (A-2), schema v1. `InstanceLock`. Tests: schema created once and reopened;
  `user_version` 1; a second `InstanceLock` on the same directory fails; on Windows, the directory's rules are exactly the
  three SIDs and protected (`WindowsFact`). (D-17 groundwork for AC-8, AC-21)

- [x] **Step 3: Pairing core.** `Secrets` (token, token hash, code, code hash, constant-time compare), `PairingStore`
  (single row), `PairingCodeIssuer.Issue()` (writes hash, salt, expiry, `active`, failures 0; voids any earlier code;
  returns the code), `PairingService.Pair(code, clientName)` with the rules below, `ValidateToken(headerValue)`,
  `Unpair()`. Pair rules, in order: locked -> 429; no code, or `used` -> `invalid_code`; expired -> `code_expired` if the
  code matches else `invalid_code` (neither counts); active and matches -> new token replaces any old one, code `used`;
  active and wrong -> failures + 1, at the configured maximum -> `locked` and 429, else `invalid_code`. Unit tests with
  `FakeTimeProvider`: 8 digits; expiry at exactly 10 minutes; a second issue voids the first; one use; four wrong then
  correct succeeds; five wrong locks, correct then refused, a new code works; the stored row contains neither the code nor
  the token. (AC-3 generation/expiry/void, AC-5, AC-6)

- [x] **Step 4: Authentication and the pairing routes.** `BearerTokenMiddleware` after `UseRouting`: public endpoint ->
  pass; else parse `Authorization` (scheme `Bearer`, case-insensitive; exactly 43 base64url characters), hash, compare
  with the stored hash read on every request; failure -> 401 `unauthorized` + `WWW-Authenticate: Bearer`, logging only
  the reason (`missing`, `malformed`, `mismatch`, `unpaired`). `GET /v1/info` adds `api_version` 1 and `paired`.
  `POST /v1/pair` (public, `Cache-Control: no-store`). Register `PairingService`; do **not** register
  `PairingCodeIssuer`. Test helper `Paired(AgentFactory)` issues a code with a `PairingCodeIssuer` over the factory's
  directory and pairs, returning an authenticated client. Tests: AC-1; AC-4; AC-5 each case incl. malformed and
  hyphenated; AC-7 missing/malformed/wrong/revoked, response bodies do not contain the submitted value; AC-8 two factories
  in sequence on one directory, token still valid, and no file in the directory contains the token or code bytes (ASCII
  and UTF-16); AC-9 re-pair revokes the old token, pair without a code is 422; issuer not resolvable from the host;
  `RouteProtectionTests` (below). AC-12: CORS preflight with `Authorization` from a listed origin succeeds without a
  token; unlisted origin gets no CORS headers on a 401; non-loopback remote with a valid token is 403.
  (AC-1, 2, 4, 5, 7, 8, 9, 12)

- [x] **Step 5: Local commands.** `AdminCli.Run(args, options, stdout, stderr, timeProvider) -> exit code` for
  `pair-code` and `unpair`; `Program.cs` dispatches when `args[0]` exists and does not start with `-`, before building the
  web host, and loads configuration the way the service does (`appsettings.json` from `AppContext.BaseDirectory`, the
  environment-specific file, environment variables, remaining arguments). Output prints the code as `1234-5678`, its
  lifetime, and that earlier codes are void. `UnauthorizedAccessException` or a SQLite open failure -> exit 1 with
  "Run from an elevated (administrator) prompt."; unknown verb -> usage, exit 2. The code goes to stdout only, never to
  `ILogger`. Tests: run the verb against a running factory's directory, parse the code from stdout, pair over HTTP;
  `unpair` -> token 401 and `paired:false`; exit codes. (AC-3, AC-10)

- [x] **Step 6: Printer registry.** `PrinterAddress.Parse` (strict IPv4 dotted-quad check before `IPAddress.TryParse`,
  since `TryParse("1")` succeeds; RFC 1123 hostname; optional `:port`); `PrivateNetworkAddressPolicy`; `PrinterValidator`
  producing every error with its path (contract PUT table, AC-16 list); `PrinterStore` (upsert keeps status fields,
  count of pending jobs); `PUT/GET/DELETE /v1/printers/{printerId}` and `GET /v1/printers`. Every PUT starts a
  background probe and answers with the stored record without waiting (as built; D-34; wired in step 9). Tests: create 201 + `Location`, update 200, defaults
  (port, language, width, 42/32), survives a factory restart; every AC-16 case as a `[Theory]` asserting status, path
  and detail code and that nothing was stored; loopback accepted only with the flag; update keeps status and queued jobs
  (seed a job row directly until step 11); delete 204/409/404. (AC-14, 16, 17, 18)

- [x] **Step 7: Spooler and discovery.** `ISpooler` (`Enumerate()`, `GetState(name)` returning `null` when not
  installed, `WriteRaw(name, documentName, bytes)`, `IsAvailable`); `SpoolerStatusMap.Map(status, attributes)` pure:
  error flags (`PAPER_OUT` 0x10, `PAPER_JAM` 0x8, `DOOR_OPEN` 0x400000, `ERROR` 0x2) win, then work-offline attribute
  (0x400) or `OFFLINE` (0x80) -> offline, then 0 or `PRINTING` (0x400 in the status word) -> online, anything else ->
  unknown; `WindowsSpooler` (`EnumPrintersW` level 2 with local and connection flags, `GetDefaultPrinterW`,
  `GetPrinterW` level 2, `OpenPrinterW` / `StartDocPrinterW` with `DOC_INFO_1` data type `RAW` / `StartPagePrinter` /
  `WritePrinter` looped until all bytes are written / `End*` / `ClosePrinter`, `Win32Exception` on failure);
  `UnavailableSpooler`. DI picks `WindowsSpooler` only under `OperatingSystem.IsWindows()`. `GET /v1/discovered-printers`.
  `FakeSpooler` in tests; `AgentFactory` now uses it by default. Tests: two printers listed with name, default flag,
  driver; none -> `[]`; `UnavailableSpooler` -> `[]`; registering `usb` and `os_driver` with a discovered name and with a
  name not installed both succeed; flag-map table test. (AC-13, AC-15)

- [x] **Step 8: Transports.** `IPrinterTransport.SendAsync(printer, documentName, bytes, ct)` and `ProbeAsync`;
  failures throw `DeliveryFailure(code, message, healthHint)`. `NetworkTransport`: resolve (literal or `IHostResolver`),
  every address through the policy, connect to the vetted address through an injectable connector with
  `ConnectTimeoutSeconds`, write all bytes with `WriteTimeoutSeconds`, `Shutdown(Send)`, close. Refused ->
  `connect_refused`/offline; connect timeout -> `connect_timeout`/offline; write timeout -> `write_timeout`/error.
  Timeouts use `CancellationTokenSource(TimeSpan, TimeProvider)`. `SpoolerTransport`: `WriteRaw` on a worker thread with
  the write timeout; `IsAvailable` false -> `spooler_unavailable`; Win32 error -> `spooler_error`; probe maps
  `SpoolerState` per AC-19, `null` -> offline. `PrinterTransportFactory` by connection. Tests: real loopback
  `TcpListener` receives exactly the bytes; refused (closed port) -> `connect_refused`; never-completing connector ->
  `connect_timeout`; a listener that accepts and never reads, with **a payload far larger than the socket buffers**
  (e.g. 32 MiB, small `SendBufferSize`) and a short write timeout -> `write_timeout`, plus the control: the same payload to
  a reading listener succeeds; policy refusal of a resolved public address; spooler transport hands `RAW` bytes and
  the job id as document name to `FakeSpooler`, maps its errors and states. (AC-40, AC-41, AC-15 status, D-19)

- [x] **Step 9: Health and status.** `PrinterGate` (one `SemaphoreSlim(1)` per printer id); `PrinterHealthService`:
  `ProbeAsync(id)` takes the gate with zero wait and skips if busy, writes status, `last_seen_at` on `online`,
  `last_error` on `error`/`offline`; `ApplyDeliveryOutcome(id, outcome)` for step 12. `ProbeService` probes all printers
  at start and every `ProbeIntervalSeconds` with a `PeriodicTimer(TimeSpan, TimeProvider)`. `?refresh=true` awaits a
  probe. `GET /v1/status` (`queue_depth` and `last_error` read zero/null until step 11 adds jobs). Tests: `unknown` before
  any probe; fake transport online/offline/error; spooler state table; refresh triggers a probe; advancing the fake clock
  by 30 s triggers one; status shape. (AC-19, AC-20 shape)

- [x] **Step 10: Rendering.** `PrinterText.Sanitise` enumerates `Rune`s: `\n` splits lines, `\r` dropped, `\t` -> space,
  other controls and every rune CP858 cannot encode -> one `?` (so an emoji is one `?`, unlike M6's raw encoder);
  `PrinterText.Encode` uses the explicit replacement fallback (M7). `TextLayout.Wrap` and `TextLayout.Row` per contract
  6.2. `ContentParser` validates and builds the model with paths (`content.blocks[i].field`), rejects unknown block
  types and fields, empty block lists, empty `text`, bad `align`, `feed` outside 0..20, `rule.char` not exactly one
  character, `row` with both parts empty, raw base64 invalid or empty; produces the canonical form for the fingerprint.
  `EscPosRenderer.Render(document, charsPerLine)` per contract 6.3; `RenderJob(content, cpl, copies)` concatenates copies
  (raw: bytes repeated, nothing added). Tests: two golden files (`Golden/receipt-42.bin`, `Golden/receipt-32.bin`) for
  one document using left, center and right text, bold on and off, two rows (one that wraps), a rule, a feed and a
  partial cut, compared to the renderer **and** to a hand-written builder of literal bytes (A-17); wrapping and row
  cases; a property-style test over many generated strings and widths 20..80 asserting no line exceeds the width and
  nothing throws; Sinhala, Tamil, emoji, control characters -> `?`; drawer bytes at the block's position and a
  drawer-only document; copies; raw unmodified; every AC-39 case with its path. (AC-33, 34, 35, 36, 37, 38, 39)

- [x] **Step 11: Job submission and views.** `JobStore` (insert in a `BEGIN IMMEDIATE` transaction that rechecks
  existence, printer, and the pending count; get; list with filters; pending count; attempts); `JobSubmission`
  (validation via `ContentParser`, fingerprint A-11). `POST /v1/jobs` order: body -> validate (422) -> existing id?
  (same fingerprint 200, else 409) -> printer exists? (404) -> pending < limit? (503) -> insert -> notify scheduler ->
  202. `GET /v1/jobs`, `GET /v1/jobs/{jobId}`. `/v1/status` now reports `queue_depth` and `last_error`. Tests: AC-21 202
  then a **fresh `JobStore` over the same directory** (constructed directly, no recovery) contains it while the
  delivery is held; AC-23 replay 200 and conflict 409 for printer, content, copies, document type, original unchanged; key
  order and whitespace do not conflict; AC-30 each limit, 1 MiB + 1 byte -> 413, 1000 pending -> 503 (seed rows
  directly), nothing stored on rejection; AC-31 view fields, no content in any response, newest first, filters, default
  50, max 200, 201 -> 422, unknown id 404. (AC-21, 23, 30, 31, 20)

- [x] **Step 12: Delivery lanes.** `RetryPolicy(delays, maxAttempts)`. `PrintScheduler`: lane registry; `Notify(id)`;
  `ExecuteAsync` starts lanes for every printer with pending jobs. `JobStore` DI factory takes `InstanceLock` and runs
  `RecoverInterrupted()` (A-5, A-6). `PrinterLane.RunOnceAsync()`: head job; if `next_attempt_at` is in the future
  return the wait; claim (`queued` -> `sent`, `attempts + 1`, one statement); load printer; render; take the gate; send;
  success -> `printed`, `printed_at`, `finished_at`, attempt `succeeded`, health from outcome; failure -> attempt
  `failed` with `code: message`; if `attempts - round_start` reached `MaxAttempts` -> `failed`, `finished_at`, else
  `queued` with `next_attempt_at = now + delay`; then health update (network from the outcome, spooler by probe).
  Shutdown cancellation leaves the job `sent` with no outcome (A-14). `RunAsync` loops `RunOnceAsync` and waits on
  `Task.WhenAny(signal, Task.Delay(due, timeProvider, ct))`. Logging: job id, printer id, status, byte count. Tests with
  `FakePrinterTransport` (per-printer behaviours: succeed, fail N then succeed, always fail, never complete until
  cancelled; records every delivery): AC-22 a never-completing printer and a working one, 202 returned and the second
  delivered meanwhile; AC-23 replay during and after delivery -> one delivery; AC-24 states, attempts 1, bytes equal
  `RenderJob`; AC-25 N failures with the fake clock advanced by each delay, attempt times exactly 2, 5, 15, 60 s apart,
  attempts N+1; AC-26 automatic part, `failed` after 6, no seventh attempt after advancing the clock by an hour; AC-28
  ordering and independence (a backoff on printer A while B prints; a `failed` head no longer blocks); AC-29 both
  simulations (C-6); AC-37 copies in one write; AC-38 raw end to end; an end-to-end network job to a loopback
  `TcpListener` and a spooler job to `FakeSpooler`. (AC-22, 23, 24, 25, 26, 28, 29, 37, 38, 40, 41)

- [x] **Step 13: Retry and cancel.** `POST /v1/jobs/{jobId}/retry`: only `failed` with content present -> `queued`,
  `round_start = attempts`, `next_attempt_at` null, `finished_at` null, notify; else 409. `POST
  /v1/jobs/{jobId}/cancel`: conditional update from `queued` -> `cancelled`, `finished_at`; else 409. Tests: retry
  grants six more attempts with history kept; retry of non-failed -> 409; cancel of queued (also one waiting out a
  delay) is never delivered; cancel of each other state -> 409 unchanged; unknown -> 404. (AC-26, AC-27)

- [x] **Step 14: Retention.** `RetentionService` sweeps at start and hourly: `content = NULL` where `finished_at` is at
  least `ContentRetentionHours` old; delete jobs (attempts cascade) at least `RecordRetentionDays` old. `RunOnceAsync`
  callable from tests. Tests with the fake clock: content gone at 24 h, record kept; record and history gone at 30 days;
  the same `job_id` is then accepted as new (202); retry after purge -> 409. (AC-32)

- [x] **Step 15: Cross-cutting proofs.** `ContractDocumentTests` (answer 5). `RouteProtectionTests`: enumerate the
  real `EndpointDataSource`, assert the public set is exactly `GET /health`, `GET /v1/info`, `POST /v1/pair`; for every
  other route substitute placeholders (`{printerId}` -> `p1`, `{jobId}` -> `j1`), call without a token and assert 401,
  `WWW-Authenticate: Bearer` and code `unauthorized`; also an unmapped path. `ErrorEnvelopeTests`: every error status
  the agent produces has the envelope; a `FakeSpooler` that throws on `Enumerate` gives 500 `internal_error` whose body
  holds no exception type, message, stack frame or path. `LogHygieneTests`: one factory at `Trace`, pair, use the
  token, fail authentication with a distinctive wrong token, submit a document and a raw job carrying distinctive
  marker text and bytes, trigger a validation error and a 500; assert no captured line (messages, exceptions, scopes)
  contains the token, the code (with and without hyphen), the wrong token, either marker or the base64 data. If a
  framework logger leaks at `Trace`, raise the floor to `Debug` and record why in the test. (AC-2, 11, 43, 44)

- [x] **Step 16: Documentation and the final run.** `print-agent/README.md`: pairing requirement, data directory and
  its ACL, every new setting, `pair-code` and `unpair` from an elevated prompt, delivery semantics in one paragraph, a
  link to the contract, the not-done-yet list from the contract's limitations. Run `packaging/publish.ps1` once and
  confirm the single-file exe starts and creates `agent.db` (the native SQLite library loads from the bundle); report
  the result honestly. Final `dotnet build` and `dotnet test` from a clean `bin/obj`; `dotnet list package --vulnerable
  --include-transitive` shows nothing new beyond M11. Hand `qa` the AC-42 checklist below. (AC-45, 46, 42 prep)

## Test strategy

**Layout** (`tests/FlexiPOS.PrintAgent.Tests/`):

```
AgentEndpointsTests.cs  CorsTests.cs  KestrelBindingTests.cs   (FP-220, unchanged)
AgentFactory.cs                                                (changed, same constructor)
Support/     TempDirectory, Eventually, WindowsFactAttribute, RepoPaths, CapturingLoggerProvider,
             FakePrinterTransport, FakeSpooler, Paired (authenticated-client helper), TestPipeline (step 1)
Http/        ErrorEnvelopeTests, GuardTests, JsonBodyTests
Storage/     DataDirectoryTests, AgentDatabaseTests, NoSecretsOnDiskTests
Pairing/     PairingServiceTests, PairingEndpointsTests, AdminCliTests, RouteProtectionTests, LogHygieneTests
Printers/    PrinterEndpointsTests, PrinterValidationTests, AddressPolicyTests, DiscoveryTests,
             PrinterHealthTests, StatusEndpointTests
Transports/  NetworkTransportTests, SpoolerTransportTests, SpoolerStatusMapTests
Rendering/   EscPosRendererTests, GoldenFileTests, TextLayoutTests, PrinterTextTests, ContentParserTests
             Golden/receipt-42.bin, Golden/receipt-32.bin, Golden/ExpectedBytes.cs (hand-written builder)
Queue/       JobSubmissionTests, JobViewTests, PrinterLaneTests, NonBlockingSubmitTests, RecoveryTests,
             JobControlTests, RetentionTests
Contract/    ContractDocumentTests
```

Rules for every test: data under the factory's temporary directory only; `FakeSpooler` always (the real
`WindowsSpooler` is constructed by no test); network only to `IPAddress.Loopback` listeners on port 0; hostnames only
through a fake `IHostResolver`; time through `FakeTimeProvider` wherever a delay or expiry is asserted; real-time waits
only inside `Eventually`, bounded at 5 s. Unit tests drive classes directly (`PairingService`, `PrinterLane.RunOnceAsync`,
renderer); integration tests go through `AgentFactory` and HTTP.

| AC | Proven by |
|---|---|
| 1, 4, 5, 7, 9 | `PairingEndpointsTests` |
| 2 | `RouteProtectionTests` |
| 3 | `PairingServiceTests` (generation, expiry, voiding), `AdminCliTests` (verb output); console display [HW] |
| 6 | `PairingServiceTests`, `PairingEndpointsTests` |
| 8 | `PairingEndpointsTests` (restart), `NoSecretsOnDiskTests` |
| 10 | `AdminCliTests` |
| 11 | `LogHygieneTests` |
| 12 | FP-220 files unchanged, `GuardTests`, `PairingEndpointsTests` (preflight, 403 with token) |
| 13, 15 | `DiscoveryTests`, `PrinterEndpointsTests`, `SpoolerTransportTests`; real spooler [HW] |
| 14, 16, 17, 18 | `PrinterEndpointsTests`, `PrinterValidationTests`, `AddressPolicyTests` |
| 19 | `PrinterHealthTests`, `SpoolerStatusMapTests`, `SpoolerTransportTests`; real printer [HW] |
| 20 | `StatusEndpointTests` |
| 21, 23, 30, 31 | `JobSubmissionTests`, `JobViewTests` |
| 22 | `NonBlockingSubmitTests` |
| 24, 25, 26, 28, 37 | `PrinterLaneTests`, `JobControlTests` |
| 27 | `JobControlTests` |
| 29 | `RecoveryTests` (simulated, C-6) |
| 32 | `RetentionTests` |
| 33, 34, 35, 36, 38, 39 | `GoldenFileTests`, `EscPosRendererTests`, `TextLayoutTests`, `PrinterTextTests`, `ContentParserTests`; drawer opening [HW] |
| 40 | `SpoolerTransportTests`, `PrinterLaneTests`; real USB printer [HW] |
| 41 | `NetworkTransportTests` (connect timeout via injected connector, C-5) |
| 42 | `qa`, manual, checklist below |
| 43 | `ErrorEnvelopeTests` |
| 44 | `ContractDocumentTests` |
| 45 | review of `README.md` |
| 46 | the final run in step 16, plus the temp-directory guard test and the rules above |

**AC-42 checklist for `qa`** (hardware, not in CI): publish and install the service; pair from Chrome on the till with
`pair-code`; register the USB printer (`os_driver`, its Windows name) and the LAN printer (`network`, its address);
(a) print the golden receipt document on both and photograph it; (b) a `drawer` job opens the drawer; (c) open the paper
cover or power off, submit, confirm the 202 is immediate and `GET /v1/printers/{id}?refresh=true` shows `offline` or
`error` (record which: the USB driver may report nothing), clear the fault, confirm it prints unaided and note whether the
agent or the Windows queue held it; (d) KOT and BOT to two printers; (e) `GET /v1/discovered-printers` matches Windows
Settings.

## Risks & rollback

| Risk | Mitigation |
|---|---|
| Windows spooler status for USB printers is often "ready" whatever the device state | Documented limitation; AC-42(c) records what really happens. `printed` is defined honestly (D-7) |
| The spooler queues jobs itself, so agent retries rarely run for spooler printers | Stated in the contract; ordering still holds because Windows prints in submission order |
| CA1416 build breaks from Windows-only APIs (M9) | All Windows-only code in `[SupportedOSPlatform("windows")]` members called under `OperatingSystem.IsWindows()`; no lambdas capturing them |
| Native SQLite library missing from the single-file exe | Step 16 runs `publish.ps1` and starts the exe |
| The SQLite advisory returns with a later transitive bump | The direct pin (A-1); step 16 runs the vulnerability listing |
| Test flakiness from background lanes | Unit tests drive `RunOnceAsync`; integration tests wait with `Eventually`, never fixed sleeps |
| Write-timeout test passes vacuously with a small payload | Large payload plus the reading-listener control (step 8) |
| PBKDF2 slows the test suite | 100 000 iterations is a constant; `dev` reports the measured suite time rather than lowering it for tests |
| Browser Private/Local Network Access rules for a public origin calling `127.0.0.1` | Out of scope; listed in the contract for FP-239 |
| A shop's printer on a non-RFC1918 LAN range (CGNAT 100.64/10, IPv6) | Refused by D-11 today; widening it is a small change confined to `PrivateNetworkAddressPolicy` |

Rollback: everything is additive inside `print-agent/` plus the contract, one `.gitattributes` line and this plan.
Reverting the branch restores the FP-220 agent. An installed agent keeps its data directory; deleting `agent.db`
resets pairing, printers and the queue.

## Questions for the human

None blocking. For `ba` (through the lead): align the spec with C-1 to C-4 and the wire names in answer (6), and record
that C-5 to C-7 and C-9 are proven in the weaker forms stated.
