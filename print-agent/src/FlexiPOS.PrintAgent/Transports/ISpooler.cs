using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>A printer installed in the Windows spooler.</summary>
internal sealed record SpoolerPrinter(string Name, bool IsDefault, string DriverName);

/// <summary>What the spooler says about one printer, already mapped to the agent's four statuses.</summary>
/// <param name="Status">One of the <c>PrinterStatus</c> values.</param>
/// <param name="Detail">Human text for an error state ("paper out"); null otherwise.</param>
internal sealed record SpoolerPrinterState(string Status, string? Detail = null);

/// <summary>
/// The Windows print spooler, behind an interface (D-19): tests use a fake, and a host that is not Windows uses
/// <see cref="UnavailableSpooler"/>. Every member blocks, so callers that must not wait run it on a worker thread.
/// </summary>
internal interface ISpooler
{
    /// <summary>False on a host without a spooler; discovery is then empty and delivery fails with <c>spooler_unavailable</c>.</summary>
    bool IsAvailable { get; }

    IReadOnlyList<SpoolerPrinter> Enumerate();

    /// <summary>The mapped state of the named printer, or null when no installed printer has that name.</summary>
    SpoolerPrinterState? GetState(string printerName);

    /// <summary>Submits <paramref name="data"/> as a RAW document named <paramref name="documentName"/>. Throws on any failure.</summary>
    void WriteRaw(string printerName, string documentName, byte[] data);
}

/// <summary>A host with no Windows spooler: discovery is empty, state is unknown, and delivery is refused before it gets here.</summary>
internal sealed class UnavailableSpooler : ISpooler
{
    public bool IsAvailable => false;

    public IReadOnlyList<SpoolerPrinter> Enumerate() => [];

    public SpoolerPrinterState? GetState(string printerName) => new(PrinterStatus.Unknown);

    public void WriteRaw(string printerName, string documentName, byte[] data) =>
        throw new NotSupportedException("There is no print spooler on this host.");
}
