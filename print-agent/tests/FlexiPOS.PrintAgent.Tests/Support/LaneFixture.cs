using System.Text.Json;
using System.Text.Json.Nodes;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging.Abstractions;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>
/// Real stores over a temporary database, a fake clock and a fake transport, with no host and no background tasks: a test
/// drives <see cref="PrinterLane.RunOnceAsync"/> itself and advances the clock by exactly the delay it expects.
/// </summary>
internal sealed class LaneFixture : IDisposable
{
    private readonly TempDirectory _temp = new();

    public LaneFixture(PrintAgentOptions? options = null)
    {
        Options = options ?? new PrintAgentOptions();
        Time = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        Database = new AgentDatabase(DataDirectory.Prepare(Path.Combine(_temp.FullPath, "agent")));
        Database.EnsureSchema();
        Printers = new PrinterStore(Database, Time);
        Jobs = new JobStore(Database, Time, Options);
        Transport = new FakePrinterTransport();
        Gate = new PrinterGate();
        Health = new PrinterHealthService(Printers, Transport, Gate, new StoppedLifetime(), NullLogger<PrinterHealthService>.Instance);
        Retry = RetryPolicy.From(Options);
    }

    public PrintAgentOptions Options { get; }

    public FakeTimeProvider Time { get; }

    public AgentDatabase Database { get; }

    public PrinterStore Printers { get; }

    public JobStore Jobs { get; }

    public FakePrinterTransport Transport { get; }

    public PrinterGate Gate { get; }

    public PrinterHealthService Health { get; }

    public RetryPolicy Retry { get; }

    public PrinterLane Lane(string printerId) =>
        new(printerId, Jobs, Printers, Transport, Gate, Health, Retry, Time, NullLogger.Instance);

    /// <summary>Runs one SQL statement against the fixture's database and closes the connection.</summary>
    public void Sql(string sql)
    {
        using var connection = Database.Open();
        connection.Execute(sql);
    }

    public void AddPrinter(string id, int charsPerLine = 42, string connection = "network", string address = "192.168.1.50:9100")
    {
        using var connectionToDb = Database.Open();
        connectionToDb.Execute(
            """
            INSERT INTO printers (id, name, type, connection, address, language, paper_width_mm, chars_per_line, status, created_at, updated_at)
            VALUES ($id, 'Printer', 'receipt', $connection, $address, 'escpos', $width, $cpl, 'unknown', 0, 0);
            """,
            ("$id", id), ("$connection", connection), ("$address", address),
            ("$width", charsPerLine == 32 ? 58 : 80), ("$cpl", charsPerLine));
    }

    /// <summary>Stores a job through the same validation and insert the endpoint uses.</summary>
    public Job Submit(string jobId, string printerId = "p1", string documentType = "receipt", int? copies = null, JsonNode? content = null)
    {
        var body = FlexiPOS.PrintAgent.Tests.Support.Jobs.Body(jobId, printerId, documentType, copies, content);
        using var document = JsonDocument.Parse(body.ToJsonString());
        var errors = new List<ValidationError>();
        var submission = JobSubmission.Parse(document.RootElement, errors) ?? throw new InvalidOperationException(string.Join(", ", errors.Select(e => $"{e.Path}:{e.Code}")));
        var (outcome, job) = Jobs.Insert(submission);

        return outcome == InsertOutcome.Created ? job! : throw new InvalidOperationException($"Insert gave {outcome}.");
    }

    public Job JobById(string id) => Jobs.Get(id) ?? throw new InvalidOperationException($"No job {id}.");

    public IReadOnlyList<JobAttempt> History(string id) => Jobs.History(JobById(id).Seq);

    /// <summary>Runs one lane step and returns it.</summary>
    public Task<LaneStep> Step(string printerId) => Lane(printerId).RunOnceAsync(CancellationToken.None);

    public void Dispose() => _temp.Dispose();

    private sealed class StoppedLifetime : IHostApplicationLifetime
    {
        public CancellationToken ApplicationStarted => CancellationToken.None;

        public CancellationToken ApplicationStopping => CancellationToken.None;

        public CancellationToken ApplicationStopped => CancellationToken.None;

        public void StopApplication()
        {
        }
    }
}
