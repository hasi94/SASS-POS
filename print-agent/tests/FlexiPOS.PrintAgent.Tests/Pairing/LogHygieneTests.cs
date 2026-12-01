using System.Net;
using System.Net.Http.Json;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

/// <summary>
/// AC-7 and AC-11: nothing secret and nothing private reaches a log. One host, captured at Trace (every message, exception
/// and scope of every logger, framework included), is put through a pairing, authenticated use, failed authentication,
/// accepted and failed jobs carrying distinctive text and bytes, a validation error and a crash; then every captured
/// character is searched.
/// </summary>
public class LogHygieneTests
{
    private const string WrongToken = "WRONGTOKENwrongtokenWRONGTOKENwrongtoken00";   // 42 + 1 below
    private const string MalformedCredential = "malformed-credential-value-77";
    private const string WrongCode = "13572468";
    private const string DocumentMarker = "DOC-MARKER-91c3 receipt text Rs 4,200";
    private const string RawMarker = "RAW-MARKER-77d0";
    private const string ValidationMarker = "VALIDATION-MARKER-5e5a";
    private const string ThrownMarker = "THROWN-MARKER-3a9b";

    private static string[] Forbidden(PairedSession session) =>
    [
        session.Token,
        $"Bearer {session.Token}",
        session.Code,
        session.Code.Insert(4, "-"),
        WrongToken + "1",
        MalformedCredential,
        WrongCode,
        DocumentMarker,
        "DOC-MARKER-91c3",
        RawMarker,
        Convert.ToBase64String("RAW-MARKER-77d0"u8.ToArray()),
        ValidationMarker,
        ThrownMarker,
    ];

    private static async Task<(AgentFactory Factory, PairedSession Session)> Exercise()
    {
        var factory = new AgentFactory(IPAddress.Loopback, "https://pos.example.test").WithDelivery();
        var session = await Paired.PairAsync(factory);
        var client = session.Client;
        var anonymous = factory.CreateClient();

        // Authenticated use.
        await client.GetAsync("/v1/status");
        await client.PutAsJsonAsync("/v1/printers/ok", new { name = "Front", type = "receipt", connection = "network", address = "192.168.1.50" });
        await client.PutAsJsonAsync("/v1/printers/bad", new { name = "Back", type = "receipt", connection = "network", address = "192.168.1.51" });
        await client.PutAsJsonAsync("/v1/printers/boom", new { name = "Odd", type = "receipt", connection = "network", address = "192.168.1.52" });
        factory.Transports.Behave("boom", (_, _) => throw new InvalidOperationException("unexpected " + ThrownMarker + " " + DocumentMarker));
        factory.Transports.AlwaysFails("bad", new DeliveryFailure("connect_refused", "192.168.1.51:9100 refused the connection.", PrinterStatus.Offline));

        // Failed authentication, three ways, and a wrong pairing code.
        using (var request = new HttpRequestMessage(HttpMethod.Get, "/v1/status"))
        {
            request.Headers.TryAddWithoutValidation("Authorization", $"Bearer {WrongToken}1");
            request.Headers.Add("Origin", "https://pos.example.test");
            await anonymous.SendAsync(request);
        }

        using (var request = new HttpRequestMessage(HttpMethod.Get, "/v1/status"))
        {
            request.Headers.TryAddWithoutValidation("Authorization", $"Bearer {MalformedCredential}");
            await anonymous.SendAsync(request);
        }

        using (var request = new HttpRequestMessage(HttpMethod.Get, "/v1/status"))
        {
            request.Headers.TryAddWithoutValidation("Authorization", $"Basic {MalformedCredential}");
            await anonymous.SendAsync(request);
        }

        await anonymous.PostAsJsonAsync("/v1/pair", new { code = WrongCode });

        // Jobs carrying distinctive text and bytes: one document, one raw, one that fails.
        await Jobs.Submit(client, Jobs.Body("j-doc", "ok", content: Jobs.Doc(DocumentMarker)));
        await Jobs.Submit(client, Jobs.Body("j-raw", "ok", content: Jobs.Raw("RAW-MARKER-77d0"u8.ToArray())));
        await Jobs.Submit(client, Jobs.Body("j-fail", "bad", content: Jobs.Doc(DocumentMarker)));
        await Jobs.Submit(client, Jobs.Body("j-boom", "boom", content: Jobs.Doc(DocumentMarker)));
        await Eventually.True(
            () => factory.Transports.Delivered.Count >= 2 && factory.Transports.AttemptsFor("bad") >= 1 && factory.Transports.AttemptsFor("boom") >= 1,
            "the jobs to be tried");
        await Eventually.True(() => factory.Logs.Entries.Any(entry => entry.Message.Contains("j-boom") && entry.Message.Contains("unexpected")), "the unexpected-failure line");
        await Eventually.True(() => factory.Logs.Entries.Count(entry => entry.Message.Contains("j-doc") || entry.Message.Contains("j-raw")) >= 2, "the delivery log lines");

        // A replay, a conflict, a validation error carrying a marker, and a crash.
        await Jobs.Submit(client, Jobs.Body("j-doc", "ok", content: Jobs.Doc(DocumentMarker)));
        await Jobs.Submit(client, Jobs.Body("j-doc", "ok", content: Jobs.Doc(DocumentMarker + " changed")));
        await Jobs.Submit(client, Jobs.Body("j-invalid", "ok", documentType: ValidationMarker, content: Jobs.Doc(DocumentMarker)));
        factory.Spooler.EnumerateFailure = new InvalidOperationException("a diagnosable crash");
        await client.GetAsync("/v1/discovered-printers");

        // The log reads.
        await client.GetAsync("/v1/jobs");
        await client.GetAsync("/v1/jobs/j-doc");

        return (factory, session);
    }

