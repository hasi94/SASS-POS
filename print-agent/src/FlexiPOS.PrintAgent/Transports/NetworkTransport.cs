using System.Net;
using System.Net.Sockets;
using FlexiPOS.PrintAgent.Printers;

namespace FlexiPOS.PrintAgent.Transports;

/// <summary>An open connection to a printer. Disposing closes it.</summary>
internal interface IPrinterConnection : IAsyncDisposable
{
    Stream Stream { get; }

    /// <summary>Tells the peer no more data is coming (TCP FIN) while keeping the connection to finish the close.</summary>
    void ShutdownSend();
}

/// <summary>Opens TCP connections. A seam, so the connect timeout can be tested with a connector that never completes.</summary>
internal interface IPrinterConnector
{
    Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct);
}

/// <summary>
/// Opens plain TCP connections with the send buffer set to 0 (lead decision, recorded as D-31).
///
/// MEASURED on Windows 11 / .NET 8: with a normal send buffer a single <c>WriteAsync</c> of 32 MiB, or of 256 MiB,
/// completes in milliseconds against a peer that never reads, because Windows accepts one send whole however large
/// and only makes the next one wait. A job would then be reported <c>printed</c> while its bytes sat in the kernel and
/// could be lost if the printer went away. With SO_SNDBUF = 0 a send completes only as the peer's TCP stack takes the
/// data, so a stalled printer blocks the write (and times out as <c>write_timeout</c>) instead of yielding
/// <c>printed</c>.
/// </summary>
internal sealed class TcpPrinterConnector(int sendBufferSize = TcpPrinterConnector.ProductionSendBufferSize) : IPrinterConnector
{
    public const int ProductionSendBufferSize = 0;

    public int SendBufferSize { get; } = sendBufferSize;

    public async Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct)
    {
        var socket = new Socket(address.AddressFamily, SocketType.Stream, ProtocolType.Tcp)
        {
            NoDelay = true,
            SendBufferSize = SendBufferSize,
        };

        try
        {
            await socket.ConnectAsync(address, port, ct);

            return new Connection(socket);
        }
        catch
        {
            socket.Dispose();
            throw;
        }
    }

    internal sealed class Connection(Socket socket) : IPrinterConnection
    {
        public Socket Socket => socket;

        private readonly NetworkStream _stream = new(socket, ownsSocket: true);

        public Stream Stream => _stream;

        public void ShutdownSend()
        {
            try
            {
                socket.Shutdown(SocketShutdown.Send);
            }
            catch (SocketException)
            {
                // The peer already went away; the close below completes whatever is left.
            }
        }

        public ValueTask DisposeAsync()
        {
            _stream.Dispose();

            return ValueTask.CompletedTask;
        }
    }
}

