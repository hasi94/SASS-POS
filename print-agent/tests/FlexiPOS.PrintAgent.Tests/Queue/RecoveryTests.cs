using System.Net;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>
/// AC-29. A test cannot kill its own process, so the crash is simulated two ways: the exact post-crash state is seeded and
/// a host started over it; and a host is stopped while a delivery hangs, and a second host started on the same directory.
/// A real power cut or process kill is not exercised.
/// </summary>
public class RecoveryTests
{
    private static string StatusOf(AgentFactory factory, string jobId)
    {
        using var connection = TestDb.Open(factory);
        using var command = connection.Command("SELECT status FROM jobs WHERE id = $id;", ("$id", jobId));

        return (string)command.ExecuteScalar()!;
    }

    private static Job JobOf(AgentFactory factory, string id) =>
        new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions()).Get(id)!;

    private static IReadOnlyList<JobAttempt> History(AgentFactory factory, string id)
    {
        var store = new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions());

        return store.History(store.Get(id)!.Seq);
    }

    // Simulation 1: the post-crash state, seeded

    [Fact]
    public async Task Jobs_left_queued_and_one_left_sent_are_all_delivered_after_a_restart_in_order_with_history_kept()
    {
        using var directory = new TempDirectory(create: false);

        await using (var before = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            _ = before.Services;
            TestDb.SeedPrinter(before, "p1");
            TestDb.SeedJob(before, "was-sending", "p1", "sent", attempts: 1);
            TestDb.SeedJob(before, "second", "p1", "queued");
            TestDb.SeedJob(before, "third", "p1", "queued");
        }

        await using var after = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath);
        _ = after.Services;
        await Eventually.True(() => new[] { "was-sending", "second", "third" }.All(id => StatusOf(after, id) == "printed"), "every job to print");

        Assert.Equal(["was-sending", "second", "third"], after.Transports.Delivered.Select(d => d.DocumentName));
        var recovered = JobOf(after, "was-sending");
        Assert.Equal(2, recovered.Attempts);   // the interrupted attempt counts
        var history = History(after, "was-sending");
        Assert.Equal(["interrupted", "succeeded"], history.Select(a => a.Outcome));
        Assert.StartsWith("interrupted: ", history[0].Error);
        Assert.Equal(1, JobOf(after, "second").Attempts);
        Assert.Equal(1, JobOf(after, "third").Attempts);
    }

    [Fact]
    public async Task Only_jobs_that_were_sent_are_touched_by_recovery_finished_ones_stay_as_they_were()
    {
        using var directory = new TempDirectory(create: false);

        await using (var before = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            _ = before.Services;
            TestDb.SeedPrinter(before, "p1");
            TestDb.SeedJob(before, "done", "p1", "printed", attempts: 1);
            TestDb.SeedJob(before, "dead", "p1", "failed", attempts: 6);
            TestDb.SeedJob(before, "gone", "p1", "cancelled");
            TestDb.SeedJob(before, "stuck", "p1", "sent", attempts: 3);
        }

        await using var after = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath);
        _ = after.Services;

        Assert.Equal("printed", StatusOf(after, "done"));
        Assert.Equal("failed", StatusOf(after, "dead"));
        Assert.Equal("cancelled", StatusOf(after, "gone"));
        Assert.Equal("queued", StatusOf(after, "stuck"));
        Assert.Empty(History(after, "done"));
        Assert.Empty(History(after, "dead"));
        Assert.Equal(["interrupted"], History(after, "stuck").Select(a => a.Outcome));
        Assert.Equal(3, History(after, "stuck").Single().N);   // recorded against the attempt that was in progress
        Assert.Equal(3, JobOf(after, "stuck").Attempts);
    }

    [Fact]
    public void Recovery_is_idempotent_and_reports_how_many_it_put_back()
    {
        using var fixture = new LaneFixture();
        fixture.AddPrinter("p1");
        fixture.Submit("a");
        fixture.Submit("b");
        fixture.Sql("UPDATE jobs SET status = 'sent', attempts = 1;");

        var first = fixture.Jobs.RecoverInterrupted();
        var second = fixture.Jobs.RecoverInterrupted();

        Assert.Equal(2, first);
        Assert.Equal(0, second);
        Assert.Single(fixture.History("a"));
        Assert.Single(fixture.History("b"));
    }

    [Fact]
    public async Task A_fresh_store_built_directly_does_not_run_recovery()
    {
        // Recovery lives in the DI factory of the service's store, so a test (or anything else) that constructs a
        // JobStore to look at the database cannot change what it is looking at.
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        TestDb.SeedPrinter(factory, "p1");
        TestDb.SeedJob(factory, "j1", "p1", "sent", attempts: 1);

        _ = new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions());

        Assert.Equal("sent", StatusOf(factory, "j1"));
    }

    [Fact]
    public async Task The_local_commands_never_recover_anything()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        _ = factory.Services;
        TestDb.SeedPrinter(factory, "p1");
        TestDb.SeedJob(factory, "j1", "p1", "sent", attempts: 1);
        using var stdout = new StringWriter();
        using var stderr = new StringWriter();
        var options = new PrintAgentOptions { DataDirectory = factory.DataDirectory };

        AdminCli.Run(["pair-code"], options, stdout, stderr, TimeProvider.System);
        AdminCli.Run(["unpair"], options, stdout, stderr, TimeProvider.System);

        // A running service may be mid-delivery of exactly this job; a verb run beside it must not re-queue it.
        Assert.Equal("sent", StatusOf(factory, "j1"));
        Assert.Empty(History(factory, "j1"));
    }

    // Simulation 2: stop a host mid-delivery, start another on the same directory

    [Fact]
    public async Task A_host_stopped_mid_delivery_leaves_the_job_sent_with_no_outcome_and_the_rest_queued()
    {
        using var directory = new TempDirectory(create: false);

        await using (var first = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath))
        {
            var client = (await Paired.PairAsync(first)).Client;
            TestDb.SeedPrinter(first, "p1");
            first.Transports.Hangs("p1");
            await Jobs.Submit(client, Jobs.Body("j1"));
            await Jobs.Submit(client, Jobs.Body("j2"));
            await Eventually.True(() => first.Transports.AttemptsFor("p1") == 1, "the first delivery to hang");
        }   // stopping the host cancels the delivery

        // After the stop, before any new host: the job is exactly as the stop left it. Read it without a host, so no
        // recovery can have run.
        var store = new JobStore(new AgentDatabase(directory.FullPath), TimeProvider.System, new PrintAgentOptions());
        var stopped = store.Get("j1")!;
        Assert.Equal("sent", stopped.Status);
        Assert.Equal(1, stopped.Attempts);
        Assert.Empty(store.History(stopped.Seq));
        Assert.Equal("queued", store.Get("j2")!.Status);
    }

    [Fact]
    public async Task The_stopped_hosts_leftovers_are_delivered_by_the_next_host_in_order()
    {
        using var directory = new TempDirectory(create: false);

        await using (var first = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath))
        {
            var client = (await Paired.PairAsync(first)).Client;
            TestDb.SeedPrinter(first, "p1");
            first.Transports.Hangs("p1");
            await Jobs.Submit(client, Jobs.Body("j1"));
            await Jobs.Submit(client, Jobs.Body("j2"));
            await Eventually.True(() => first.Transports.AttemptsFor("p1") == 1, "the first delivery to hang");
        }

        await using var second = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath);
        _ = second.Services;
        await Eventually.True(() => StatusOf(second, "j1") == "printed" && StatusOf(second, "j2") == "printed", "both jobs to print");

        Assert.Equal(["j1", "j2"], second.Transports.Delivered.Select(d => d.DocumentName));
        Assert.Equal(["interrupted", "succeeded"], History(second, "j1").Select(a => a.Outcome));
        Assert.Equal(2, JobOf(second, "j1").Attempts);
        Assert.Equal(["succeeded"], History(second, "j2").Select(a => a.Outcome));
    }

    [Fact]
    public async Task A_second_agent_on_a_directory_that_is_in_use_refuses_to_start_and_leaves_a_sent_job_alone()
    {
        using var directory = new TempDirectory(create: false);
        await using var first = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath);
        var client = (await Paired.PairAsync(first)).Client;
        TestDb.SeedPrinter(first, "p1");
        first.Transports.Hangs("p1");
        await Jobs.Submit(client, Jobs.Body("j1"));
        await Eventually.True(() => StatusOf(first, "j1") == "sent" && first.Transports.AttemptsFor("p1") == 1, "the job to be in flight");

        await using var second = new AgentFactory(IPAddress.Loopback).WithDelivery().UseDataDirectory(directory.FullPath);
        var failure = Record.Exception(() => _ = second.Services);

        Assert.NotNull(failure);
        Assert.Contains("InstanceAlreadyRunningException", failure.ToString());
        // The refused instance must not have re-queued a job the first one is printing.
        Assert.Equal("sent", StatusOf(first, "j1"));
        Assert.Empty(History(first, "j1"));
        Assert.Equal(1, first.Transports.AttemptsFor("p1"));
    }
}
