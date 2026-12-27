using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Http;

/// <summary>
/// AC-43: every error status the agent produces, from a guard, a route or a crash, is the same envelope, with a code from
/// the contract's table, the status that table gives it, and no stack trace, path or submitted value.
/// </summary>
public class ErrorCoverageTests
{
    private static async Task AssertEnvelope(HttpResponseMessage response, string expectedCode, HttpStatusCode expectedStatus, string because)
    {
        Assert.True(response.StatusCode == expectedStatus, $"{because}: expected {(int)expectedStatus}, got {(int)response.StatusCode}");
        Assert.StartsWith("application/json", response.Content.Headers.ContentType?.MediaType);

        using var document = JsonDocument.Parse(await response.Content.ReadAsStringAsync());
        var root = document.RootElement;
        var members = root.EnumerateObject().ToList();
        Assert.Single(members);
        Assert.Equal("error", members[0].Name);

        var error = root.GetProperty("error");
        var names = error.EnumerateObject().Select(property => property.Name).Order().ToList();
        Assert.Equal(expectedCode, error.GetProperty("code").GetString());
        Assert.False(string.IsNullOrWhiteSpace(error.GetProperty("message").GetString()));
        Assert.Contains(expectedCode, ApiError.Codes);
        Assert.Equal((int)expectedStatus, ApiError.StatusOf(expectedCode));

        if (expectedCode == "validation_failed")
        {
            Assert.Equal(["code", "details", "message"], names);
            Assert.NotEmpty(error.GetProperty("details").EnumerateArray());

            foreach (var detail in error.GetProperty("details").EnumerateArray())
            {
                Assert.Equal(["code", "message", "path"], detail.EnumerateObject().Select(property => property.Name).Order().ToArray());
                Assert.Contains(detail.GetProperty("code").GetString(), new[] { "required", "invalid", "out_of_range", "too_long", "not_supported", "address_not_allowed", "unknown_field" });
            }
        }
        else
        {
            Assert.Equal(["code", "message"], names);   // details only for validation_failed
        }
    }

    [Fact]
    public async Task Every_top_level_code_in_the_contract_is_produced_by_the_agent_and_has_the_envelope()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        await using var factory = new AgentFactory(IPAddress.Loopback)
            .UseTimeProvider(clock)
            .With("PrintAgent:MaxPendingJobsPerPrinter", "1");
        factory.Spooler.EnumerateFailure = new InvalidOperationException("SECRET-EXC-MSG at C:\\agent\\Secret.cs:line 7");
        var session = await Paired.PairAsync(factory);
        var client = session.Client;
        var anonymous = factory.CreateClient();
        var covered = new HashSet<string>();

        async Task Check(string code, HttpStatusCode status, Task<HttpResponseMessage> request)
        {
            using var response = await request;
            await AssertEnvelope(response, code, status, code);
            covered.Add(code);
        }

        // 401
        await Check("unauthorized", HttpStatusCode.Unauthorized, anonymous.GetAsync("/v1/status"));
        await Check("invalid_code", HttpStatusCode.Unauthorized, anonymous.PostAsJsonAsync("/v1/pair", new { code = "00000000" }));
        var expiring = Paired.IssueCode(factory);
        clock.Advance(TimeSpan.FromMinutes(11));
        await Check("code_expired", HttpStatusCode.Unauthorized, anonymous.PostAsJsonAsync("/v1/pair", new { code = expiring }));

        // 403
        using var foreignHost = new HttpRequestMessage(HttpMethod.Get, "/health");
        foreignHost.Headers.Host = "rebind.example";
        await Check("forbidden", HttpStatusCode.Forbidden, anonymous.SendAsync(foreignHost));

        // 404
        await Check("not_found", HttpStatusCode.NotFound, client.GetAsync("/no/such/route"));
        await Check("printer_not_found", HttpStatusCode.NotFound, client.GetAsync("/v1/printers/ghost"));
        await Check("job_not_found", HttpStatusCode.NotFound, client.GetAsync("/v1/jobs/ghost"));

        // 405
        await Check("method_not_allowed", HttpStatusCode.MethodNotAllowed, client.PostAsync("/health", content: null));

        // 409
        TestDb.SeedPrinter(factory, "p1");
        await Jobs.Submit(client, Jobs.Body("j1"));
        await Check("printer_has_pending_jobs", HttpStatusCode.Conflict, client.DeleteAsync("/v1/printers/p1"));
        await Check("job_id_conflict", HttpStatusCode.Conflict, Jobs.Submit(client, Jobs.Body("j1", copies: 3)));
        await Check("invalid_state", HttpStatusCode.Conflict, client.PostAsync("/v1/jobs/j1/retry", content: null));

