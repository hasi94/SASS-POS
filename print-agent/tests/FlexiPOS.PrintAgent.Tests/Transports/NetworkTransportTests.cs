using System.Net;
using System.Net.Sockets;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Transports;

public sealed class NetworkTransportTests : IDisposable
{
    private readonly FakeTimeProvider _time = new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
    private readonly List<IDisposable> _cleanup = [];

    public void Dispose()
    {
        foreach (var item in _cleanup)
        {
            item.Dispose();
        }
    }

    private NetworkTransport Transport(
        IPrinterConnector? connector = null,
        IHostResolver? resolver = null,
        bool allowLoopback = true,
        PrintAgentOptions? options = null)
    {
        options ??= new PrintAgentOptions();
        options.AllowLoopbackPrinterAddresses = allowLoopback;

        return new NetworkTransport(
            options,
            new PrivateNetworkAddressPolicy(options),
            resolver ?? new FakeResolver(),
            connector ?? new TcpPrinterConnector(),
            _time);
    }

    private LoopbackPrinter Listen()
    {
        var printer = new LoopbackPrinter();
        _cleanup.Add(printer);

        return printer;
    }

    private static byte[] Pattern(int length)
    {
        var bytes = new byte[length];

        for (var i = 0; i < length; i++)
        {
            bytes[i] = (byte)(i % 251);
        }

        return bytes;
    }

    // Delivery against a real loopback listener

    [Theory]
    [InlineData(0)]
    [InlineData(1)]
    [InlineData(1500)]
    [InlineData(300_000)]
    public async Task The_listener_receives_exactly_the_bytes_that_were_sent(int length)
    {
        var printer = Listen();
        var received = printer.ReadAllAsync();
        var bytes = Pattern(length);

        await Transport().SendAsync(TestPrinters.Network(printer.Address), "job-1", bytes, CancellationToken.None);

        Assert.Equal(bytes, await received.WaitAsync(TimeSpan.FromSeconds(10)));
    }

    [Fact]
    public async Task A_closed_port_is_connect_refused_and_means_offline()
    {
        var closed = LoopbackPrinter.ClosedAddress();

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport().SendAsync(TestPrinters.Network(closed), "job-1", [1, 2, 3], CancellationToken.None));

