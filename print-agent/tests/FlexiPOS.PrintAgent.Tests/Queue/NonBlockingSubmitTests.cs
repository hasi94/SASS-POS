using System.Net;
using System.Net.Http.Json;
using System.Text.Json;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Rendering;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Tests.Transports;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>
/// The "sale completes even when the printer is jammed" property (AC-22), the idempotency promise while a delivery is
/// in flight (AC-23), and a job going all the way through the host to a socket and to the spooler (AC-40, AC-41).
/// </summary>
public class NonBlockingSubmitTests
{
    private static string StatusOf(AgentFactory factory, string jobId)
    {
        using var connection = TestDb.Open(factory);
        using var command = connection.Command("SELECT status FROM jobs WHERE id = $id;", ("$id", jobId));

        return (string)command.ExecuteScalar()!;
    }

    private static string StoredPrinterStatus(AgentFactory factory, string printerId) =>
        factory.Services.GetRequiredService<PrinterStore>().Get(printerId)!.Status;

    private static async Task<(AgentFactory Factory, HttpClient Client)> Host(Action<AgentFactory>? configure = null)
    {
        var factory = new AgentFactory(IPAddress.Loopback).WithDelivery();
        configure?.Invoke(factory);
        var client = (await Paired.PairAsync(factory)).Client;

        return (factory, client);
    }

    // AC-22

