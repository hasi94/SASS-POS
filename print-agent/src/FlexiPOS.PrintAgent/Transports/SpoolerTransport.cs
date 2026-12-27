using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>
/// Delivery to a Windows printer (<c>usb</c> or <c>os_driver</c>) as a RAW document named after the job id, to the
/// printer whose Windows name is the printer's address (AC-40). <c>printed</c> means the spooler accepted the document;
/// Windows then queues it itself. The spooler calls block, so they run on a worker thread under the write timeout. A
/// call that outlives its timeout cannot be cancelled; it finishes in the background and may still print, which is the
/// at-least-once trade the contract states.
/// </summary>
internal sealed class SpoolerTransport(ISpooler spooler, PrintAgentOptions options, TimeProvider time) : IPrinterTransport
{
    public async Task SendAsync(Printer printer, string documentName, byte[] bytes, CancellationToken ct)
    {
        if (!spooler.IsAvailable)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.SpoolerUnavailable, "This host has no Windows print spooler.", PrinterStatus.Unknown);
        }

        try
        {
            await Task.Run(() => spooler.WriteRaw(printer.Address, documentName, bytes), CancellationToken.None)
                .WaitAsync(options.WriteTimeout, time, ct);
        }
        catch (TimeoutException)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.WriteTimeout,
                $"The Windows spooler did not accept the document for '{printer.Address}' within {options.WriteTimeout.TotalSeconds:0} seconds.",
                PrinterStatus.Error);
        }
        catch (Exception exception) when (exception is not OperationCanceledException)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.SpoolerError,
                $"The Windows spooler refused the document for '{printer.Address}': {exception.Message}",
                PrinterStatus.Unknown);
        }
    }

    public async Task<ProbeResult> ProbeAsync(Printer printer, CancellationToken ct)
    {
        if (!spooler.IsAvailable)
        {
            return new ProbeResult(PrinterStatus.Unknown);
        }

        try
        {
            var state = await Task.Run(() => spooler.GetState(printer.Address), CancellationToken.None)
                .WaitAsync(options.WriteTimeout, time, ct);

            return state switch
            {
                null => new ProbeResult(
                    PrinterStatus.Offline,
                    $"{DeliveryErrorCodes.SpoolerError}: no installed printer is named '{printer.Address}'."),
                { Status: PrinterStatus.Error } error => new ProbeResult(
                    PrinterStatus.Error, $"{DeliveryErrorCodes.SpoolerError}: {error.Detail ?? "the printer reports an error"}"),
                { Status: PrinterStatus.Offline } => new ProbeResult(
                    PrinterStatus.Offline, $"{DeliveryErrorCodes.SpoolerError}: the printer is offline in Windows."),
                _ => new ProbeResult(state.Status),
            };
        }
        catch (Exception exception) when (exception is not OperationCanceledException)
        {
            // The spooler could not be asked: the printer's state is simply not known.
            return new ProbeResult(
                PrinterStatus.Unknown,
                $"{DeliveryErrorCodes.SpoolerError}: could not read the printer state: {exception.Message}");
        }
    }
}
