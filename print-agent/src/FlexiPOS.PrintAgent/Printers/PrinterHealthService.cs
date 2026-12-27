using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>
/// Keeps each printer's <c>status</c>, <c>last_seen_at</c> and <c>last_error</c> true (AC-19). Probes skip a printer
/// whose gate is held by a delivery; for a network printer the delivery outcome is itself the probe.
/// </summary>
internal sealed class PrinterHealthService(
    PrinterStore store,
    IPrinterTransportFactory transports,
    PrinterGate gate,
    IHostApplicationLifetime lifetime,
    ILogger<PrinterHealthService> logger)
{
    /// <summary>
    /// Probes one printer and records the result. Returns false when the printer does not exist or its gate was
    /// busy (a delivery is in progress), in which case nothing is probed or changed.
    /// </summary>
    public async Task<bool> ProbeAsync(string printerId, CancellationToken ct)
    {
        var semaphore = gate.For(printerId);

        if (!await semaphore.WaitAsync(TimeSpan.Zero, ct))
        {
            return false;
        }

        try
        {
            if (store.Get(printerId) is not { } printer)
            {
                return false;
            }

            ProbeResult result;

            try
            {
                result = await transports.For(printer).ProbeAsync(printer, ct);
            }
            catch (Exception exception) when (exception is not OperationCanceledException)
            {
                // A probe must never take the agent down; the printer's state is simply not known.
                logger.LogWarning(exception, "Probe of printer {PrinterId} failed unexpectedly.", printerId);
                result = new ProbeResult(PrinterStatus.Unknown, $"{DeliveryErrorCodes.IoError}: the probe failed unexpectedly.");
            }

            store.UpdateHealth(printerId, result.Status, result.Error);

            return true;
        }
        finally
        {
            semaphore.Release();
        }
    }

    /// <summary>
    /// Records the outcome of a delivery attempt. The caller holds the printer's gate. A network printer's status
    /// comes from the outcome itself (success online; refused or connect timeout offline; write timeout error); a
    /// spooler printer is asked, because the spooler queues the document and its own state is the better evidence.
    /// </summary>
    public async Task ApplyDeliveryOutcomeAsync(Printer printer, DeliveryFailure? failure, CancellationToken ct)
    {
        if (!PrinterConnections.IsSpooler(printer.Connection))
        {
            if (failure is null)
            {
                store.UpdateHealth(printer.Id, PrinterStatus.Online, null);
            }
            else
            {
                store.UpdateHealth(printer.Id, failure.HealthHint, failure.Text);
            }

            return;
        }

        ProbeResult probe;

        try
        {
            probe = await transports.For(printer).ProbeAsync(printer, ct);
        }
        catch (Exception exception) when (exception is not OperationCanceledException)
        {
            logger.LogWarning(exception, "Probe of printer {PrinterId} failed unexpectedly.", printer.Id);
            probe = new ProbeResult(PrinterStatus.Unknown);
        }

        // If the document was refused but the spooler looks healthy, keep the refusal as the printer's last error.
        store.UpdateHealth(printer.Id, probe.Status, failure?.Text ?? probe.Error);
    }

    /// <summary>Probes in the background without delaying the caller (used after a registration change).</summary>
    public void RequestProbe(string printerId)
    {
        var stopping = lifetime.ApplicationStopping;

        _ = Task.Run(async () =>
        {
            try
            {
                await ProbeAsync(printerId, stopping);
            }
            catch (OperationCanceledException)
            {
                // Shutting down.
            }
            catch (Exception exception)
            {
                logger.LogWarning(exception, "Background probe of printer {PrinterId} failed.", printerId);
            }
        });
    }
}
