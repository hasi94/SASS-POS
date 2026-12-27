using System.Collections.Concurrent;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Queue;

/// <summary>What the endpoints need from delivery: to be told that a printer has new work.</summary>
internal interface IJobNotifier
{
    void Notify(string printerId);
}

/// <summary>
/// Owns the delivery lanes: one long-running task per printer that has work, created on demand and started at launch for
/// every printer that already has queued jobs. Submitting a job never waits for any of this; it only wakes the lane.
/// </summary>
internal sealed class PrintScheduler(
    JobStore jobs,
    PrinterStore printers,
    IPrinterTransportFactory transports,
    PrinterGate gate,
    PrinterHealthService health,
    PrintAgentOptions options,
    TimeProvider time,
    ILoggerFactory loggers) : IJobNotifier, IDisposable
{
    private readonly ConcurrentDictionary<string, (PrinterLane Lane, Task Run)> _lanes = new(StringComparer.Ordinal);
    private readonly CancellationTokenSource _stopping = new();
    private readonly RetryPolicy _retry = RetryPolicy.From(options);

    /// <summary>Wakes (and if need be starts) the lane for a printer. Cheap and non-blocking.</summary>
    public void Notify(string printerId)
    {
        if (_stopping.IsCancellationRequested)
        {
            return;
        }

        var (lane, _) = _lanes.GetOrAdd(printerId, id =>
        {
            var created = new PrinterLane(
                id, jobs, printers, transports, gate, health, _retry, time, loggers.CreateLogger<PrinterLane>());

            return (created, Task.Run(() => created.RunAsync(_stopping.Token)));
        });

        lane.Notify();
    }

    /// <summary>Starts a lane for every printer that already has jobs waiting (after a restart).</summary>
    public void StartPending()
    {
        foreach (var printerId in jobs.PrintersWithPendingJobs())
        {
            Notify(printerId);
        }
    }

    /// <summary>
    /// Tells every lane to stop and waits for them. A lane that was mid-delivery leaves its job <c>sent</c>; the next start
    /// records that attempt as interrupted and delivers the job again.
    /// </summary>
    public async Task StopAsync(CancellationToken cancellationToken)
    {
        await _stopping.CancelAsync();

        try
        {
            await Task.WhenAll(_lanes.Values.Select(entry => entry.Run)).WaitAsync(cancellationToken);
        }
        catch (OperationCanceledException)
        {
            // The host's shutdown budget ran out; the lanes were told to stop.
        }
    }

    public void Dispose() => _stopping.Dispose();
}

/// <summary>Ties the scheduler to the host's life: lanes start with the agent and stop with it.</summary>
internal sealed class SchedulerHost(PrintScheduler scheduler) : IHostedService
{
    public Task StartAsync(CancellationToken cancellationToken)
    {
        scheduler.StartPending();

        return Task.CompletedTask;
    }

    public Task StopAsync(CancellationToken cancellationToken) => scheduler.StopAsync(cancellationToken);
}
