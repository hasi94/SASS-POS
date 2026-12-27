using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using System.Text.Json.Nodes;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Printers;

public class PrinterEndpointsTests
{
    private static FakeTimeProvider Clock() => new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));

    private static JsonObject Network(string address = "192.168.1.50", string name = "Front counter") => new()
    {
        ["name"] = name,
        ["type"] = "receipt",
        ["connection"] = "network",
        ["address"] = address,
    };

    private static async Task<JsonElement> Json(HttpResponseMessage response)
    {
        var text = await response.Content.ReadAsStringAsync();
        using var document = JsonDocument.Parse(text);

        return document.RootElement.Clone();
    }

    // AC-14

    [Fact]
    public async Task Registering_a_network_printer_is_201_with_a_location_and_the_defaults_filled_in()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.PutAsJsonAsync("/v1/printers/01JB8X1C2D3E4F5G6H7J8K9M0N", Network("192.168.1.50"));
        var printer = await Json(response);

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal("/v1/printers/01JB8X1C2D3E4F5G6H7J8K9M0N", response.Headers.Location?.OriginalString);
        Assert.Equal("01JB8X1C2D3E4F5G6H7J8K9M0N", printer.GetProperty("id").GetString());
        Assert.Equal("Front counter", printer.GetProperty("name").GetString());
        Assert.Equal("receipt", printer.GetProperty("type").GetString());
        Assert.Equal("network", printer.GetProperty("connection").GetString());
        Assert.Equal("192.168.1.50:9100", printer.GetProperty("address").GetString());
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("model").ValueKind);
        Assert.Equal("escpos", printer.GetProperty("language").GetString());
        Assert.Equal(80, printer.GetProperty("paper_width_mm").GetInt32());
        Assert.Equal(42, printer.GetProperty("chars_per_line").GetInt32());
        Assert.Equal("unknown", printer.GetProperty("status").GetString());
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_seen_at").ValueKind);
        Assert.Equal(JsonValueKind.Null, printer.GetProperty("last_error").ValueKind);
        Assert.Equal("2026-10-22T08:00:00.000Z", printer.GetProperty("created_at").GetString());
        Assert.Equal("2026-10-22T08:00:00.000Z", printer.GetProperty("updated_at").GetString());
        Assert.Equal(14, printer.EnumerateObject().Count());
    }

    [Theory]
    [InlineData(58, 32)]
    [InlineData(80, 42)]
    public async Task The_characters_per_line_default_follows_the_paper_width(int width, int expected)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var body = Network();
        body["paper_width_mm"] = width;

        var printer = await Json(await client.PutAsJsonAsync("/v1/printers/p1", body));

        Assert.Equal(width, printer.GetProperty("paper_width_mm").GetInt32());
        Assert.Equal(expected, printer.GetProperty("chars_per_line").GetInt32());
    }

    [Fact]
    public async Task An_explicit_characters_per_line_wins_over_the_default()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var body = Network();
        body["paper_width_mm"] = 58;
        body["chars_per_line"] = 48;
        body["model"] = "TM-T20";

        var printer = await Json(await client.PutAsJsonAsync("/v1/printers/p1", body));

        Assert.Equal(48, printer.GetProperty("chars_per_line").GetInt32());
        Assert.Equal("TM-T20", printer.GetProperty("model").GetString());
    }

    [Theory]
    [InlineData("192.168.1.50", "192.168.1.50:9100")]
    [InlineData("192.168.1.50:9101", "192.168.1.50:9101")]
    [InlineData("Kitchen-Printer.LAN", "kitchen-printer.lan:9100")]
    public async Task The_address_is_stored_and_returned_as_host_and_port(string submitted, string expected)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var printer = await Json(await client.PutAsJsonAsync("/v1/printers/p1", Network(submitted)));

        Assert.Equal(expected, printer.GetProperty("address").GetString());
    }

    [Fact]
    public async Task A_registered_printer_is_returned_by_get_one_and_get_all()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network());

        var one = await client.GetAsync("/v1/printers/p1");
        var all = await Json(await client.GetAsync("/v1/printers"));

        Assert.Equal(HttpStatusCode.OK, one.StatusCode);
        Assert.Equal("p1", (await Json(one)).GetProperty("id").GetString());
        var printers = all.GetProperty("printers").EnumerateArray().ToList();
        Assert.Equal("p1", Assert.Single(printers).GetProperty("id").GetString());
        Assert.Single(all.EnumerateObject());
    }

    [Fact]
    public async Task With_no_printers_the_list_is_empty_not_an_error()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var all = await Json(await client.GetAsync("/v1/printers"));

        Assert.Empty(all.GetProperty("printers").EnumerateArray());
    }

    [Fact]
    public async Task The_list_is_ordered_by_creation_time_then_id()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;

        await client.PutAsJsonAsync("/v1/printers/zeta", Network());
        clock.Advance(TimeSpan.FromSeconds(1));
        await client.PutAsJsonAsync("/v1/printers/beta", Network());
        await client.PutAsJsonAsync("/v1/printers/alpha", Network());
        clock.Advance(TimeSpan.FromSeconds(1));
        await client.PutAsJsonAsync("/v1/printers/aaa", Network());

        var ids = (await Json(await client.GetAsync("/v1/printers"))).GetProperty("printers").EnumerateArray()
            .Select(printer => printer.GetProperty("id").GetString()).ToList();

        Assert.Equal(["zeta", "alpha", "beta", "aaa"], ids);
    }

    [Fact]
    public async Task A_printer_survives_a_restart()
    {
        using var directory = new TempDirectory(create: false);

        await using (var first = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            var client = (await Paired.PairAsync(first)).Client;
            Assert.Equal(HttpStatusCode.Created, (await client.PutAsJsonAsync("/v1/printers/p1", Network())).StatusCode);
        }

        await using var second = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath);
        var again = (await Paired.PairAsync(second)).Client;
        var printer = await Json(await again.GetAsync("/v1/printers/p1"));

        Assert.Equal("192.168.1.50:9100", printer.GetProperty("address").GetString());
    }

    [Fact]
    public async Task A_missing_printer_is_404_printer_not_found_and_a_malformed_id_cannot_exist()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var missing = await client.GetAsync("/v1/printers/nope");
        var malformed = await client.GetAsync("/v1/printers/a.b");

        Assert.Equal(HttpStatusCode.NotFound, missing.StatusCode);
        Assert.Equal("printer_not_found", await ApiAssert.ErrorCodeAsync(missing));
        Assert.Equal("printer_not_found", await ApiAssert.ErrorCodeAsync(malformed));
    }

    // AC-15 (registration part)

    [Theory]
    [InlineData("usb", "EPSON TM-T82III Receipt")]
    [InlineData("os_driver", "EPSON TM-T82III Receipt")]
    [InlineData("usb", "A printer that is not installed (unplugged?)")]
    [InlineData("os_driver", "Zebra \"quoted\" ünïcode name")]
    public async Task A_spooler_printer_is_registered_by_its_windows_name_whether_or_not_it_is_installed(string connection, string name)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var body = new { name = "Receipt", type = "receipt", connection, address = name };

        var response = await client.PutAsJsonAsync("/v1/printers/p1", body);
        var printer = await Json(response);

        Assert.Equal(HttpStatusCode.Created, response.StatusCode);
        Assert.Equal(name, printer.GetProperty("address").GetString());
        Assert.Equal(connection, printer.GetProperty("connection").GetString());
        Assert.Equal("unknown", printer.GetProperty("status").GetString());
    }

    // Loopback flag (AC-16)

    [Theory]
    [InlineData("127.0.0.1:12345")]
    [InlineData("localhost:12345")]
    public async Task Loopback_is_accepted_only_when_the_test_flag_is_set(string address)
    {
        await using var refused = new AgentFactory(IPAddress.Loopback);
        await using var allowed = new AgentFactory(IPAddress.Loopback).With("PrintAgent:AllowLoopbackPrinterAddresses", "true");
        var refusedClient = (await Paired.PairAsync(refused)).Client;
        var allowedClient = (await Paired.PairAsync(allowed)).Client;

        var without = await refusedClient.PutAsJsonAsync("/v1/printers/p1", Network(address));
        var with = await allowedClient.PutAsJsonAsync("/v1/printers/p1", Network(address));

        Assert.Equal(HttpStatusCode.UnprocessableEntity, without.StatusCode);
        Assert.Equal(HttpStatusCode.Created, with.StatusCode);
    }

    [Fact]
    public async Task The_loopback_flag_does_not_open_public_addresses()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback).With("PrintAgent:AllowLoopbackPrinterAddresses", "true");
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.PutAsJsonAsync("/v1/printers/p1", Network("8.8.8.8"));

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
    }

    // AC-17

    [Fact]
    public async Task Updating_a_printer_changes_its_fields_in_place_with_200_and_keeps_status_history_and_queued_jobs()
    {
        var clock = Clock();
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network("192.168.1.50", "Old name"));
        // The registration starts a background probe; let it land before the state is set by hand.
        await Eventually.True(() => factory.Transports.ProbesFor("p1") >= 1 && TestDb.Count(factory, "SELECT COUNT(*) FROM printers WHERE status = 'online';") == 1, "the registration probe to be stored");
        // Any later probe (the update's own, or the 30-second one the clock jump below fires) must keep saying the same.
        factory.Transports.ProbeSays("p1", new FlexiPOS.PrintAgent.Transports.ProbeResult("error", "write_timeout: x"));
        TestDb.Execute(factory, "UPDATE printers SET status = 'error', last_seen_at = 1000, last_error = 'write_timeout: x' WHERE id = 'p1';");
        TestDb.SeedJob(factory, "j1", "p1", "queued");
        TestDb.SeedJob(factory, "j2", "p1", "sent", attempts: 1);
        clock.Advance(TimeSpan.FromMinutes(5));

        var response = await client.PutAsJsonAsync("/v1/printers/p1", Network("192.168.1.60:9200", "New name"));
        var printer = await Json(response);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Null(response.Headers.Location);
        Assert.Equal("New name", printer.GetProperty("name").GetString());
        Assert.Equal("192.168.1.60:9200", printer.GetProperty("address").GetString());
        Assert.Equal("error", printer.GetProperty("status").GetString());
        Assert.Equal("1970-01-01T00:00:01.000Z", printer.GetProperty("last_seen_at").GetString());
        Assert.Equal("write_timeout: x", printer.GetProperty("last_error").GetString());
        Assert.Equal("2026-10-22T08:00:00.000Z", printer.GetProperty("created_at").GetString());
        Assert.Equal("2026-10-22T08:05:00.000Z", printer.GetProperty("updated_at").GetString());
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
        Assert.Equal(2, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs WHERE printer_id = 'p1' AND status IN ('queued','sent');"));
    }

    [Fact]
    public async Task Sending_the_same_registration_again_is_a_harmless_200()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var first = await client.PutAsJsonAsync("/v1/printers/p1", Network());

        var second = await client.PutAsJsonAsync("/v1/printers/p1", Network());

        Assert.Equal(HttpStatusCode.Created, first.StatusCode);
        Assert.Equal(HttpStatusCode.OK, second.StatusCode);
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
    }

    [Fact]
    public async Task A_rejected_update_leaves_the_stored_printer_untouched()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network("192.168.1.50", "Keep me"));

        var rejected = await client.PutAsJsonAsync("/v1/printers/p1", Network("8.8.8.8", "Changed"));
        var stored = await Json(await client.GetAsync("/v1/printers/p1"));

        Assert.Equal(HttpStatusCode.UnprocessableEntity, rejected.StatusCode);
        Assert.Equal("Keep me", stored.GetProperty("name").GetString());
        Assert.Equal("192.168.1.50:9100", stored.GetProperty("address").GetString());
    }

    // AC-18

    [Fact]
    public async Task Deleting_a_printer_with_no_pending_jobs_is_204_and_it_is_gone()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network());
        TestDb.SeedJob(factory, "done", "p1", "printed");
        TestDb.SeedJob(factory, "gone", "p1", "failed");
        TestDb.SeedJob(factory, "never", "p1", "cancelled");

        var response = await client.DeleteAsync("/v1/printers/p1");

        Assert.Equal(HttpStatusCode.NoContent, response.StatusCode);
        Assert.Equal(string.Empty, await response.Content.ReadAsStringAsync());
        Assert.Equal(HttpStatusCode.NotFound, (await client.GetAsync("/v1/printers/p1")).StatusCode);
        // Records for a deleted printer stay in the log until retention removes them.
        Assert.Equal(3, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs WHERE printer_id = 'p1';"));
    }

    [Theory]
    [InlineData("queued")]
    [InlineData("sent")]
    public async Task Deleting_a_printer_with_a_queued_or_sent_job_is_409_and_removes_nothing(string status)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network());
        TestDb.SeedJob(factory, "j1", "p1", status);

        var response = await client.DeleteAsync("/v1/printers/p1");

        Assert.Equal(HttpStatusCode.Conflict, response.StatusCode);
        Assert.Equal("printer_has_pending_jobs", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs;"));
    }

    [Fact]
    public async Task Jobs_for_another_printer_do_not_block_a_delete()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        await client.PutAsJsonAsync("/v1/printers/p1", Network());
        await client.PutAsJsonAsync("/v1/printers/p2", Network("192.168.1.51"));
        TestDb.SeedJob(factory, "j1", "p2", "queued");

        var response = await client.DeleteAsync("/v1/printers/p1");

        Assert.Equal(HttpStatusCode.NoContent, response.StatusCode);
    }

    [Fact]
    public async Task Deleting_an_unknown_printer_is_404_printer_not_found()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.DeleteAsync("/v1/printers/nope");

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
        Assert.Equal("printer_not_found", await ApiAssert.ErrorCodeAsync(response));
    }

    // Authentication

    [Fact]
    public async Task Every_printer_route_needs_the_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();

        var responses = new[]
        {
            await client.GetAsync("/v1/printers"),
            await client.GetAsync("/v1/printers/p1"),
            await client.PutAsJsonAsync("/v1/printers/p1", Network()),
            await client.DeleteAsync("/v1/printers/p1"),
        };

        Assert.All(responses, response => Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode));
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM printers;"));
    }
}