        Assert.Equal("connect_refused", failure.Code);
        Assert.Equal(PrinterStatus.Offline, failure.HealthHint);
        Assert.StartsWith("connect_refused: ", failure.Text);
    }

    [Fact]
    public async Task A_connect_that_never_completes_is_connect_timeout_after_the_configured_time_and_means_offline()
    {
        var connector = new HangingConnector();
        var send = Transport(connector, options: new PrintAgentOptions { ConnectTimeoutSeconds = 5 })
            .SendAsync(TestPrinters.Network("192.168.1.50:9100"), "job-1", [1], CancellationToken.None);
        await connector.Called.Task.WaitAsync(TimeSpan.FromSeconds(5));

        _time.Advance(TimeSpan.FromSeconds(4.9));
        await Task.Delay(50);
        Assert.False(send.IsCompleted, "the connect must not time out before the configured time");

        _time.Advance(TimeSpan.FromSeconds(0.2));
        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() => send.WaitAsync(TimeSpan.FromSeconds(5)));

        Assert.Equal("connect_timeout", failure.Code);
        Assert.Equal(PrinterStatus.Offline, failure.HealthHint);
    }

    [Fact]
    public async Task A_connector_that_connects_at_once_is_not_a_timeout_the_control_for_the_test_above()
    {
        var connection = new MemoryConnection();
        var connector = new FixedConnector(connection);

        await Transport(connector).SendAsync(TestPrinters.Network("192.168.1.50:9100"), "job-1", [9, 8, 7], CancellationToken.None);

        Assert.Equal([9, 8, 7], connection.Written.ToArray());
        Assert.True(connection.ShutdownCalled);
        Assert.True(connection.Disposed);
    }

    // The write timeout needs a payload far larger than the socket buffers, or the write completes into the buffers
    // and the test passes whether or not the timeout works. The control sends the same payload to a reader.
    //
    // These tests run against the PRODUCTION connector, whose send buffer is 0 (see TcpPrinterConnector for the
    // Windows measurement: with a normal buffer one huge send completes at once against a stalled peer, and the
    // stalled-listener test below fails with "no exception was thrown"). The explicit-buffer test further down keeps
    // that failure mode visible.

    [Fact]
    public void The_production_connector_uses_a_send_buffer_of_zero_and_the_host_registers_that_one()
    {
        Assert.Equal(0, TcpPrinterConnector.ProductionSendBufferSize);
        Assert.Equal(0, new TcpPrinterConnector().SendBufferSize);

        using var agent = new AgentFactory(IPAddress.Loopback);
        var registered = Assert.IsType<TcpPrinterConnector>(
            agent.Services.GetRequiredService<IPrinterConnector>());
        Assert.Equal(0, registered.SendBufferSize);
    }

    [Fact]
    public async Task The_connector_really_applies_the_send_buffer_to_the_socket_it_opens()
    {
        var printer = Listen();
        var accepted = printer.AcceptAndStallAsync();

        await using var connection = await new TcpPrinterConnector().ConnectAsync(IPAddress.Loopback, printer.Port, CancellationToken.None);
        await accepted.WaitAsync(TimeSpan.FromSeconds(5));

        Assert.Equal(0, ((TcpPrinterConnector.Connection)connection).Socket.SendBufferSize);
    }

    [Fact]
    public async Task A_listener_that_accepts_and_never_reads_makes_a_large_write_time_out_as_write_timeout_meaning_error()
    {
        var printer = Listen();
        var stalled = printer.AcceptAndStallAsync();
        var signalling = new SignallingConnector(new TcpPrinterConnector());
        var payload = Pattern(32 * 1024 * 1024);
        var options = new PrintAgentOptions { WriteTimeoutSeconds = 10 };

        var send = Transport(signalling, options: options).SendAsync(TestPrinters.Network(printer.Address), "job-1", payload, CancellationToken.None);
        await signalling.Connected.Task.WaitAsync(TimeSpan.FromSeconds(10));
        await stalled.WaitAsync(TimeSpan.FromSeconds(10));

        // Advance the injected clock until the write timer exists and fires. Advancing earlier is harmless.
        await Eventually.True(() =>
        {
            _time.Advance(options.WriteTimeout);
            return send.IsCompleted;
        }, "the write to complete or fail");

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() => send);

        Assert.Equal("write_timeout", failure.Code);
        Assert.Equal(PrinterStatus.Error, failure.HealthHint);
    }

    [Fact]
    public async Task The_same_large_payload_to_a_listener_that_reads_succeeds_so_the_timeout_test_is_not_vacuous()
    {
        var printer = Listen();
        var received = printer.ReadAllAsync(receiveBufferSize: 4096);
        var payload = Pattern(32 * 1024 * 1024);

        await Transport(new TcpPrinterConnector())
            .SendAsync(TestPrinters.Network(printer.Address), "job-1", payload, CancellationToken.None)
            .WaitAsync(TimeSpan.FromSeconds(60));

        var bytes = await received.WaitAsync(TimeSpan.FromSeconds(30));
        Assert.Equal(payload.Length, bytes.Length);
        Assert.True(payload.AsSpan().SequenceEqual(bytes));
    }

    [Fact]
    public async Task A_printer_that_drops_the_connection_mid_write_is_io_error_meaning_error()
    {
        var printer = Listen();
        var reset = printer.AcceptThenResetAsync();
        var payload = Pattern(32 * 1024 * 1024);

        var send = Transport(new TcpPrinterConnector())
            .SendAsync(TestPrinters.Network(printer.Address), "job-1", payload, CancellationToken.None);
        await reset.WaitAsync(TimeSpan.FromSeconds(10));

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() => send.WaitAsync(TimeSpan.FromSeconds(30)));

        Assert.Equal("io_error", failure.Code);
        Assert.Equal(PrinterStatus.Error, failure.HealthHint);
    }

    [Fact]
    public async Task Cancelling_the_delivery_is_a_cancellation_not_a_timeout_or_a_failure()
    {
        var connector = new HangingConnector();
        using var cancel = new CancellationTokenSource();
        var send = Transport(connector).SendAsync(TestPrinters.Network("192.168.1.50"), "job-1", [1], cancel.Token);
        await connector.Called.Task.WaitAsync(TimeSpan.FromSeconds(5));

        await cancel.CancelAsync();

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => send.WaitAsync(TimeSpan.FromSeconds(5)));
    }

    // The address policy at connect time (D-11)

    [Fact]
    public async Task A_name_that_resolves_to_a_public_address_is_refused_before_any_connection_is_made()
    {
        var connector = new RecordingConnector();
        var resolver = new FakeResolver { ["printer.shop.lan"] = [IPAddress.Parse("8.8.8.8")] };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(connector, resolver, allowLoopback: false).SendAsync(TestPrinters.Network("printer.shop.lan:9100"), "job-1", [1], CancellationToken.None));

        Assert.Equal("address_not_allowed", failure.Code);
        Assert.Empty(connector.Connections);
    }

    [Fact]
    public async Task One_bad_answer_among_good_ones_refuses_the_whole_name()
    {
        var connector = new RecordingConnector();
        var resolver = new FakeResolver { ["printer.shop.lan"] = [IPAddress.Parse("192.168.1.9"), IPAddress.Parse("8.8.8.8")] };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(connector, resolver).SendAsync(TestPrinters.Network("printer.shop.lan"), "job-1", [1], CancellationToken.None));

        Assert.Equal("address_not_allowed", failure.Code);
        Assert.Empty(connector.Connections);
    }

    [Fact]
    public async Task A_name_that_resolves_to_a_private_address_is_connected_by_that_address_after_a_single_lookup()
    {
        var connector = new RecordingConnector();
        var resolver = new FakeResolver { ["kitchen.shop.lan"] = [IPAddress.Parse("192.168.1.77")] };

        await Transport(connector, resolver).SendAsync(TestPrinters.Network("Kitchen.Shop.LAN:9200"), "job-1", [5], CancellationToken.None);

        var connection = Assert.Single(connector.Connections);
        Assert.Equal(IPAddress.Parse("192.168.1.77"), connection.Address);
        Assert.Equal(9200, connection.Port);
        Assert.Equal(1, resolver.Lookups);   // connect to what was vetted; do not look the name up a second time
        Assert.Equal([5], connector.Streams.Single().Written.ToArray());
    }

    [Fact]
    public async Task An_ipv4_mapped_ipv6_answer_is_judged_by_the_ipv4_address_it_wraps()
    {
        var connector = new RecordingConnector();
        var resolver = new FakeResolver
        {
            ["bad.shop.lan"] = [IPAddress.Parse("::ffff:8.8.8.8")],
            ["good.shop.lan"] = [IPAddress.Parse("::ffff:192.168.1.9")],
        };

        var refused = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(connector, resolver).SendAsync(TestPrinters.Network("bad.shop.lan"), "j", [1], CancellationToken.None));
        await Transport(connector, resolver).SendAsync(TestPrinters.Network("good.shop.lan"), "j", [1], CancellationToken.None);

        Assert.Equal("address_not_allowed", refused.Code);
        Assert.Equal(IPAddress.Parse("192.168.1.9"), Assert.Single(connector.Connections).Address);
    }

    [Fact]
    public async Task A_stored_public_literal_is_refused_at_connect_time_too()
    {
        // The registration check can be bypassed by a database edit or an old row; the transport checks again.
        var connector = new RecordingConnector();

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(connector, allowLoopback: false).SendAsync(TestPrinters.Network("8.8.8.8:9100"), "job-1", [1], CancellationToken.None));

        Assert.Equal("address_not_allowed", failure.Code);
        Assert.Empty(connector.Connections);
    }

    [Fact]
    public async Task Loopback_is_refused_at_connect_time_unless_the_flag_is_set()
    {
        var printer = Listen();

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(allowLoopback: false).SendAsync(TestPrinters.Network(printer.Address), "job-1", [1], CancellationToken.None));

        Assert.Equal("address_not_allowed", failure.Code);
        Assert.Equal(0, printer.Accepted);
    }

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public async Task A_name_that_does_not_resolve_is_io_error_meaning_offline(bool throws)
    {
        var resolver = new FakeResolver { Throw = throws ? new SocketException((int)SocketError.HostNotFound) : null };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(resolver: resolver).SendAsync(TestPrinters.Network("missing.shop.lan"), "job-1", [1], CancellationToken.None));

        Assert.Equal("io_error", failure.Code);
        Assert.Equal(PrinterStatus.Offline, failure.HealthHint);
    }

    [Fact]
    public async Task A_stored_address_that_is_not_valid_fails_without_connecting()
    {
        var connector = new RecordingConnector();

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(connector).SendAsync(TestPrinters.Network("not a host"), "job-1", [1], CancellationToken.None));

        Assert.Equal("io_error", failure.Code);
        Assert.Empty(connector.Connections);
    }

    // Probe

    [Fact]
    public async Task Probing_a_listening_printer_is_online_and_sends_it_nothing()
    {
        var printer = Listen();
        var received = printer.ReadAllAsync();

        var result = await Transport().ProbeAsync(TestPrinters.Network(printer.Address), CancellationToken.None);

        Assert.Equal(PrinterStatus.Online, result.Status);
        Assert.Null(result.Error);
        Assert.Empty(await received.WaitAsync(TimeSpan.FromSeconds(10)));
    }

    [Fact]
    public async Task Probing_a_closed_port_is_offline_with_the_connect_refused_text()
    {
        var result = await Transport().ProbeAsync(TestPrinters.Network(LoopbackPrinter.ClosedAddress()), CancellationToken.None);

        Assert.Equal(PrinterStatus.Offline, result.Status);
        Assert.StartsWith("connect_refused: ", result.Error);
    }

    [Fact]
    public async Task Probing_a_connect_that_times_out_is_offline_with_the_connect_timeout_text()
    {
        var connector = new HangingConnector();
        var probe = Transport(connector).ProbeAsync(TestPrinters.Network("192.168.1.50"), CancellationToken.None);
        await connector.Called.Task.WaitAsync(TimeSpan.FromSeconds(5));

        _time.Advance(TimeSpan.FromSeconds(6));
        var result = await probe.WaitAsync(TimeSpan.FromSeconds(5));

        Assert.Equal(PrinterStatus.Offline, result.Status);
        Assert.StartsWith("connect_timeout: ", result.Error);
    }

    [Fact]
    public async Task Probing_a_public_address_reports_the_refusal_not_a_connection()
    {
        var connector = new RecordingConnector();

        var result = await Transport(connector, allowLoopback: false).ProbeAsync(TestPrinters.Network("8.8.8.8"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Error, result.Status);
        Assert.StartsWith("address_not_allowed: ", result.Error);
        Assert.Empty(connector.Connections);
    }

    // Test doubles

    private sealed class FakeResolver : IHostResolver
    {
        private readonly Dictionary<string, IPAddress[]> _answers = new(StringComparer.OrdinalIgnoreCase);

        public int Lookups { get; private set; }

        public Exception? Throw { get; init; }

        public IPAddress[] this[string host]
        {
            set => _answers[host] = value;
        }

        public Task<IPAddress[]> ResolveAsync(string host, CancellationToken ct)
        {
            Lookups++;

            if (Throw is not null)
            {
                throw Throw;
            }

            return Task.FromResult(_answers.TryGetValue(host, out var answer) ? answer : []);
        }
    }

    private sealed class MemoryConnection : IPrinterConnection
    {
        public MemoryStream Written { get; } = new();

        public bool ShutdownCalled { get; private set; }

        public bool Disposed { get; private set; }

        public Stream Stream => new NonClosingStream(Written);

        public void ShutdownSend() => ShutdownCalled = true;

        public ValueTask DisposeAsync()
        {
            Disposed = true;

            return ValueTask.CompletedTask;
        }
    }

    private sealed class NonClosingStream(MemoryStream inner) : Stream
    {
        public override bool CanRead => false;
        public override bool CanSeek => false;
        public override bool CanWrite => true;
        public override long Length => inner.Length;
        public override long Position { get => inner.Position; set => throw new NotSupportedException(); }
        public override void Flush() => inner.Flush();
        public override int Read(byte[] buffer, int offset, int count) => throw new NotSupportedException();
        public override long Seek(long offset, SeekOrigin origin) => throw new NotSupportedException();
        public override void SetLength(long value) => throw new NotSupportedException();
        public override void Write(byte[] buffer, int offset, int count) => inner.Write(buffer, offset, count);
        public override ValueTask WriteAsync(ReadOnlyMemory<byte> buffer, CancellationToken cancellationToken = default) =>
            inner.WriteAsync(buffer, cancellationToken);
    }

    private sealed class FixedConnector(IPrinterConnection connection) : IPrinterConnector
    {
        public Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct) =>
            Task.FromResult(connection);
    }

    private sealed class RecordingConnector : IPrinterConnector
    {
        public List<(IPAddress Address, int Port)> Connections { get; } = [];

        public List<MemoryConnection> Streams { get; } = [];

        public Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct)
        {
            Connections.Add((address, port));
            var connection = new MemoryConnection();
            Streams.Add(connection);

            return Task.FromResult<IPrinterConnection>(connection);
        }
    }

    private sealed class HangingConnector : IPrinterConnector
    {
        public TaskCompletionSource Called { get; } = new(TaskCreationOptions.RunContinuationsAsynchronously);

        public async Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct)
        {
            Called.TrySetResult();
            await Task.Delay(Timeout.Infinite, ct);

            throw new InvalidOperationException("unreachable");
        }
    }

    private sealed class SignallingConnector(IPrinterConnector inner) : IPrinterConnector
    {
        public TaskCompletionSource Connected { get; } = new(TaskCreationOptions.RunContinuationsAsynchronously);

        public async Task<IPrinterConnection> ConnectAsync(IPAddress address, int port, CancellationToken ct)
        {
            var connection = await inner.ConnectAsync(address, port, ct);
            Connected.TrySetResult();

            return connection;
        }
    }
}

