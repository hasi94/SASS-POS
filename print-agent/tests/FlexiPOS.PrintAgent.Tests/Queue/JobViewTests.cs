using System.Net;
using System.Text.Json;
using System.Text.Json.Nodes;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>AC-31: what the print log shows, and what it never shows.</summary>
public class JobViewTests
{
    private static async Task<(AgentFactory Factory, HttpClient Client)> Host()
    {
        var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");
        TestDb.SeedPrinter(factory, "p2");

        return (factory, client);
    }

    private static string[] Ids(JsonElement list) =>
        [.. list.GetProperty("jobs").EnumerateArray().Select(job => job.GetProperty("job_id").GetString()!)];

    [Fact]
    public async Task A_job_shows_exactly_the_documented_fields_and_its_attempt_history()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1", "p1", "kot", copies: 2));
        TestDb.Execute(
            factory,
            """
            UPDATE jobs SET status = 'printed', attempts = 2, printed_at = 1788000002000, last_error = NULL WHERE id = 'j1';
            INSERT INTO job_attempts (job_seq, n, at, outcome, error) VALUES
              (1, 1, 1788000000000, 'failed', 'connect_refused: 192.168.1.50:9100 refused the connection.'),
              (1, 2, 1788000002000, 'succeeded', NULL);
            """);

        var job = await Jobs.GetJob(client, "j1");

        Assert.Equal(
            ["attempts", "copies", "created_at", "document_type", "history", "job_id", "last_error", "next_attempt_at", "printed_at", "printer_id", "status"],
            job.EnumerateObject().Select(property => property.Name).Order().ToArray());
        Assert.Equal("kot", job.GetProperty("document_type").GetString());
        Assert.Equal(2, job.GetProperty("copies").GetInt32());
        Assert.Equal("printed", job.GetProperty("status").GetString());
        Assert.Equal(2, job.GetProperty("attempts").GetInt32());
        Assert.Equal(JsonValueKind.Null, job.GetProperty("last_error").ValueKind);
        Assert.Equal(JsonValueKind.Null, job.GetProperty("next_attempt_at").ValueKind);
        Assert.Matches(@"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$", job.GetProperty("created_at").GetString());
        Assert.Equal("2026-08-29T10:40:02.000Z", job.GetProperty("printed_at").GetString());

