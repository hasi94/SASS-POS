using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Printers;

/// <summary>AC-19: printer health, from probes and from delivery outcomes.</summary>
public class PrinterHealthTests
{
    private static FakeTimeProvider Clock() => new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));

    private static async Task<JsonElement> Get(HttpClient client, string path)
    {
        var response = await client.GetAsync(path);
        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        using var document = JsonDocument.Parse(await response.Content.ReadAsStringAsync());

        return document.RootElement.Clone();
    }

    private static string Status(JsonElement printer) => printer.GetProperty("status").GetString()!;

    // unknown, then probed

    [Fact]
    public async Task A_printer_nobody_has_probed_is_unknown_with_no_last_seen_and_no_error()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");

        var printer = await Get(client, "/v1/printers/p1");

        Assert.Equal("unknown", Status(printer));
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_seen_at").ValueKind);
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_error").ValueKind);
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));
    }

    [Fact]
    public async Task Registering_a_printer_triggers_a_probe_in_the_background_but_the_response_is_the_stored_record()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.PutAsJsonAsync("/v1/printers/p1", new { name = "F", type = "receipt", connection = "network", address = "192.168.1.50" });
        var body = await response.Content.ReadFromJsonAsync<JsonElement>();

        Assert.Equal("unknown", body.GetProperty("status").GetString());
        await Eventually.True(() => factory.Transports.ProbesFor("p1") >= 1, "the registration probe");
        await Eventually.True(async () => Status(await Get(client, "/v1/printers/p1")) == "online", "the probe result to be stored");
        Assert.Equal("2026-10-22T08:00:00.000Z", (await Get(client, "/v1/printers/p1")).GetProperty("last_seen_at").GetString());
    }

    [Fact]
    public async Task Updating_a_printer_also_triggers_a_fresh_probe()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var body = new { name = "F", type = "receipt", connection = "network", address = "192.168.1.50" };
        await client.PutAsJsonAsync("/v1/printers/p1", body);
        await Eventually.True(() => factory.Transports.ProbesFor("p1") >= 1, "the first probe");
        var before = factory.Transports.ProbesFor("p1");

        await client.PutAsJsonAsync("/v1/printers/p1", new { body.name, body.type, body.connection, address = "192.168.1.60" });

        await Eventually.True(() => factory.Transports.ProbesFor("p1") > before, "a probe after the update");
    }

    // network results

    [Fact]
    public async Task A_probe_that_connects_is_online_sets_last_seen_and_clears_an_old_error()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", status: "offline");
        TestDb.Execute(factory, "UPDATE printers SET last_error = 'connect_refused: x' WHERE id = 'p1';");

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal("online", Status(printer));
        Assert.Equal("2026-10-22T08:00:00.000Z", printer.GetProperty("last_seen_at").GetString());
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_error").ValueKind);
    }

    [Fact]
    public async Task A_refused_or_timed_out_connect_is_offline_and_keeps_the_last_time_it_was_seen()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");
        await Get(client, "/v1/printers/p1?refresh=true");   // online at 08:00
        // Set before the clock moves: the 30-second interval probe also runs when it does.
        factory.Transports.ProbeSays("p1", new ProbeResult(PrinterStatus.Offline, "connect_refused: 192.168.1.50:9100 refused the connection."));
        clock.Advance(TimeSpan.FromMinutes(5));

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal("offline", Status(printer));
        Assert.StartsWith("connect_refused: ", printer.GetProperty("last_error").GetString());
        Assert.Equal("2026-10-22T08:00:00.000Z", printer.GetProperty("last_seen_at").GetString());
    }

    [Fact]
    public async Task A_device_fault_is_error_with_the_error_text_stored()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");
        factory.Transports.ProbeSays("p1", new ProbeResult(PrinterStatus.Error, "write_timeout: stopped taking data"));

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal("error", Status(printer));
        Assert.Equal("write_timeout: stopped taking data", printer.GetProperty("last_error").GetString());
    }

    // refresh

    [Fact]
    public async Task Refresh_true_probes_and_a_plain_get_does_not()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");

        await Get(client, "/v1/printers/p1");
        await Get(client, "/v1/printers/p1?refresh=false");
        await Get(client, "/v1/printers");
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));

        await Get(client, "/v1/printers/p1?refresh=true");
        Assert.Equal(1, factory.Transports.ProbesFor("p1"));
    }

    [Theory]
    [InlineData("yes")]
    [InlineData("1")]
    [InlineData("TRUE")]
    [InlineData("")]
    public async Task A_refresh_value_other_than_true_or_false_is_422_at_refresh(string value)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");

        var response = await client.GetAsync($"/v1/printers/p1?refresh={value}");

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.Contains(("refresh", "invalid"), await ApiAssert.DetailsAsync(response));
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));
    }

    [Fact]
    public async Task Refresh_of_an_unknown_printer_is_404_and_probes_nothing()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.GetAsync("/v1/printers/ghost?refresh=true");

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
        Assert.Equal(0, factory.Transports.ProbesFor("ghost"));
    }

    [Fact]
    public async Task A_printer_that_is_mid_delivery_is_not_probed_because_its_gate_is_held()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", status: "online");
        factory.Transports.ProbeSays("p1", new ProbeResult(PrinterStatus.Offline, "connect_refused: x"));
        var gate = factory.Services.GetRequiredService<PrinterGate>().For("p1");

        await gate.WaitAsync();
        try
        {
            var skipped = await Get(client, "/v1/printers/p1?refresh=true");
            Assert.Equal("online", Status(skipped));   // the stored state, unchanged
            Assert.Equal(0, factory.Transports.ProbesFor("p1"));
        }
        finally
        {
            gate.Release();
        }

        var probed = await Get(client, "/v1/printers/p1?refresh=true");
        Assert.Equal("offline", Status(probed));
        Assert.Equal(1, factory.Transports.ProbesFor("p1"));
    }

    [Fact]
    public async Task One_printers_gate_does_not_stop_another_printer_being_probed()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "busy");
        TestDb.SeedPrinter(factory, "idle");
        var gate = factory.Services.GetRequiredService<PrinterGate>().For("busy");

        await gate.WaitAsync();
        try
        {
            await Get(client, "/v1/printers/idle?refresh=true");
        }
        finally
        {
            gate.Release();
        }

        Assert.Equal(1, factory.Transports.ProbesFor("idle"));
    }

    // background probing

    [Fact]
    public async Task Every_printer_is_probed_when_the_agent_starts()
    {
        using var directory = new TempDirectory(create: false);

        await using (var first = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            _ = first.Services;
            TestDb.SeedPrinter(first, "p1");
            TestDb.SeedPrinter(first, "p2");
        }

        await using var second = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath);
        await second.Services.GetRequiredService<ProbeService>().Ready.WaitAsync(TimeSpan.FromSeconds(10));

        Assert.Equal(1, second.Transports.ProbesFor("p1"));
        Assert.Equal(1, second.Transports.ProbesFor("p2"));
        Assert.Equal("online", Status(await Get((await Paired.PairAsync(second)).Client, "/v1/printers/p1")));
    }

    [Fact]
    public async Task Probes_repeat_every_thirty_seconds_on_the_injected_clock_and_not_before()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        _ = factory.Services;
        await factory.Services.GetRequiredService<ProbeService>().Ready.WaitAsync(TimeSpan.FromSeconds(10));
        TestDb.SeedPrinter(factory, "p1");

        clock.Advance(TimeSpan.FromSeconds(29));
        await Task.Delay(50);   // a negative check needs some real time to be worth anything
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));

        clock.Advance(TimeSpan.FromSeconds(1));
        await Eventually.True(() => factory.Transports.ProbesFor("p1") == 1, "the first interval probe");

        clock.Advance(TimeSpan.FromSeconds(30));
        await Eventually.True(() => factory.Transports.ProbesFor("p1") == 2, "the second interval probe");
    }

    [Fact]
    public async Task The_probe_interval_is_a_setting()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback)
            .UseTimeProvider(clock)
            .With("PrintAgent:ProbeIntervalSeconds", "5");
        await factory.Services.GetRequiredService<ProbeService>().Ready.WaitAsync(TimeSpan.FromSeconds(10));
        TestDb.SeedPrinter(factory, "p1");

        clock.Advance(TimeSpan.FromSeconds(5));

        await Eventually.True(() => factory.Transports.ProbesFor("p1") == 1, "a probe after 5 seconds");
    }

    // spooler printers (AC-19 table through the real SpoolerTransport and a fake spooler)

    private static AgentFactory WithRealSpoolerTransport() =>
        new AgentFactory(IPAddress.Loopback).Configure(services =>
            services.AddSingleton<IPrinterTransportFactory>(provider => new PrinterTransportFactory(
                provider.GetRequiredService<NetworkTransport>(),
                provider.GetRequiredService<SpoolerTransport>())));

    [Theory]
    [InlineData(PrinterStatus.Online, null, PrinterStatus.Online, null)]
    [InlineData(PrinterStatus.Offline, null, PrinterStatus.Offline, "spooler_error")]
    [InlineData(PrinterStatus.Error, "paper out", PrinterStatus.Error, "paper out")]
    [InlineData(PrinterStatus.Error, "door open", PrinterStatus.Error, "door open")]
    [InlineData(PrinterStatus.Unknown, null, PrinterStatus.Unknown, null)]
    public async Task A_spooler_printer_takes_the_status_the_spooler_reports(string spoolerStatus, string? detail, string expected, string? errorContains)
    {
        await using var factory = WithRealSpoolerTransport();
        factory.Spooler.Install("EPSON");
        factory.Spooler.States["EPSON"] = new SpoolerPrinterState(spoolerStatus, detail);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", connection: "os_driver", address: "EPSON");

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal(expected, Status(printer));

        if (errorContains is null)
        {
            Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_error").ValueKind);
        }
        else
        {
            Assert.Contains(errorContains, printer.GetProperty("last_error").GetString());
        }
    }

    [Fact]
    public async Task A_spooler_printer_whose_name_is_not_installed_is_offline()
    {
        await using var factory = WithRealSpoolerTransport();
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", connection: "usb", address: "Not installed");

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal("offline", Status(printer));
    }

    [Fact]
    public async Task A_host_without_a_spooler_leaves_a_spooler_printer_unknown()
    {
        await using var factory = WithRealSpoolerTransport();
        factory.Spooler.IsAvailable = false;
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", connection: "usb", address: "Anything");

        var printer = await Get(client, "/v1/printers/p1?refresh=true");

        Assert.Equal("unknown", Status(printer));
    }

    // delivery outcomes (used by the lanes)

    [Fact]
    public async Task A_successful_network_delivery_makes_the_printer_online_without_opening_a_second_connection()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        TestDb.SeedPrinter(factory, "p1", status: "offline");
        var health = factory.Services.GetRequiredService<PrinterHealthService>();
        var printer = factory.Services.GetRequiredService<PrinterStore>().Get("p1")!;

        await health.ApplyDeliveryOutcomeAsync(printer, null, CancellationToken.None);

        Assert.Equal("online", factory.Services.GetRequiredService<PrinterStore>().Get("p1")!.Status);
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));
    }

    [Theory]
    [InlineData("connect_refused", PrinterStatus.Offline)]
    [InlineData("connect_timeout", PrinterStatus.Offline)]
    [InlineData("write_timeout", PrinterStatus.Error)]
    public async Task A_failed_network_delivery_sets_the_status_its_failure_implies_and_stores_the_text(string code, string hint)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        TestDb.SeedPrinter(factory, "p1", status: "online");
        var store = factory.Services.GetRequiredService<PrinterStore>();

        await factory.Services.GetRequiredService<PrinterHealthService>()
            .ApplyDeliveryOutcomeAsync(store.Get("p1")!, new DeliveryFailure(code, "detail", hint), CancellationToken.None);

        var after = store.Get("p1")!;
        Assert.Equal(hint, after.Status);
        Assert.Equal($"{code}: detail", after.LastError);
        Assert.Equal(0, factory.Transports.ProbesFor("p1"));
    }

    [Fact]
    public async Task A_spooler_delivery_outcome_is_followed_by_asking_the_spooler_and_a_refusal_stays_as_the_last_error()
    {
        await using var factory = WithRealSpoolerTransport();
        factory.Spooler.Install("EPSON");
        _ = factory.Services;
        TestDb.SeedPrinter(factory, "p1", connection: "os_driver", address: "EPSON");
        var store = factory.Services.GetRequiredService<PrinterStore>();

        await factory.Services.GetRequiredService<PrinterHealthService>().ApplyDeliveryOutcomeAsync(
            store.Get("p1")!, new DeliveryFailure("spooler_error", "refused", PrinterStatus.Unknown), CancellationToken.None);

        var after = store.Get("p1")!;
        Assert.Equal("online", after.Status);   // the spooler itself looks healthy
        Assert.Equal("spooler_error: refused", after.LastError);
    }

    [Fact]
    public async Task Health_of_a_deleted_printer_is_ignored()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        var store = factory.Services.GetRequiredService<PrinterStore>();

        store.UpdateHealth("ghost", PrinterStatus.Online, null);

        Assert.Null(store.Get("ghost"));
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
    }
}
