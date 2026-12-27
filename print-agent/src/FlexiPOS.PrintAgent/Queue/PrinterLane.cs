using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Rendering;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Queue;

internal enum LaneState
{
    /// <summary>Nothing queued for this printer.</summary>
    Idle,

    /// <summary>The head job is waiting out a retry delay; <see cref="LaneStep.Wait"/> says for how long.</summary>
    Waiting,

    /// <summary>A job was handled (delivered, failed, requeued or cancelled under the lane); look again at once.</summary>
    Progressed,
}

internal readonly record struct LaneStep(LaneState State, TimeSpan Wait = default);

/// <summary>
/// One printer's delivery lane: strictly first in, first out, independent of every other lane (A-13, D-9). It looks at the
/// head job (the lowest sequence number still queued or sent), waits out its retry delay if it has one, claims it with a
/// conditional update, renders it for the printer's current width, sends it while holding the printer's gate, and records
/// the outcome. A job that has <c>failed</c> or been <c>cancelled</c> is no longer the head, so it never blocks the next.
/// </summary>
internal sealed class PrinterLane(
    string printerId,
    JobStore jobs,
    PrinterStore printers,
    IPrinterTransportFactory transports,
    PrinterGate gate,
    PrinterHealthService health,
    RetryPolicy retry,
    TimeProvider time,
    ILogger logger)
{
    private readonly SemaphoreSlim _signal = new(0);

    public string PrinterId => printerId;

    /// <summary>Wakes the lane: a job arrived, or the head was cancelled or retried.</summary>
    public void Notify()
    {
        if (_signal.CurrentCount == 0)
        {
            _signal.Release();
        }
    }

    /// <summary>Runs until cancelled. Cancelling leaves a job that was mid-delivery as <c>sent</c> (A-14); the next start recovers it.</summary>
    public async Task RunAsync(CancellationToken ct)
    {
        while (!ct.IsCancellationRequested)
        {
            LaneStep step;

            try
            {
                step = await RunOnceAsync(ct);
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                return;
            }
            catch (Exception exception)
            {
                // A storage hiccup must not kill the lane for the rest of the day: log it and look again shortly.
                logger.LogError(exception, "Lane for printer {PrinterId} failed unexpectedly; retrying shortly.", printerId);
                step = new LaneStep(LaneState.Waiting, TimeSpan.FromSeconds(1));
            }

            try
            {
                switch (step.State)
                {
                    case LaneState.Progressed:
                        break;
                    case LaneState.Idle:
                        await _signal.WaitAsync(ct);
                        break;
                    default:
                        await WaitAsync(step.Wait, ct);
                        break;
                }
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                return;
            }
        }
    }

    private async Task WaitAsync(TimeSpan wait, CancellationToken ct)
    {
        using var loser = CancellationTokenSource.CreateLinkedTokenSource(ct);
        var signalled = _signal.WaitAsync(loser.Token);
        var elapsed = Task.Delay(wait, time, loser.Token);

        await Task.WhenAny(signalled, elapsed);
        await loser.CancelAsync();

        // Whichever lost is cancelled; swallow that, but let a real cancellation through.
        ct.ThrowIfCancellationRequested();
    }

    /// <summary>One look at the queue: do at most one job's worth of work and say what to do next.</summary>
    public async Task<LaneStep> RunOnceAsync(CancellationToken ct)
    {
        if (jobs.Head(printerId) is not { } head)
        {
            return new LaneStep(LaneState.Idle);
        }

        if (head.Status == JobStatus.Sent)
        {
            // Nothing else delivers this printer's jobs, so a sent head is a leftover (an earlier unexpected error).
            // Treat it exactly as start-up recovery would.
            logger.LogWarning("Job {JobId} on printer {PrinterId} was left in progress; putting it back.", head.Id, printerId);
            jobs.RequeueStuck(printerId);

            return new LaneStep(LaneState.Progressed);
        }

        var now = time.GetUtcNow().ToUnixTimeMilliseconds();

        if (head.NextAttemptAt is { } due && due > now)
        {
            return new LaneStep(LaneState.Waiting, TimeSpan.FromMilliseconds(due - now));
        }

        if (!jobs.Claim(head.Seq))
        {
            return new LaneStep(LaneState.Progressed);   // cancelled between looking and claiming
        }

        var startedAt = time.GetUtcNow().ToUnixTimeMilliseconds();
        var attempt = head.Attempts + 1;
        DeliveryFailure? failure = null;
        var bytes = 0;

        Printer? printer = null;
        var recorded = false;

        try
        {
            printer = printers.Get(printerId);
            var stored = jobs.GetContent(head.Seq);

            if (printer is null)
            {
                failure = new DeliveryFailure(DeliveryErrorCodes.IoError, "The printer is no longer registered.", PrinterStatus.Unknown);
            }
            else if (stored is null)
            {
                failure = new DeliveryFailure(DeliveryErrorCodes.IoError, "The job's content is no longer stored.", PrinterStatus.Unknown);
            }
            else
            {
                var content = ContentParser.FromStored(head.ContentFormat, stored);
                var payload = EscPosRenderer.RenderJob(content, printer.CharsPerLine, head.Copies);
                bytes = payload.Length;

                var semaphore = gate.For(printerId);
                await semaphore.WaitAsync(ct);

                try
                {
                    try
                    {
                        await transports.For(printer).SendAsync(printer, head.Id, payload, ct);
                    }
                    catch (DeliveryFailure delivery)
                    {
                        failure = delivery;
                    }

                    // The outcome is committed first: if the agent dies after the bytes left, the job is re-sent on
                    // restart rather than lost.
                    RecordOutcome(head, startedAt, failure);
                    recorded = true;
                    await health.ApplyDeliveryOutcomeAsync(printer, failure, ct);
                }
                finally
                {
                    semaphore.Release();
                }

                Log(head, attempt, bytes, failure);

                return new LaneStep(LaneState.Progressed);
            }
        }
        catch (OperationCanceledException) when (ct.IsCancellationRequested)
        {
            // Stopping: the job stays 'sent' with no outcome, and is recovered at the next start.
            throw;
        }
        catch (Exception exception) when (exception is not DeliveryFailure)
        {
            // Never log the exception text: it could quote document content. The type is enough to find the bug.
            logger.LogError("Job {JobId} on printer {PrinterId}: unexpected {ExceptionType} while delivering.", head.Id, printerId, exception.GetType().Name);

            if (recorded)
            {
                // The outcome is already committed; only the printer's health update failed. Do not record a second one.
                return new LaneStep(LaneState.Progressed);
            }

            failure = new DeliveryFailure(DeliveryErrorCodes.IoError, $"Unexpected error while delivering ({exception.GetType().Name}).", PrinterStatus.Unknown);
        }

        RecordOutcome(head, startedAt, failure);
        Log(head, attempt, bytes, failure);

        return new LaneStep(LaneState.Progressed);
    }

    private void RecordOutcome(Job claimed, long startedAt, DeliveryFailure? failure)
    {
        if (failure is null)
        {
            jobs.RecordSuccess(claimed.Seq, startedAt);
        }
        else
        {
            jobs.RecordFailure(claimed.Seq, startedAt, failure.Text, retry);
        }
    }

    private void Log(Job job, int attempt, int bytes, DeliveryFailure? failure)
    {
        // Job id, printer id, status and byte count only (D-16): never the document, the bytes or the printer's address.
        if (failure is null)
        {
            logger.LogInformation("Job {JobId} on printer {PrinterId}: printed ({Bytes} bytes, attempt {Attempt}).", job.Id, printerId, bytes, attempt);
        }
        else
        {
            logger.LogWarning("Job {JobId} on printer {PrinterId}: attempt {Attempt} failed with {Code} ({Bytes} bytes).", job.Id, printerId, attempt, failure.Code, bytes);
        }
    }
}