        var history = job.GetProperty("history").EnumerateArray().ToList();
        Assert.Equal(2, history.Count);
        Assert.Equal(["at", "attempt", "error", "outcome"], history[0].EnumerateObject().Select(property => property.Name).Order().ToArray());
        Assert.Equal(1, history[0].GetProperty("attempt").GetInt32());
        Assert.Equal("failed", history[0].GetProperty("outcome").GetString());
        Assert.StartsWith("connect_refused: ", history[0].GetProperty("error").GetString());
        Assert.Equal("2026-08-29T10:40:00.000Z", history[0].GetProperty("at").GetString());
        Assert.Equal("succeeded", history[1].GetProperty("outcome").GetString());
        Assert.Equal(JsonValueKind.Null, history[1].GetProperty("error").ValueKind);
    }

    [Fact]
    public async Task A_waiting_job_shows_when_it_will_next_be_tried_and_why_it_last_failed()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        TestDb.Execute(factory, "UPDATE jobs SET attempts = 1, next_attempt_at = 1788000005000, last_error = 'write_timeout: x' WHERE id = 'j1';");

        var job = await Jobs.GetJob(client, "j1");

        Assert.Equal("2026-08-29T10:40:05.000Z", job.GetProperty("next_attempt_at").GetString());
        Assert.Equal("write_timeout: x", job.GetProperty("last_error").GetString());
    }

    [Fact]
    public async Task Neither_a_single_job_nor_the_list_ever_contains_the_document_or_the_raw_bytes()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var rawBytes = "RAW-MARKER-5c91"u8.ToArray();
        await Jobs.Submit(client, Jobs.Body("doc", content: Jobs.Doc("DOC-MARKER-77ab Café 4,200.00")));
        await Jobs.Submit(client, Jobs.Body("raw", content: Jobs.Raw(rawBytes)));
        var submitted = Convert.ToBase64String(rawBytes);

        var responses = new[]
        {
            await client.GetStringAsync("/v1/jobs/doc"),
            await client.GetStringAsync("/v1/jobs/raw"),
            await client.GetStringAsync("/v1/jobs"),
            await client.GetStringAsync("/v1/jobs?status=queued&printer_id=p1"),
        };

        foreach (var text in responses)
        {
            Assert.DoesNotContain("DOC-MARKER-77ab", text);
            Assert.DoesNotContain("RAW-MARKER-5c91", text);
            Assert.DoesNotContain(submitted, text);
            Assert.DoesNotContain("blocks", text);
            Assert.DoesNotContain("data_base64", text);
            Assert.DoesNotContain("\"content\"", text);
        }
    }

    [Fact]
    public async Task The_submission_responses_do_not_echo_the_document_either()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var accepted = await (await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Doc("ECHO-MARKER-31"))))
            .Content.ReadAsStringAsync();
        var replay = await (await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Doc("ECHO-MARKER-31"))))
            .Content.ReadAsStringAsync();
        var conflict = await (await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Doc("ECHO-MARKER-32"))))
            .Content.ReadAsStringAsync();
        var invalid = await (await Jobs.Submit(client, Jobs.Body("j2", copies: 0, content: Jobs.Doc("ECHO-MARKER-33"))))
            .Content.ReadAsStringAsync();

        foreach (var text in new[] { accepted, replay, conflict, invalid })
        {
            Assert.DoesNotContain("ECHO-MARKER", text);
        }
    }

    [Fact]
    public async Task The_list_is_newest_submission_first_and_each_entry_carries_its_history()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        foreach (var id in new[] { "first", "second", "third" })
        {
            await Jobs.Submit(client, Jobs.Body(id));
        }

        TestDb.Execute(factory, "INSERT INTO job_attempts (job_seq, n, at, outcome, error) VALUES (1, 1, 5, 'failed', 'x');");

        var list = await Jobs.Json(await client.GetAsync("/v1/jobs"));

        Assert.Equal(["third", "second", "first"], Ids(list));
        var first = list.GetProperty("jobs").EnumerateArray().Last();
        Assert.Single(first.GetProperty("history").EnumerateArray());
        Assert.Single(list.EnumerateObject());
    }

    [Fact]
    public async Task The_list_filters_by_status_and_by_printer_and_by_both()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("a", "p1"));
        await Jobs.Submit(client, Jobs.Body("b", "p2"));
        await Jobs.Submit(client, Jobs.Body("c", "p1"));
        TestDb.Execute(factory, "UPDATE jobs SET status = 'printed' WHERE id IN ('a', 'b');");

        Assert.Equal(["c"], Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?status=queued"))));
        Assert.Equal(["b", "a"], Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?status=printed"))));
        Assert.Equal(["c", "a"], Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?printer_id=p1"))));
        Assert.Equal(["a"], Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?printer_id=p1&status=printed"))));
        Assert.Empty(Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?status=failed"))));
        Assert.Empty(Ids(await Jobs.Json(await client.GetAsync("/v1/jobs?printer_id=nobody"))));
    }

    [Fact]
    public async Task The_list_returns_fifty_by_default_and_at_most_two_hundred()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        SeedMany(factory, 230);

        var byDefault = await Jobs.Json(await client.GetAsync("/v1/jobs"));
        var five = await Jobs.Json(await client.GetAsync("/v1/jobs?limit=5"));
        var max = await Jobs.Json(await client.GetAsync("/v1/jobs?limit=200"));

        Assert.Equal(50, Ids(byDefault).Length);
        Assert.Equal("seed-229", Ids(byDefault)[0]);   // newest first
        Assert.Equal(5, Ids(five).Length);
        Assert.Equal(200, Ids(max).Length);
    }

    [Theory]
    [InlineData("limit=201", "limit", "out_of_range")]
    [InlineData("limit=0", "limit", "out_of_range")]
    [InlineData("limit=-1", "limit", "invalid")]
    [InlineData("limit=abc", "limit", "invalid")]
    [InlineData("limit=1.5", "limit", "invalid")]
    [InlineData("limit=", "limit", "invalid")]
    [InlineData("status=bogus", "status", "invalid")]
    [InlineData("status=Queued", "status", "invalid")]
    [InlineData("printer_id=a.b", "printer_id", "invalid")]
    [InlineData("status=queued&status=failed", "status", "invalid")]
    public async Task A_bad_query_value_is_422_naming_the_parameter(string query, string name, string code)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await client.GetAsync($"/v1/jobs?{query}");

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.Contains((name, code), await ApiAssert.DetailsAsync(response));
    }

    [Theory]
    [InlineData("nope")]
    [InlineData("a.b")]
    public async Task An_unknown_job_is_404_job_not_found(string id)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await client.GetAsync($"/v1/jobs/{id}");

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
        Assert.Equal("job_not_found", await ApiAssert.ErrorCodeAsync(response));
    }

    [Fact]
    public async Task The_job_routes_need_the_token()
    {
        var (factory, _) = await Host();
        await using var host = factory;
        var anonymous = factory.CreateClient();

        var responses = new[]
        {
            await anonymous.GetAsync("/v1/jobs"),
            await anonymous.GetAsync("/v1/jobs/j1"),
        };

        Assert.All(responses, response => Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode));
    }

    private static void SeedMany(AgentFactory factory, int count)
    {
        using var connection = TestDb.Open(factory);
        using var transaction = connection.BeginTransaction();

        for (var i = 0; i < count; i++)
        {
            FlexiPOS.PrintAgent.Storage.SqliteExtensions.Execute(
                connection,
                "INSERT INTO jobs (id, printer_id, document_type, copies, content_format, content, fingerprint, status, created_at) VALUES ($id, 'p1', 'receipt', 1, 'raw', x'00', x'00', 'printed', 0);",
                ("$id", $"seed-{i}"));
        }

        transaction.Commit();
    }
}
