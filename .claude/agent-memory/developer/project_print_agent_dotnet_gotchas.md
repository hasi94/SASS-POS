---
name: print-agent-dotnet-gotchas
description: Measured .NET/Windows behaviours in print-agent/ that changed how tests and code were written (socket write blocking, SQLite timeouts, stale --no-build, CA1416, xunit analyzers)
metadata:
  type: project
---

Facts measured while building T-015 phase 1 (print-agent/, .NET 8, Windows 11):

- **A single big `NetworkStream.WriteAsync` never blocks on Windows** when SO_SNDBUF > 0: 32 MiB and 256 MiB
  completed in ms against a peer that never reads (AFD accepts one send whole). Only `SendBufferSize = 0` makes it
  wait for the peer. A write-timeout test needs `new TcpPrinterConnector(0)`, and the reading-listener control with the
  same setting. Production default is unchanged, so on Windows a stalled printer only surfaces as `write_timeout` for
  sends the kernel will not take whole; flagged to the architect.
- A refused loopback connect takes ~2.0 s to report on Windows (two tests pay it).
- Microsoft.Data.Sqlite: `CommandTimeout` default 30 s retries a busy statement; **0 means retry forever** (a test hung).
  `BeginTransaction(deferred: false)` is BEGIN IMMEDIATE (proved by a test with `busy_timeout=0`, `CommandTimeout=1`).
- `dotnet test --no-build` after a **failed** build silently runs the previous (possibly mutated) binaries. Always read
  the build output first; a green run after a failed build is not evidence.
- Test project: xunit analyzers are errors (xUnit1031 blocking `.GetAwaiter().GetResult()`, xUnit1026 unused theory
  params); a public test class cannot take an internal type in a method signature (CS0051), so enums used as theory
  data (`TokenCheck`, `AddressProblem`) are `public`.
- `CS0162` unreachable-code is an error, so mutants like `if (false)` do not compile; use `x && false`-style or
  `== "never"` mutants.
- `CommandTimeout`, `[SupportedOSPlatform("windows")]` on Windows-only test methods, and `[UnsupportedOSPlatform]` for
  `File.GetUnixFileMode` are needed or CA1416 fails the build.
- Bash heredocs over a few KB fail here ("unexpected EOF"); use the Write tool for files. Mutation helper that
  restores byte-identically and prints md5: keep it in the scratchpad, not the repo.
