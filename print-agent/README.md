# FlexiPOS Print Agent

.NET 8 service that runs on the till and answers the browser on a **loopback-only** port. It pairs with one browser,
knows the till's printers, and prints jobs from a durable queue with retry.
Design: [docs/architecture.md](../docs/architecture.md) section 16. HTTP contract:
[docs/print-agent-contract.md](../docs/print-agent-contract.md) (authoritative for routes, fields, error codes and the ESC/POS bytes).

## Layout

| Path | What |
|---|---|
| `src/FlexiPOS.PrintAgent` | ASP.NET Core host; runs as a console app or a Windows service. Folders: `Http`, `Storage`, `Pairing`, `Printers`, `Transports`, `Rendering`, `Queue` |
| `tests/FlexiPOS.PrintAgent.Tests` | xUnit. In-memory host, fake clock, fake spooler and fake transport; real loopback sockets only for the network transport |
| `packaging/` | `publish.ps1`, `install-service.ps1`, `uninstall-service.ps1` |

## Commands

```bash
dotnet build
dotnet test
dotnet run --project src/FlexiPOS.PrintAgent   # http://127.0.0.1:9631/health
```

```powershell
./packaging/publish.ps1           # self-contained single exe in publish/win-x64
./packaging/install-service.ps1   # elevated; registers and starts the service (runs as LocalSystem)
```

Tests use temporary directories only. They never touch `%ProgramData%`, a real printer, the Windows spooler or an address
other than loopback.

## Pairing

Nothing but `GET /health`, `GET /v1/info` and `POST /v1/pair` answers without a credential. Every other route, and every
path that matches no route, needs `Authorization: Bearer <token>` and is otherwise 401.

1. On the till PC, from an **elevated (administrator) prompt** in the install folder:
   `FlexiPOS.PrintAgent.exe pair-code`. It prints an 8-digit code such as `4821-0937`, valid for 10 minutes and for one use.
   Running it again voids the earlier code.
2. The browser sends the code to `POST /v1/pair` and receives a token, shown once.
3. One token is valid at a time. Pairing again replaces it. `FlexiPOS.PrintAgent.exe unpair` (elevated) revokes it and
   voids any unused code.

These two commands do not talk to the running service: they open the agent's database directly, which only SYSTEM,
administrators and the account the service runs as can read. That folder permission is the access control; no HTTP route can
create a code. Five wrong codes in a row void the active code (429 until a new one is made).

The token is stored only as a SHA-256 hash and the code only as a salted PBKDF2 hash. Neither is ever logged or echoed.
Honest limit: an 8-digit code has only 10^8 values, so someone who can already read the database during its ten minutes could
guess it offline. Reading the database needs the rights to run `pair-code` anyway; the folder permission is the real control.

## Security posture

- Listens on `127.0.0.1` only. The endpoint is built from the port alone, so no URL setting can widen it.
- A request whose remote address is not loopback is refused with 403 even with a valid token.
- A request whose `Host` header is not `127.0.0.1`, `localhost` or `[::1]` is refused with 403, which defeats DNS rebinding.
- A body must be `application/json` (415 otherwise), which forces a CORS preflight so a web page cannot send a "simple"
  cross-origin POST. No browser origin may call the agent until `PrintAgent:AllowedOrigins` lists it; Development adds
  `http://localhost:4200`.
- Network printers must be on a private address (10/8, 172.16/12, 192.168/16), checked when registering and again, against every
  address a host name resolves to, each time the agent connects.
- Text in a document can never become printer commands: control characters are neutralised before encoding.
- Errors are one JSON envelope (`{"error":{"code","message"}}`); a crash is a plain 500 with no detail. Logs carry job id,
  printer id, status and byte count, never a token, a code, a document or raw bytes.

## Data

State is one SQLite file, `agent.db`, in `PrintAgent:DataDirectory` (default `%ProgramData%\FlexiPOS\PrintAgent`). On start the
agent creates the folder, restricts it to SYSTEM, `BUILTIN\Administrators` and its own account with inheritance off, and
refuses to start if the folder already exists and is owned by anyone else. A second agent on the same folder refuses to start.
Deleting `agent.db` resets pairing, the printer list and the queue.

## Configuration

All keys are `PrintAgent:*`, in `appsettings.json` or environment variables (`PrintAgent__Port`). Defaults are in the contract
(section 7).

| Key | Default | Meaning |
|---|---|---|
| `Port` | 9631 | Loopback port |
| `AllowedOrigins` | none | Browser origins that may call the agent |
| `DataDirectory` | `%ProgramData%\FlexiPOS\PrintAgent` | Where `agent.db` lives |
| `AllowLoopbackPrinterAddresses` | false | Lets a printer address be 127.x.x.x. Tests only |
| `PairingCodeLifetimeMinutes` | 10 | Code validity |
| `PairingMaxFailedAttempts` | 5 | Wrong codes before the code is voided |
| `MaxRequestBodyBytes` | 1048576 | Largest request body |
| `MaxPendingJobsPerPrinter` | 1000 | Queued plus sent jobs a printer may hold |
| `MaxAttempts` | 6 | Attempts per job per round |
| `RetryDelaysSeconds` | 2, 5, 15, 60, 300 | Waits between attempts; the last repeats |
| `ProbeIntervalSeconds` | 30 | How often printers are checked |
| `ConnectTimeoutSeconds` | 5 | Network connect timeout |
| `WriteTimeoutSeconds` | 10 | Network and spooler write timeout |
| `ContentRetentionHours` | 24 | How long a finished job's content is kept |
| `RecordRetentionDays` | 30 | How long a finished job's record and history are kept |

## Printing, in one paragraph

`POST /v1/jobs` writes the job to disk and answers 202 before it touches a printer, so a sale finishes even if the printer is
jammed. Each printer has its own lane: first in, first out, independent of the others. A failed attempt is retried after
2, 5, 15, 60 and 300 seconds, six attempts in all; then the job is `failed` and `POST /v1/jobs/{id}/retry` gives it six more.
A `job_id` is an idempotency key: the same job sent twice prints once. Delivery is **at-least-once**: a job that was in flight
when the agent stopped is delivered again on the next start, so a crash mid-write can print a receipt twice, but a job is never
silently lost. `printed` means the transport took the whole job (the Windows spooler accepted the document, or the printer's
TCP stack took every byte), not that paper came out. Content is deleted 24 hours after a job finishes, the record after 30 days.

## Not done yet

- MSI installer (the deployment doc calls for one); the scripts above are the interim.
- Code signing, auto-update via the heartbeat.
- Label (ZPL) and A4/PDF output, Bluetooth printers.
- Sinhala and Tamil text on receipts: it prints as `?` today (code pages have no such letters). Needs rasterised text; raw
  ESC/POS is the workaround.
- Barcodes, QR codes, logos and double-size text in the document model (use `raw` meanwhile).
- Real device status (`DLE EOT`), so `printed` could mean more than "the transport accepted it".
- Per-printer cash drawer pin and code page; routing rules; server push; named or multiple credentials; relay jobs from the backend.
- The Windows spooler code path has never run against a real printer; the hardware checklist (AC-42 in the T-015 spec) is open.
- No CI pipeline builds this folder yet; run `dotnet test` here.
