using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Printers;

/// <summary>AC-20: the heartbeat object.</summary>
public class StatusEndpointTests
{
    private static async Task<JsonElement> Status(HttpClient client)
    {
        var response = await client.GetAsync("/v1/status");
        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        using var document = JsonDocument.Parse(await response.Content.ReadAsStringAsync());

        return document.RootElement.Clone();
    }

    [Fact]
    public async Task The_status_has_the_documented_shape_even_with_no_printers_and_no_jobs()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;

        var status = await Status(client);

        Assert.Equal(
            ["agent_version", "last_error", "os", "printers", "queue_depth"],
            status.EnumerateObject().Select(property => property.Name).Order().ToArray());
        Assert.Equal("0.1.0", status.GetProperty("agent_version").GetString());
        Assert.False(string.IsNullOrWhiteSpace(status.GetProperty("os").GetString()));
        Assert.Equal(0, status.GetProperty("queue_depth").GetInt32());
        Assert.Equal(JsonValueKind.Null, status.GetProperty("last_error").ValueKind);
        Assert.Empty(status.GetProperty("printers").EnumerateArray());
    }

    [Fact]
    public async Task Each_printer_is_listed_with_id_status_last_seen_and_last_error_only()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1", status: "online");
        TestDb.Execute(factory, "UPDATE printers SET last_seen_at = 1000 WHERE id = 'p1';");
        TestDb.SeedPrinter(factory, "p2", status: "offline");
        TestDb.Execute(factory, "UPDATE printers SET last_error = 'connect_refused: x' WHERE id = 'p2';");

        var printers = (await Status(client)).GetProperty("printers").EnumerateArray().ToList();

        Assert.Equal(2, printers.Count);
        var p1 = printers.Single(printer => printer.GetProperty("id").GetString() == "p1");
        var p2 = printers.Single(printer => printer.GetProperty("id").GetString() == "p2");
        Assert.Equal(["id", "last_error", "last_seen_at", "status"], p1.EnumerateObject().Select(property => property.Name).Order().ToArray());
        Assert.Equal("online", p1.GetProperty("status").GetString());
        Assert.Equal("1970-01-01T00:00:01.000Z", p1.GetProperty("last_seen_at").GetString());
        Assert.Equal(JsonValueKind.Null, p1.GetProperty("last_error").ValueKind);
        Assert.Equal("offline", p2.GetProperty("status").GetString());
        Assert.Equal(JsonValueKind.Null, p2.GetProperty("last_seen_at").ValueKind);
        Assert.Equal("connect_refused: x", p2.GetProperty("last_error").GetString());
    }

    [Fact]
    public async Task Queue_depth_counts_queued_and_sent_jobs_across_printers_and_nothing_else()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedJob(factory, "j1", "p1", "queued");
        TestDb.SeedJob(factory, "j2", "p1", "sent", attempts: 1);
        TestDb.SeedJob(factory, "j3", "p2", "queued");
        TestDb.SeedJob(factory, "j4", "p2", "printed");
        TestDb.SeedJob(factory, "j5", "p2", "failed");
        TestDb.SeedJob(factory, "j6", "p2", "cancelled");

        Assert.Equal(3, (await Status(client)).GetProperty("queue_depth").GetInt32());
    }

    [Fact]
    public async Task Last_error_is_the_most_recent_failed_attempt_still_on_record_and_not_a_later_success()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedJob(factory, "j1", "p1", "printed");
        TestDb.Execute(
            factory,
            """
            INSERT INTO job_attempts (job_seq, n, at, outcome, error) VALUES
              (1, 1, 100, 'failed', 'connect_refused: older'),
              (1, 2, 200, 'failed', 'write_timeout: newest failure'),
              (1, 3, 300, 'succeeded', NULL);
            """);

        Assert.Equal("write_timeout: newest failure", (await Status(client)).GetProperty("last_error").GetString());
    }

    [Fact]
    public async Task The_status_needs_the_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var response = await factory.CreateClient().GetAsync("/v1/status");

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
    }
}