/// <summary>A TcpListener on loopback port 0 playing a printer.</summary>
internal sealed class LoopbackPrinter : IDisposable
{
    private readonly TcpListener _listener = new(IPAddress.Loopback, 0);
    private readonly List<TcpClient> _clients = [];
    private int _accepted;

    public LoopbackPrinter()
    {
        _listener.Start();
    }

    public int Port => ((IPEndPoint)_listener.LocalEndpoint).Port;

    public string Address => $"127.0.0.1:{Port}";

    public int Accepted => Volatile.Read(ref _accepted);

    /// <summary>An address on which nothing is listening, found by binding a port and releasing it.</summary>
    public static string ClosedAddress()
    {
        var probe = new TcpListener(IPAddress.Loopback, 0);
        probe.Start();
        var port = ((IPEndPoint)probe.LocalEndpoint).Port;
        probe.Stop();

        return $"127.0.0.1:{port}";
    }

    /// <summary>Accepts one connection and reads until the sender closes it.</summary>
    public async Task<byte[]> ReadAllAsync(int? receiveBufferSize = null)
    {
        var client = await _listener.AcceptTcpClientAsync();
        Interlocked.Increment(ref _accepted);
        lock (_clients)
        {
            _clients.Add(client);
        }

        if (receiveBufferSize is { } size)
        {
            client.ReceiveBufferSize = size;
        }

        using var buffer = new MemoryStream();
        await client.GetStream().CopyToAsync(buffer);

        return buffer.ToArray();
    }

    /// <summary>Accepts one connection and then never reads from it. Completes when the connection is accepted.</summary>
    public async Task AcceptAndStallAsync()
    {
        var client = await _listener.AcceptTcpClientAsync();
        client.ReceiveBufferSize = 4096;
        Interlocked.Increment(ref _accepted);
        lock (_clients)
        {
            _clients.Add(client);
        }
    }

    /// <summary>Accepts one connection and then aborts it with a reset. Completes once it has.</summary>
    public async Task AcceptThenResetAsync()
    {
        var client = await _listener.AcceptTcpClientAsync();
        Interlocked.Increment(ref _accepted);
        await Task.Delay(100);
        client.Client.LingerState = new LingerOption(true, 0);
        client.Close();
    }

    public void Dispose()
    {
        lock (_clients)
        {
            foreach (var client in _clients)
            {
                client.Dispose();
            }
        }

        _listener.Stop();
    }
}
