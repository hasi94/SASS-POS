namespace FlexiPOS.PrintAgent.Printers;

/// <summary>Probes every registered printer when the agent starts and then every <c>ProbeIntervalSeconds</c>.</summary>
internal sealed class ProbeService(
    PrinterStore store,
    PrinterHealthService health,
    PrintAgentOptions options,
    TimeProvider time,
    ILogger<ProbeService> logger) : BackgroundService
{
    private readonly TaskCompletionSource _ready = new(TaskCreationOptions.RunContinuationsAsynchronously);

    /// <summary>Completes once the start-up probe is done and the interval timer exists (tests advance the clock after this).</summary>
    public Task Ready => _ready.Task;

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        try
        {
            await ProbeAllAsync(stoppingToken);

            using var timer = new PeriodicTimer(options.ProbeInterval, time);
            _ready.TrySetResult();

            while (await timer.WaitForNextTickAsync(stoppingToken))
            {
                await ProbeAllAsync(stoppingToken);
            }
        }
        catch (OperationCanceledException)
        {
            // Stopping.
        }
    }

    public async Task ProbeAllAsync(CancellationToken ct)
    {
        try
        {
            var printers = store.List();
            await Task.WhenAll(printers.Select(printer => health.ProbeAsync(printer.Id, ct)));
        }
        catch (Exception exception) when (exception is not OperationCanceledException)
        {
            logger.LogWarning(exception, "A probe round failed.");
        }
    }
}