        // 413, 415, 422
        using var huge = new StringContent("\"" + new string('x', 1024 * 1024) + "\"", Encoding.UTF8, "application/json");
        await Check("payload_too_large", HttpStatusCode.RequestEntityTooLarge, client.PutAsync("/v1/printers/p9", huge));
        using var plain = new StringContent("{}", Encoding.UTF8, "text/plain");
        await Check("unsupported_media_type", HttpStatusCode.UnsupportedMediaType, client.PostAsync("/v1/jobs", plain));
        await Check("validation_failed", HttpStatusCode.UnprocessableEntity, client.PutAsJsonAsync("/v1/printers/p9", new { name = "" }));

        // 500
        await Check("internal_error", HttpStatusCode.InternalServerError, client.GetAsync("/v1/discovered-printers"));

        // 503: the printer already holds its one allowed pending job
        await Check("queue_full", HttpStatusCode.ServiceUnavailable, Jobs.Submit(client, Jobs.Body("j2")));

        // 429 last: it locks pairing
        var locking = Paired.IssueCode(factory);
        var wrong = locking == "11111111" ? "22222222" : "11111111";
        HttpResponseMessage? last = null;

        for (var i = 0; i < 5; i++)
        {
            last?.Dispose();
            last = await anonymous.PostAsJsonAsync("/v1/pair", new { code = wrong });
        }

        await AssertEnvelope(last!, "too_many_attempts", HttpStatusCode.TooManyRequests, "too_many_attempts");
        covered.Add("too_many_attempts");

        // 400 comes from the server before any route; it reaches the envelope through the exception handler, tested on the shared plumbing
        Assert.Equal(ApiError.Codes.Order().Where(code => code != "bad_request"), covered.Order());
    }

    [Fact]
    public async Task A_request_the_server_rejects_while_the_app_reads_it_is_a_400_or_413_envelope_not_a_500()
    {
        await using var pipeline = await TestPipeline.StartAsync(1024);

        var bad = await pipeline.Client.GetAsync("/server-says-400");
        var big = await pipeline.Client.GetAsync("/server-says-413");

        await AssertEnvelope(bad, "bad_request", HttpStatusCode.BadRequest, "bad_request");
        await AssertEnvelope(big, "payload_too_large", HttpStatusCode.RequestEntityTooLarge, "payload_too_large");
        Assert.DoesNotContain("kestrel-detail", await bad.Content.ReadAsStringAsync());
    }

    [Fact]
    public async Task A_crash_is_a_500_with_nothing_of_the_exception_the_path_or_the_stack_in_the_body()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.EnumerateFailure = new InvalidOperationException("SECRET-EXC-MSG at C:\\agent\\Secret.cs:line 7");
        var client = (await Paired.PairAsync(factory)).Client;

        var response = await client.GetAsync("/v1/discovered-printers");
        var body = await response.Content.ReadAsStringAsync();

        await AssertEnvelope(response, "internal_error", HttpStatusCode.InternalServerError, "crash");
        foreach (var leak in new[] { "SECRET-EXC-MSG", "InvalidOperationException", "Exception", "Secret.cs", "C:\\\\", "C:\\", "line 7", "StackTrace", "   at " })
        {
            Assert.DoesNotContain(leak, body);
        }
    }

    [Fact]
    public async Task A_crash_is_logged_for_the_operator_even_though_the_caller_sees_nothing()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        factory.Spooler.EnumerateFailure = new InvalidOperationException("diagnosable-failure");
        var client = (await Paired.PairAsync(factory)).Client;

        await client.GetAsync("/v1/discovered-printers");

        Assert.Contains(factory.Logs.Entries, entry => entry.Level >= Microsoft.Extensions.Logging.LogLevel.Error && entry.AllText.Contains("diagnosable-failure"));
    }

    [Fact]
    public async Task Messages_never_repeat_a_submitted_value_in_any_422()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        var marker = "VALUE-MARKER-6d2f";

        var responses = new[]
        {
            await client.PutAsJsonAsync("/v1/printers/p1", new { name = marker, type = marker, connection = marker, address = marker, language = marker }),
            await Jobs.Submit(client, Jobs.Body(jobId: marker.ToLowerInvariant() + "!", documentType: marker, content: Jobs.Doc(marker))),
            await client.PostAsJsonAsync("/v1/pair", new { code = marker, client_name = marker }),
            await client.GetAsync($"/v1/jobs?status={marker}&limit={marker}&printer_id={marker}!"),
        };

        foreach (var response in responses)
        {
            Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
            Assert.DoesNotContain(marker, await response.Content.ReadAsStringAsync(), StringComparison.OrdinalIgnoreCase);
        }
    }

    [Fact]
    public async Task Content_type_charset_does_not_change_whether_json_is_accepted()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = (await Paired.PairAsync(factory)).Client;
        using var content = new StringContent("{}", Encoding.UTF8);
        content.Headers.ContentType = MediaTypeHeaderValue.Parse("application/json; charset=utf-8");

        var response = await client.PostAsync("/v1/jobs", content);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);   // parsed, then rejected as an empty job
    }
}
