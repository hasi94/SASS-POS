namespace FlexiPOS.PrintAgent.Queue;

/// <summary>What one retention sweep removed.</summary>
internal readonly record struct SweepResult(int ContentPurged, int RecordsDeleted);

/// <summary>
/// Keeps the print log honest about how long it holds customer data (D-14, AC-32). A job's content (the document or the
/// raw bytes) is deleted once the job has been finished for <c>ContentRetentionHours</c> (24 h); the job record and its
/// attempt history go after <c>RecordRetentionDays</c> (30 d). "Finished" is <c>printed</c>, <c>failed</c> or
/// <c>cancelled</c>; a job that is still queued or sent is never touched, however old. The database runs with
/// <c>secure_delete</c>, so the purged bytes are overwritten, not just unlinked.
/// </summary>
internal sealed class RetentionService(
    JobStore jobs,
    PrintAgentOptions options,
    TimeProvider time,
    ILogger<RetentionService> logger) : BackgroundService
{
    public static readonly TimeSpan SweepInterval = TimeSpan.FromHours(1);

    private readonly TaskCompletionSource _ready = new(TaskCreationOptions.RunContinuationsAsynchronously);

    /// <summary>Completes once the start-up sweep is done and the hourly timer exists (tests advance the clock after this).</summary>
    public Task Ready => _ready.Task;

    /// <summary>One sweep, as of the injected clock.</summary>
    public SweepResult RunOnce()
    {
        var now = time.GetUtcNow();
        var purged = jobs.PurgeContent((now - options.ContentRetention).ToUnixTimeMilliseconds());
        var deleted = jobs.DeleteRecords((now - options.RecordRetention).ToUnixTimeMilliseconds());

        if (purged > 0 || deleted > 0)
        {
            logger.LogInformation("Retention: purged the content of {Purged} job(s) and deleted {Deleted} record(s).", purged, deleted);
        }

        return new SweepResult(purged, deleted);
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        try
        {
            Sweep();

            using var timer = new PeriodicTimer(SweepInterval, time);
            _ready.TrySetResult();

            while (await timer.WaitForNextTickAsync(stoppingToken))
            {
                Sweep();
            }
        }
        catch (OperationCanceledException)
        {
            // Stopping.
        }
    }

    private void Sweep()
    {
        try
        {
            RunOnce();
        }
        catch (Exception exception)
        {
            // Retention is housekeeping: a failed sweep is reported and tried again next hour, never fatal.
            logger.LogWarning(exception, "A retention sweep failed.");
        }
    }
}
