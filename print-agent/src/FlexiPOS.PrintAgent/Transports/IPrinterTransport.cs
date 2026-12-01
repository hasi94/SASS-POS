using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>The stable codes that start every delivery error text (contract: Error text).</summary>
internal static class DeliveryErrorCodes
{
    public const string ConnectRefused = "connect_refused";
    public const string ConnectTimeout = "connect_timeout";
    public const string WriteTimeout = "write_timeout";
    public const string AddressNotAllowed = "address_not_allowed";
    public const string SpoolerError = "spooler_error";
    public const string SpoolerUnavailable = "spooler_unavailable";
    public const string IoError = "io_error";
    public const string Interrupted = "interrupted";
}

/// <summary>
/// A delivery or probe that did not succeed. <see cref="Text"/> is what lands in <c>last_error</c> and in the attempt
/// history: a stable <see cref="Code"/>, then <c>: </c>, then detail for people. <see cref="HealthHint"/> is the printer
/// status this failure implies (D-27): a refused or timed-out connect means <c>offline</c>, a stalled write means
/// <c>error</c>. The message never contains document content.
/// </summary>
internal sealed class DeliveryFailure(string code, string message, string healthHint) : Exception(message)
{
    public string Code { get; } = code;

    public string HealthHint { get; } = healthHint;

    public string Text => $"{Code}: {Message}";
}

/// <summary>What a probe found. <paramref name="Error"/> is set for <c>offline</c> and <c>error</c>, as <c>code: detail</c>.</summary>
internal sealed record ProbeResult(string Status, string? Error = null)
{
    public static ProbeResult Online { get; } = new(PrinterStatus.Online);
}

/// <summary>How bytes reach one kind of printer. Both members throw <see cref="DeliveryFailure"/> for an expected failure.</summary>
internal interface IPrinterTransport
{
    /// <summary>Delivers all of <paramref name="bytes"/> or fails; there is no partial success.</summary>
    Task SendAsync(Printer printer, string documentName, byte[] bytes, CancellationToken ct);

    /// <summary>Checks that the printer can be reached, without sending it anything.</summary>
    Task<ProbeResult> ProbeAsync(Printer printer, CancellationToken ct);
}

/// <summary>Picks the transport for a printer from its connection. A seam, so lanes and probes run against fakes.</summary>
internal interface IPrinterTransportFactory
{
    IPrinterTransport For(Printer printer);
}

internal sealed class PrinterTransportFactory(NetworkTransport network, SpoolerTransport spooler) : IPrinterTransportFactory
{
    public IPrinterTransport For(Printer printer) =>
        PrinterConnections.IsSpooler(printer.Connection) ? spooler : network;
}
