using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Tests.Support;

internal sealed record RawWrite(string PrinterName, string DocumentName, byte[] Data);

/// <summary>
/// An in-memory Windows spooler. Installed printers are whatever is in <see cref="Printers"/>; each reports
/// <see cref="States"/>[name] or, by default, online. Every submitted document is kept in <see cref="Writes"/>.
/// The real <c>WindowsSpooler</c> is constructed by no test.
/// </summary>
internal sealed class FakeSpooler : ISpooler
{
    private readonly object _gate = new();
    private readonly List<RawWrite> _writes = [];

    public bool IsAvailable { get; set; } = true;

    public List<SpoolerPrinter> Printers { get; } = [];

    public Dictionary<string, SpoolerPrinterState> States { get; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Thrown by <see cref="Enumerate"/> when set.</summary>
    public Exception? EnumerateFailure { get; set; }

    /// <summary>Thrown by <see cref="WriteRaw"/> when set, instead of recording the document.</summary>
    public Exception? WriteFailure { get; set; }

    /// <summary>Called inside <see cref="WriteRaw"/> before the document is recorded; may block or throw.</summary>
    public Action<RawWrite>? OnWrite { get; set; }

    public IReadOnlyList<RawWrite> Writes
    {
        get
        {
            lock (_gate)
            {
                return [.. _writes];
            }
        }
    }

    public FakeSpooler Install(string name, bool isDefault = false, string driver = "Generic / Text Only")
    {
        Printers.Add(new SpoolerPrinter(name, isDefault, driver));

        return this;
    }

    public IReadOnlyList<SpoolerPrinter> Enumerate() =>
        EnumerateFailure is { } failure ? throw failure : [.. Printers];

    public SpoolerPrinterState? GetState(string printerName)
    {
        if (!Printers.Any(printer => string.Equals(printer.Name, printerName, StringComparison.OrdinalIgnoreCase)))
        {
            return null;
        }

        return States.TryGetValue(printerName, out var state) ? state : new SpoolerPrinterState(PrinterStatus.Online);
    }

    public void WriteRaw(string printerName, string documentName, byte[] data)
    {
        var write = new RawWrite(printerName, documentName, data);

        OnWrite?.Invoke(write);

        if (WriteFailure is { } failure)
        {
            throw failure;
        }

        lock (_gate)
        {
            _writes.Add(write);
        }
    }
}
