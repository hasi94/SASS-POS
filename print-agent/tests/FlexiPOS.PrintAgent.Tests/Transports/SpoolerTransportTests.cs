using System.ComponentModel;
using System.Net;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Transports;

public class SpoolerTransportTests
{
    private readonly FakeTimeProvider _time = new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));

    private SpoolerTransport Transport(ISpooler spooler, PrintAgentOptions? options = null) =>
        new(spooler, options ?? new PrintAgentOptions(), _time);

    // Delivery (AC-40)

    [Theory]
    [InlineData("usb")]
    [InlineData("os_driver")]
    public async Task The_bytes_go_to_the_named_windows_printer_as_a_raw_document_named_after_the_job(string connection)
    {
        var spooler = new FakeSpooler().Install("EPSON TM-T82III Receipt");
        byte[] bytes = [0x1B, 0x40, 0x48, 0x69, 0x0A];

        await Transport(spooler).SendAsync(
            TestPrinters.Spooler("EPSON TM-T82III Receipt", connection), "01JB8Z7Q4M2R5T9V0W1X2Y3Z4A", bytes, CancellationToken.None);

        var write = Assert.Single(spooler.Writes);
        Assert.Equal("EPSON TM-T82III Receipt", write.PrinterName);
        Assert.Equal("01JB8Z7Q4M2R5T9V0W1X2Y3Z4A", write.DocumentName);
        Assert.Equal(bytes, write.Data);
    }

    [Fact]
    public async Task A_host_without_a_spooler_fails_delivery_as_spooler_unavailable_before_calling_it()
    {
        var spooler = new FakeSpooler { IsAvailable = false };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(spooler).SendAsync(TestPrinters.Spooler("X"), "job-1", [1], CancellationToken.None));

        Assert.Equal("spooler_unavailable", failure.Code);
        Assert.Equal(PrinterStatus.Unknown, failure.HealthHint);
        Assert.Empty(spooler.Writes);
    }

    [Fact]
    public async Task A_win32_error_from_the_spooler_is_spooler_error_with_its_message()
    {
        var spooler = new FakeSpooler { WriteFailure = new Win32Exception(1801, "The printer name is invalid") };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(spooler).SendAsync(TestPrinters.Spooler("Gone"), "job-1", [1], CancellationToken.None));

        Assert.Equal("spooler_error", failure.Code);
        Assert.Contains("The printer name is invalid", failure.Message);
        Assert.StartsWith("spooler_error: ", failure.Text);
    }

    [Fact]
    public async Task Any_other_exception_from_the_spooler_is_also_spooler_error()
    {
        var spooler = new FakeSpooler { WriteFailure = new InvalidOperationException("boom") };

        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() =>
            Transport(spooler).SendAsync(TestPrinters.Spooler("X"), "job-1", [1], CancellationToken.None));

        Assert.Equal("spooler_error", failure.Code);
    }

    [Fact]
    public async Task A_spooler_call_that_does_not_return_is_write_timeout_meaning_error_and_nothing_waits_for_it()
    {
        using var release = new ManualResetEventSlim();
        var entered = new TaskCompletionSource(TaskCreationOptions.RunContinuationsAsynchronously);
        var spooler = new FakeSpooler
        {
            OnWrite = _ =>
            {
                entered.TrySetResult();
                release.Wait(TimeSpan.FromSeconds(30));
            },
        };
        var options = new PrintAgentOptions { WriteTimeoutSeconds = 10 };
        var send = Transport(spooler, options).SendAsync(TestPrinters.Spooler("Stuck"), "job-1", [1], CancellationToken.None);
        await entered.Task.WaitAsync(TimeSpan.FromSeconds(5));

        _time.Advance(options.WriteTimeout);
        var failure = await Assert.ThrowsAsync<DeliveryFailure>(() => send.WaitAsync(TimeSpan.FromSeconds(5)));
        release.Set();

        Assert.Equal("write_timeout", failure.Code);
        Assert.Equal(PrinterStatus.Error, failure.HealthHint);
    }

    [Fact]
    public async Task Cancelling_the_delivery_is_a_cancellation()
    {
        using var release = new ManualResetEventSlim();
        var entered = new TaskCompletionSource(TaskCreationOptions.RunContinuationsAsynchronously);
        var spooler = new FakeSpooler { OnWrite = _ => { entered.TrySetResult(); release.Wait(TimeSpan.FromSeconds(30)); } };
        using var cancel = new CancellationTokenSource();
        var send = Transport(spooler).SendAsync(TestPrinters.Spooler("Stuck"), "job-1", [1], cancel.Token);
        await entered.Task.WaitAsync(TimeSpan.FromSeconds(5));

        await cancel.CancelAsync();

        await Assert.ThrowsAnyAsync<OperationCanceledException>(() => send.WaitAsync(TimeSpan.FromSeconds(5)));
        release.Set();
    }

    // Probe (AC-19)

    [Theory]
    [InlineData(PrinterStatus.Online)]
    [InlineData(PrinterStatus.Unknown)]
    public async Task Ready_and_unmapped_states_are_reported_as_they_are_without_error_text(string status)
    {
        var spooler = new FakeSpooler().Install("P");
        spooler.States["P"] = new SpoolerPrinterState(status);

        var result = await Transport(spooler).ProbeAsync(TestPrinters.Spooler("P"), CancellationToken.None);

        Assert.Equal(status, result.Status);
        Assert.Null(result.Error);
    }

    [Fact]
    public async Task Work_offline_is_offline()
    {
        var spooler = new FakeSpooler().Install("P");
        spooler.States["P"] = new SpoolerPrinterState(PrinterStatus.Offline);

        var result = await Transport(spooler).ProbeAsync(TestPrinters.Spooler("P"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Offline, result.Status);
        Assert.StartsWith("spooler_error: ", result.Error);
    }

    [Theory]
    [InlineData("paper out")]
    [InlineData("door open")]
    public async Task A_fault_is_error_and_says_which(string detail)
    {
        var spooler = new FakeSpooler().Install("P");
        spooler.States["P"] = new SpoolerPrinterState(PrinterStatus.Error, detail);

        var result = await Transport(spooler).ProbeAsync(TestPrinters.Spooler("P"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Error, result.Status);
        Assert.Equal($"spooler_error: {detail}", result.Error);
    }

    [Fact]
    public async Task A_name_that_is_not_installed_is_offline()
    {
        var spooler = new FakeSpooler().Install("Another");

        var result = await Transport(spooler).ProbeAsync(TestPrinters.Spooler("Not installed"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Offline, result.Status);
        Assert.Contains("Not installed", result.Error);
    }

    [Fact]
    public async Task A_host_without_a_spooler_probes_as_unknown()
    {
        var result = await Transport(new FakeSpooler { IsAvailable = false })
            .ProbeAsync(TestPrinters.Spooler("P"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Unknown, result.Status);
        Assert.Null(result.Error);
    }

    [Fact]
    public async Task A_spooler_that_cannot_be_asked_leaves_the_state_unknown()
    {
        var spooler = new ThrowingStateSpooler();

        var result = await Transport(spooler).ProbeAsync(TestPrinters.Spooler("P"), CancellationToken.None);

        Assert.Equal(PrinterStatus.Unknown, result.Status);
        Assert.StartsWith("spooler_error: ", result.Error);
    }

    // Choosing a transport

    [Theory]
    [InlineData("usb", true)]
    [InlineData("os_driver", true)]
    [InlineData("network", false)]
    public void The_transport_follows_the_connection(string connection, bool spooler)
    {
        var options = new PrintAgentOptions();
        var network = new NetworkTransport(options, new PrivateNetworkAddressPolicy(options), new SystemHostResolver(), new TcpPrinterConnector(), _time);
        var spoolerTransport = new SpoolerTransport(new FakeSpooler(), options, _time);
        var factory = new PrinterTransportFactory(network, spoolerTransport);
        var printer = TestPrinters.Spooler("P", connection);

        Assert.Same(spooler ? spoolerTransport : network, factory.For(printer));
    }

    [Fact]
    public async Task The_host_can_build_the_transport_factory_from_its_registrations()
    {
        await using var agent = new AgentFactory(IPAddress.Loopback);

        // The host's own IPrinterTransportFactory is the test fake; build the real one from the real registrations.
        var factory = new PrinterTransportFactory(
            agent.Services.GetRequiredService<NetworkTransport>(),
            agent.Services.GetRequiredService<SpoolerTransport>());

        Assert.IsType<NetworkTransport>(factory.For(TestPrinters.Network("192.168.1.5")));
        Assert.IsType<SpoolerTransport>(factory.For(TestPrinters.Spooler("P", "usb")));
        Assert.Same(agent.Transports, agent.Services.GetRequiredService<IPrinterTransportFactory>());
    }

    private sealed class ThrowingStateSpooler : ISpooler
    {
        public bool IsAvailable => true;

        public IReadOnlyList<SpoolerPrinter> Enumerate() => [];

        public SpoolerPrinterState? GetState(string printerName) => throw new Win32Exception(5, "Access is denied");

        public void WriteRaw(string printerName, string documentName, byte[] data) => throw new NotSupportedException();
    }
}