    [Fact]
    public async Task No_captured_log_text_contains_a_token_a_code_a_wrong_credential_or_any_document_content()
    {
        var (factory, session) = await Exercise();
        await using var host = factory;
        var entries = factory.Logs.Entries;

        Assert.True(entries.Count > 50, $"only {entries.Count} entries captured; the capture is not seeing the framework");
        Assert.Contains(entries, entry => entry.Level == LogLevel.Trace || entry.Level == LogLevel.Debug);

        foreach (var secret in Forbidden(session))
        {
            var leaks = entries.Where(entry => entry.AllText.Contains(secret, StringComparison.Ordinal)).ToList();

            Assert.True(
                leaks.Count == 0,
                $"a {secret.Length}-character secret appears in {leaks.Count} log entries, first from '{leaks.FirstOrDefault()?.Category}' at {leaks.FirstOrDefault()?.Level}");
        }
    }

    [Fact]
    public async Task The_log_does_say_what_happened_in_ids_statuses_and_byte_counts()
    {
        var (factory, _) = await Exercise();
        await using var host = factory;
        var messages = factory.Logs.Entries.Select(entry => entry.Message).ToList();

        Assert.Contains(messages, message => message.Contains("j-doc") && message.Contains("printed") && message.Contains("bytes"));
        Assert.Contains(messages, message => message.Contains("j-raw") && message.Contains("printed"));
        Assert.Contains(messages, message => message.Contains("j-fail") && message.Contains("connect_refused"));
        Assert.Contains(messages, message => message.Contains("credential") && message.Contains("mismatch"));
        Assert.Contains(messages, message => message.Contains("credential") && message.Contains("malformed"));
    }

    [Fact]
    public async Task Control_the_scan_finds_a_secret_in_a_message_an_exception_and_a_scope()
    {
        // If the capture or the search silently saw nothing, the test above would pass by default.
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        var logger = factory.Services.GetRequiredService<ILoggerFactory>().CreateLogger("Control");

        logger.LogInformation("message control CONTROL-MSG-1");
        logger.LogError(new InvalidOperationException("exception control CONTROL-EXC-2"), "failed");
        using (logger.BeginScope("scope control CONTROL-SCOPE-3"))
        {
            logger.LogInformation("inside a scope");
        }

        using (logger.BeginScope(new Dictionary<string, object> { ["Secret"] = "CONTROL-SCOPE-KV-4" }))
        {
            logger.LogInformation("inside a structured scope");
        }

        logger.LogInformation("structured {Value}", "CONTROL-ARG-5");

        var entries = factory.Logs.Entries;
        foreach (var marker in new[] { "CONTROL-MSG-1", "CONTROL-EXC-2", "CONTROL-SCOPE-3", "CONTROL-SCOPE-KV-4", "CONTROL-ARG-5" })
        {
            Assert.Contains(entries, entry => entry.AllText.Contains(marker, StringComparison.Ordinal));
        }
    }

    [Fact]
    public async Task Control_the_capture_would_see_a_token_logged_by_the_authentication_path()
    {
        // The same host and the same scan, but a line is logged by hand carrying the token: the scan must find it.
        var (factory, session) = await Exercise();
        await using var host = factory;
        factory.Services.GetRequiredService<ILoggerFactory>().CreateLogger("Control")
            .LogInformation("handwritten leak {Header}", $"Bearer {session.Token}");

        Assert.Contains(factory.Logs.Entries, entry => entry.AllText.Contains(session.Token, StringComparison.Ordinal));
    }
}