    [Fact]
    public async Task A_jammed_printer_does_not_delay_the_answer_and_another_printer_prints_meanwhile()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "jammed");
        TestDb.SeedPrinter(factory, "working");
        factory.Transports.Hangs("jammed");

        var stuck = await Jobs.Submit(client, Jobs.Body("stuck", "jammed")).WaitAsync(TimeSpan.FromSeconds(10));
        await Eventually.True(() => factory.Transports.AttemptsFor("jammed") == 1, "the jammed printer's delivery to start and hang");
        var fine = await Jobs.Submit(client, Jobs.Body("fine", "working")).WaitAsync(TimeSpan.FromSeconds(10));
        await Eventually.True(() => StatusOf(factory, "fine") == "printed", "the working printer to print while the other hangs");

        Assert.Equal(HttpStatusCode.Accepted, stuck.StatusCode);
        Assert.Equal("queued", (await Jobs.Json(stuck)).GetProperty("status").GetString());   // the answer was given before delivery
        Assert.Equal(HttpStatusCode.Accepted, fine.StatusCode);
        Assert.Equal("sent", StatusOf(factory, "stuck"));    // still in flight
        Assert.Equal(["fine"], factory.Transports.Delivered.Select(d => d.DocumentName));
    }

    [Fact]
    public async Task Further_submissions_to_a_jammed_printer_are_accepted_at_once_and_wait_in_order()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "jammed");
        factory.Transports.Hangs("jammed");

        for (var i = 0; i < 5; i++)
        {
            var response = await Jobs.Submit(client, Jobs.Body($"j{i}", "jammed")).WaitAsync(TimeSpan.FromSeconds(10));
            Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
        }

        await Eventually.True(() => factory.Transports.AttemptsFor("jammed") == 1, "the head to be in flight");
        Assert.Equal(1, factory.Transports.AttemptsFor("jammed"));   // strictly one at a time per printer
        Assert.Equal("sent", StatusOf(factory, "j0"));
        Assert.All(new[] { "j1", "j2", "j3", "j4" }, id => Assert.Equal("queued", StatusOf(factory, id)));
    }

    [Fact]
    public async Task While_a_delivery_is_held_the_job_is_already_on_disk_for_a_fresh_store()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1");
        factory.Transports.Hangs("p1");

        await Jobs.Submit(client, Jobs.Body("j1"));
        await Eventually.True(() => factory.Transports.AttemptsFor("p1") == 1, "the delivery to hang");

        var fresh = new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions());
        var job = fresh.Get("j1");
        Assert.NotNull(job);
        Assert.Equal("sent", job.Status);
        Assert.True(job.HasContent);
    }

    [Fact]
    public async Task A_job_to_an_idle_printer_is_delivered_without_waiting_for_any_poll()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1");

        await Jobs.Submit(client, Jobs.Body("j1"));

        await Eventually.True(() => StatusOf(factory, "j1") == "printed", "the lane to wake for the new job");
    }

    [Fact]
    public async Task Jobs_already_waiting_when_the_agent_starts_are_delivered_without_anyone_submitting_anything()
    {
        using var directory = new TempDirectory(create: false);

        await using (var first = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            _ = first.Services;
            TestDb.SeedPrinter(first, "p1");
            TestDb.SeedJob(first, "waiting", "p1", "queued");
        }

        await using var second = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath);
        _ = second.Services;

        await Eventually.True(() => StatusOf(second, "waiting") == "printed", "the start-up lane to deliver it");
    }

    // AC-23 during delivery

    [Fact]
    public async Task Repeating_a_job_while_it_is_being_delivered_and_after_it_is_printed_never_delivers_it_twice()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1");
        var release = new TaskCompletionSource(TaskCreationOptions.RunContinuationsAsynchronously);
        factory.Transports.Behave("p1", (_, _) => release.Task);

        var first = await Jobs.Submit(client, Jobs.Body("j1"));
        await Eventually.True(() => factory.Transports.AttemptsFor("p1") == 1, "the delivery to be in flight");
        var during = await Jobs.Submit(client, Jobs.Body("j1"));
        release.SetResult();
        await Eventually.True(() => StatusOf(factory, "j1") == "printed", "the job to print");
        var after = await Jobs.Submit(client, Jobs.Body("j1"));

        Assert.Equal(HttpStatusCode.Accepted, first.StatusCode);
        Assert.Equal(HttpStatusCode.OK, during.StatusCode);
        Assert.Equal("sent", (await Jobs.Json(during)).GetProperty("status").GetString());
        Assert.Equal(HttpStatusCode.OK, after.StatusCode);
        Assert.Equal("printed", (await Jobs.Json(after)).GetProperty("status").GetString());
        Assert.Equal(1, factory.Transports.AttemptsFor("p1"));
        Assert.Single(factory.Transports.Delivered);
    }

    // Health and observability through the host

    [Fact]
    public async Task A_failing_printer_shows_in_the_job_the_status_and_the_printer_all_from_one_set_of_facts()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        var (factory, client) = await Host(f => f.UseTimeProvider(clock));
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1");
        factory.Transports.AlwaysFails("p1", new DeliveryFailure("connect_refused", "192.168.1.50:9100 refused the connection.", PrinterStatus.Offline));

        await Jobs.Submit(client, Jobs.Body("j1"));
        // The attempt is committed first and the printer's health after it; wait for both.
        await Eventually.True(
            () => TestDb.Count(factory, "SELECT COUNT(*) FROM job_attempts;") == 1 && StoredPrinterStatus(factory, "p1") == "offline",
            "the first attempt to fail and the printer to be marked");

        var job = await Jobs.GetJob(client, "j1");
        var status = await Jobs.Json(await client.GetAsync("/v1/status"));
        var printer = await Jobs.Json(await client.GetAsync("/v1/printers/p1"));

        Assert.Equal("queued", job.GetProperty("status").GetString());
        Assert.Equal(1, job.GetProperty("attempts").GetInt32());
        Assert.Equal("2026-10-22T08:00:02.000Z", job.GetProperty("next_attempt_at").GetString());
        Assert.StartsWith("connect_refused: ", job.GetProperty("history")[0].GetProperty("error").GetString());
        Assert.Equal(1, status.GetProperty("queue_depth").GetInt32());
        Assert.StartsWith("connect_refused: ", status.GetProperty("last_error").GetString());
        Assert.Equal("offline", printer.GetProperty("status").GetString());
    }

    [Fact]
    public async Task The_hosts_log_for_a_delivered_job_carries_ids_status_and_a_byte_count_but_not_the_document()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1");

        await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Doc("LOG-MARKER-44 customer name")));
        await Eventually.True(() => StatusOf(factory, "j1") == "printed", "the job to print");
        // The status is committed before the line is logged.
        await Eventually.True(() => factory.Logs.Entries.Any(entry => entry.Message.Contains("j1") && entry.Message.Contains("printed")), "the log line");

        var line = factory.Logs.Entries.Single(entry => entry.Message.Contains("j1") && entry.Message.Contains("printed"));
        Assert.Matches(@"\(\d+ bytes, attempt 1\)", line.Message);
        Assert.DoesNotContain(factory.Logs.Entries, entry => entry.AllText.Contains("LOG-MARKER"));
    }

    // AC-41, end to end: the real network transport against a real loopback listener

    [Fact]
    public async Task A_network_job_goes_through_the_host_to_a_real_socket_as_exactly_the_rendered_bytes()
    {
        using var listener = new LoopbackPrinter();
        var (factory, client) = await Host(f => f
            .With("PrintAgent:AllowLoopbackPrinterAddresses", "true")
            .Configure(services => services.AddSingleton<IPrinterTransportFactory>(provider => new PrinterTransportFactory(
                provider.GetRequiredService<NetworkTransport>(), provider.GetRequiredService<SpoolerTransport>()))));
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1", address: listener.Address);
        var received = listener.ReadAllAsync();
        var content = Jobs.Doc("Thank you");

        await Jobs.Submit(client, Jobs.Body("j1", copies: 2, content: content));

        var bytes = await received.WaitAsync(TimeSpan.FromSeconds(10));
        await Eventually.True(() => StatusOf(factory, "j1") == "printed" && StoredPrinterStatus(factory, "p1") == "online", "the job to be marked printed and the printer online");
        using var document = JsonDocument.Parse(content.ToJsonString());
        var parsed = ContentParser.Parse(document.RootElement, "content", []) ?? throw new InvalidOperationException();
        Assert.Equal(EscPosRenderer.RenderJob(parsed, 42, 2), bytes);
        Assert.Equal("online", StoredPrinterStatus(factory, "p1"));
    }

    [Fact]
    public async Task A_network_job_to_a_closed_port_fails_the_attempt_with_connect_refused_and_marks_the_printer_offline()
    {
        var (factory, client) = await Host(f => f
            .With("PrintAgent:AllowLoopbackPrinterAddresses", "true")
            .Configure(services => services.AddSingleton<IPrinterTransportFactory>(provider => new PrinterTransportFactory(
                provider.GetRequiredService<NetworkTransport>(), provider.GetRequiredService<SpoolerTransport>()))));
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p1", address: LoopbackPrinter.ClosedAddress());

        await Jobs.Submit(client, Jobs.Body("j1"));
        await Eventually.True(
            () => TestDb.Count(factory, "SELECT COUNT(*) FROM job_attempts;") >= 1 && StoredPrinterStatus(factory, "p1") == "offline",
            "the first attempt and the printer to be marked offline",
            TimeSpan.FromSeconds(15));

        var job = await Jobs.GetJob(client, "j1");
        Assert.Equal("queued", job.GetProperty("status").GetString());
        Assert.StartsWith("connect_refused: ", job.GetProperty("last_error").GetString());
        Assert.Equal("offline", StoredPrinterStatus(factory, "p1"));
    }

    // AC-40, end to end: the real spooler transport against the fake spooler

    [Fact]
    public async Task A_spooler_job_goes_through_the_host_to_the_fake_spooler_as_a_raw_document_named_after_the_job()
    {
        var (factory, client) = await Host(f => f.Configure(services =>
            services.AddSingleton<IPrinterTransportFactory>(provider => new PrinterTransportFactory(
                provider.GetRequiredService<NetworkTransport>(), provider.GetRequiredService<SpoolerTransport>()))));
        await using var host = factory;
        factory.Spooler.Install("EPSON TM-T82III Receipt");
        TestDb.SeedPrinter(factory, "p1", connection: "os_driver", address: "EPSON TM-T82III Receipt");
        byte[] raw = [0x1B, 0x40, 0x48, 0x69, 0x0A];

        await Jobs.Submit(client, Jobs.Body("01JB8Z7Q4M2R5T9V0W1X2Y3Z4A", content: Jobs.Raw(raw)));

        await Eventually.True(() => StatusOf(factory, "01JB8Z7Q4M2R5T9V0W1X2Y3Z4A") == "printed", "the spooler job to print");
        var write = Assert.Single(factory.Spooler.Writes);
        Assert.Equal("EPSON TM-T82III Receipt", write.PrinterName);
        Assert.Equal("01JB8Z7Q4M2R5T9V0W1X2Y3Z4A", write.DocumentName);
        Assert.Equal(raw, write.Data);
    }

    [Fact]
    public async Task A_spooler_error_is_a_transient_failure_and_the_next_attempt_can_succeed()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        var (factory, client) = await Host(f => f.UseTimeProvider(clock).Configure(services =>
            services.AddSingleton<IPrinterTransportFactory>(provider => new PrinterTransportFactory(
                provider.GetRequiredService<NetworkTransport>(), provider.GetRequiredService<SpoolerTransport>()))));
        await using var host = factory;
        factory.Spooler.Install("EPSON");
        TestDb.SeedPrinter(factory, "p1", connection: "usb", address: "EPSON");
        factory.Spooler.WriteFailure = new System.ComponentModel.Win32Exception(1801, "The printer name is invalid");

        await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Raw(1, 2, 3)));
        await Eventually.True(() => TestDb.Count(factory, "SELECT COUNT(*) FROM job_attempts;") == 1, "the refused attempt");
        factory.Spooler.WriteFailure = null;
        await Eventually.True(
            () =>
            {
                clock.Advance(TimeSpan.FromSeconds(2));
                return StatusOf(factory, "j1") == "printed";
            },
            "the retry to print");

        var job = await Jobs.GetJob(client, "j1");
        Assert.Equal(2, job.GetProperty("attempts").GetInt32());
        Assert.StartsWith("spooler_error: ", job.GetProperty("history")[0].GetProperty("error").GetString());
        Assert.Single(factory.Spooler.Writes);
    }
}
