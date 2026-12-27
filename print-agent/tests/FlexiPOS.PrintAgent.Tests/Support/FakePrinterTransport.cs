using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Tests.Support;

internal sealed record Delivery(string PrinterId, string DocumentName, byte[] Bytes);

/// <summary>
/// The transport layer for host and lane tests: no socket, no spooler. Behaviour is set per printer id (default:
/// every send succeeds and every probe says online). Every call is recorded, so a test can assert what was
/// delivered, how often, and in what order. It is both the <see cref="IPrinterTransportFactory"/> and the transport.
/// </summary>
internal sealed class FakePrinterTransport : IPrinterTransportFactory, IPrinterTransport
{
    private readonly object _gate = new();
    private readonly List<Delivery> _attempts = [];
    private readonly List<Delivery> _delivered = [];
    private readonly Dictionary<string, int> _attemptCounts = [];
    private readonly Dictionary<string, int> _probeCounts = [];
    private readonly Dictionary<string, Func<int, CancellationToken, Task>> _behaviours = [];
    private readonly Dictionary<string, ProbeResult> _probes = [];

    /// <summary>Every call to <c>SendAsync</c>, in call order, whether it then succeeded, failed or hung.</summary>
    public IReadOnlyList<Delivery> Attempts
    {
        get
        {
            lock (_gate)
            {
                return [.. _attempts];
            }
        }
    }

    /// <summary>The sends that completed successfully, in completion order.</summary>
    public IReadOnlyList<Delivery> Delivered
    {
        get
        {
            lock (_gate)
            {
                return [.. _delivered];
            }
        }
    }

    public IPrinterTransport For(Printer printer) => this;

    public int AttemptsFor(string printerId)
    {
        lock (_gate)
        {
            return _attemptCounts.GetValueOrDefault(printerId);
        }
    }

    public int ProbesFor(string printerId)
    {
        lock (_gate)
        {
            return _probeCounts.GetValueOrDefault(printerId);
        }
    }

    public IReadOnlyList<Delivery> DeliveredTo(string printerId) =>
        Delivered.Where(delivery => delivery.PrinterId == printerId).ToList();

    /// <summary>Replaces the behaviour for a printer: gets the 1-based attempt number; throw to fail, await to hang.</summary>
    public FakePrinterTransport Behave(string printerId, Func<int, CancellationToken, Task> behaviour)
    {
        lock (_gate)
        {
            _behaviours[printerId] = behaviour;
        }

        return this;
    }

    public FakePrinterTransport Succeeds(string printerId) => Behave(printerId, (_, _) => Task.CompletedTask);

    public FakePrinterTransport AlwaysFails(string printerId, DeliveryFailure failure) =>
        Behave(printerId, (_, _) => Task.FromException(failure));

    /// <summary>Fails the first <paramref name="times"/> attempts with <paramref name="failure"/>, then succeeds.</summary>
    public FakePrinterTransport FailsTimes(string printerId, int times, DeliveryFailure failure) =>
        Behave(printerId, (attempt, _) => attempt <= times ? Task.FromException(failure) : Task.CompletedTask);

    /// <summary>Never completes until cancelled (a printer that accepted the connection and then stalled).</summary>
    public FakePrinterTransport Hangs(string printerId) =>
        Behave(printerId, async (_, ct) => await Task.Delay(Timeout.Infinite, ct));

    public FakePrinterTransport ProbeSays(string printerId, ProbeResult result)
    {
        lock (_gate)
        {
            _probes[printerId] = result;
        }

        return this;
    }

    public async Task SendAsync(Printer printer, string documentName, byte[] bytes, CancellationToken ct)
    {
        Func<int, CancellationToken, Task>? behaviour;
        int attempt;
        var delivery = new Delivery(printer.Id, documentName, bytes);

        lock (_gate)
        {
            attempt = _attemptCounts.GetValueOrDefault(printer.Id) + 1;
            _attemptCounts[printer.Id] = attempt;
            _attempts.Add(delivery);
            _behaviours.TryGetValue(printer.Id, out behaviour);
        }

        await (behaviour?.Invoke(attempt, ct) ?? Task.CompletedTask);

        lock (_gate)
        {
            _delivered.Add(delivery);
        }
    }

    public Task<ProbeResult> ProbeAsync(Printer printer, CancellationToken ct)
    {
        lock (_gate)
        {
            _probeCounts[printer.Id] = _probeCounts.GetValueOrDefault(printer.Id) + 1;

            return Task.FromResult(_probes.GetValueOrDefault(printer.Id) ?? ProbeResult.Online);
        }
    }
}