/// <summary>
/// Raw TCP to a network printer (usually port 9100). The address is vetted every time, against every address a name
/// resolves to, and the connection is then made to a vetted address itself, so a DNS answer cannot change between
/// the check and the connect (D-11). Timeouts run on the injected clock.
/// </summary>
internal sealed class NetworkTransport(
    PrintAgentOptions options,
    IPrinterAddressPolicy policy,
    IHostResolver resolver,
    IPrinterConnector connector,
    TimeProvider time) : IPrinterTransport
{
    public async Task SendAsync(Printer printer, string documentName, byte[] bytes, CancellationToken ct)
    {
        var target = await ResolveAsync(printer, ct);
        await using var connection = await ConnectAsync(target, ct);

        using var timeout = new CancellationTokenSource(options.WriteTimeout, time);
        using var linked = CancellationTokenSource.CreateLinkedTokenSource(ct, timeout.Token);

        try
        {
            await connection.Stream.WriteAsync(bytes, linked.Token);
            await connection.Stream.FlushAsync(linked.Token);
            connection.ShutdownSend();
        }
        catch (OperationCanceledException) when (timeout.IsCancellationRequested && !ct.IsCancellationRequested)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.WriteTimeout,
                $"{printer.Address} accepted the connection but stopped taking data for {options.WriteTimeout.TotalSeconds:0} seconds.",
                PrinterStatus.Error);
        }
        catch (Exception exception) when (exception is IOException or SocketException or ObjectDisposedException)
        {
            // Connected, then the printer dropped the connection part-way: it is not simply offline.
            throw new DeliveryFailure(
                DeliveryErrorCodes.IoError,
                $"The connection to {printer.Address} failed while writing: {Describe(exception)}",
                PrinterStatus.Error);
        }
    }

    public async Task<ProbeResult> ProbeAsync(Printer printer, CancellationToken ct)
    {
        try
        {
            var target = await ResolveAsync(printer, ct);
            await using var connection = await ConnectAsync(target, ct);

            return ProbeResult.Online;
        }
        catch (DeliveryFailure failure)
        {
            return new ProbeResult(failure.HealthHint, failure.Text);
        }
    }

    /// <summary>The vetted address to connect to and the port.</summary>
    private async Task<(IPAddress Address, int Port)> ResolveAsync(Printer printer, CancellationToken ct)
    {
        if (!PrinterAddress.TryParse(printer.Address, out var parsed, out _))
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.IoError, $"The stored address '{printer.Address}' is not a valid host and port.", PrinterStatus.Error);
        }

        IPAddress[] addresses;

        if (parsed!.Literal is { } literal)
        {
            addresses = [literal];
        }
        else
        {
            try
            {
                addresses = await resolver.ResolveAsync(parsed.Host, ct);
            }
            catch (SocketException exception)
            {
                throw new DeliveryFailure(
                    DeliveryErrorCodes.IoError, $"The host name {parsed.Host} could not be resolved: {Describe(exception)}", PrinterStatus.Offline);
            }

            if (addresses.Length == 0)
            {
                throw new DeliveryFailure(
                    DeliveryErrorCodes.IoError, $"The host name {parsed.Host} did not resolve to any address.", PrinterStatus.Offline);
            }
        }

        // Every answer must be acceptable, not just the one used: a name that resolves to a private address and a
        // public one is refused outright rather than trusted to pick the private one.
        if (addresses.Any(address => !policy.IsAllowed(address)))
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.AddressNotAllowed,
                $"{parsed.Host} is not an address on the local network, so the agent will not connect to it.",
                PrinterStatus.Error);
        }

        // Prefer IPv4: the policy only admits IPv4 (or IPv4-mapped), so this is the first vetted address in practice.
        var chosen = addresses.FirstOrDefault(address => address.AddressFamily == AddressFamily.InterNetwork) ?? addresses[0];

        return (chosen.IsIPv4MappedToIPv6 ? chosen.MapToIPv4() : chosen, parsed.Port);
    }

    private async Task<IPrinterConnection> ConnectAsync((IPAddress Address, int Port) target, CancellationToken ct)
    {
        using var timeout = new CancellationTokenSource(options.ConnectTimeout, time);
        using var linked = CancellationTokenSource.CreateLinkedTokenSource(ct, timeout.Token);

        try
        {
            return await connector.ConnectAsync(target.Address, target.Port, linked.Token);
        }
        catch (OperationCanceledException) when (timeout.IsCancellationRequested && !ct.IsCancellationRequested)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.ConnectTimeout,
                $"No answer from {target.Address}:{target.Port} within {options.ConnectTimeout.TotalSeconds:0} seconds.",
                PrinterStatus.Offline);
        }
        catch (SocketException exception) when (exception.SocketErrorCode == SocketError.ConnectionRefused)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.ConnectRefused,
                $"{target.Address}:{target.Port} refused the connection.",
                PrinterStatus.Offline);
        }
        catch (SocketException exception) when (exception.SocketErrorCode == SocketError.TimedOut)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.ConnectTimeout,
                $"No answer from {target.Address}:{target.Port}.",
                PrinterStatus.Offline);
        }
        catch (SocketException exception)
        {
            throw new DeliveryFailure(
                DeliveryErrorCodes.IoError,
                $"Could not reach {target.Address}:{target.Port}: {Describe(exception)}",
                PrinterStatus.Offline);
        }
    }

    private static string Describe(Exception exception) =>
        exception is SocketException socket ? socket.SocketErrorCode.ToString() : exception.GetType().Name;
}
