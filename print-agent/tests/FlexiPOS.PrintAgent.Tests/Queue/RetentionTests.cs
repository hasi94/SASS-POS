using System.Net;
using System.Text;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging.Abstractions;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>AC-32: content goes 24 hours after a job finishes, the record and its history 30 days after.</summary>
public sealed class RetentionTests : IDisposable
{
    private readonly LaneFixture _fixture = new();

    public void Dispose() => _fixture.Dispose();

    private RetentionService Retention() =>
        new(_fixture.Jobs, _fixture.Options, _fixture.Time, NullLogger<RetentionService>.Instance);

    private async Task Print(string id, string text = "Thank you")
    {
        _fixture.Submit(id, content: Jobs.Doc(text));
        await _fixture.Step("p1");
        Assert.Equal("printed", _fixture.JobById(id).Status);
    }

    // content

    [Fact]
    public async Task Content_is_deleted_exactly_24_hours_after_the_job_finished_and_the_record_stays()
    {
        _fixture.AddPrinter("p1");
        await Print("j1");
        var retention = Retention();

        _fixture.Time.Advance(TimeSpan.FromHours(24) - TimeSpan.FromMilliseconds(1));
        var early = retention.RunOnce();
        Assert.Equal(new SweepResult(0, 0), early);
        Assert.True(_fixture.JobById("j1").HasContent);

        _fixture.Time.Advance(TimeSpan.FromMilliseconds(1));
        var onTime = retention.RunOnce();

        Assert.Equal(new SweepResult(1, 0), onTime);
        var job = _fixture.JobById("j1");
        Assert.False(job.HasContent);
        Assert.Equal("printed", job.Status);
        Assert.Single(_fixture.History("j1"));
        Assert.Null(_fixture.Jobs.GetContent(job.Seq));
    }

    [Fact]
    public async Task The_clock_that_counts_is_when_the_job_finished_not_when_it_was_submitted()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Time.Advance(TimeSpan.FromHours(30));   // waited a long time in the queue
        await _fixture.Step("p1");

        var sweep = Retention().RunOnce();

        Assert.Equal(new SweepResult(0, 0), sweep);
        Assert.True(_fixture.JobById("j1").HasContent);
    }

    [Theory]
    [InlineData("printed")]
    [InlineData("failed")]
    [InlineData("cancelled")]
    public void Every_finished_status_loses_its_content_after_24_hours(string status)
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Sql($"UPDATE jobs SET status = '{status}', finished_at = {_fixture.Time.GetUtcNow().ToUnixTimeMilliseconds()} WHERE id = 'j1';");

        _fixture.Time.Advance(TimeSpan.FromHours(24));
        Retention().RunOnce();

        Assert.False(_fixture.JobById("j1").HasContent);
        Assert.Equal(status, _fixture.JobById("j1").Status);
    }

    [Theory]
    [InlineData("queued")]
    [InlineData("sent")]
    public void A_job_that_is_still_waiting_or_in_flight_is_never_touched_however_old_it_is(string status)
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Sql($"UPDATE jobs SET status = '{status}', attempts = 1 WHERE id = 'j1';");

        _fixture.Time.Advance(TimeSpan.FromDays(400));
        var sweep = Retention().RunOnce();

        Assert.Equal(new SweepResult(0, 0), sweep);
        Assert.True(_fixture.JobById("j1").HasContent);
    }

    [Fact]
    public async Task Only_the_old_enough_jobs_lose_their_content()
    {
        _fixture.AddPrinter("p1");
        await Print("old");
        _fixture.Time.Advance(TimeSpan.FromHours(20));
        await Print("recent");
        _fixture.Time.Advance(TimeSpan.FromHours(5));   // old: 25 h, recent: 5 h

        Retention().RunOnce();

        Assert.False(_fixture.JobById("old").HasContent);
        Assert.True(_fixture.JobById("recent").HasContent);
    }

    [Fact]
    public async Task A_second_sweep_has_nothing_left_to_do()
    {
        _fixture.AddPrinter("p1");
        await Print("j1");
        _fixture.Time.Advance(TimeSpan.FromHours(25));
        var retention = Retention();

        retention.RunOnce();
        var again = retention.RunOnce();

        Assert.Equal(new SweepResult(0, 0), again);
    }

    [Fact]
    public async Task The_purged_text_is_gone_from_the_database_file_not_just_unlinked()
    {
        _fixture.AddPrinter("p1");
        await Print("j1", "MARKER-PURGE-8841 card ending 4242");
        Assert.True(FileHolds("MARKER-PURGE-8841"), "control: the text is in the file before the sweep");

        _fixture.Time.Advance(TimeSpan.FromHours(25));
        Retention().RunOnce();

        Assert.False(FileHolds("MARKER-PURGE-8841"), "the purged text is still in the database file");
    }

    private bool FileHolds(string text)
    {
        var needle = Encoding.UTF8.GetBytes(text);

        foreach (var file in Directory.EnumerateFiles(Path.GetDirectoryName(_fixture.Database.FilePath)!))
        {
            using var stream = new FileStream(file, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
            using var buffer = new MemoryStream();
            stream.CopyTo(buffer);

            if (buffer.ToArray().AsSpan().IndexOf(needle) >= 0)
            {
                return true;
            }
        }

        return false;
    }

    // records

    [Fact]
    public async Task Record_and_attempt_history_are_deleted_30_days_after_the_job_finished()
    {
        _fixture.AddPrinter("p1");
        _fixture.Transport.FailsTimes("p1", 1, new DeliveryFailure("connect_refused", "x", PrinterStatus.Offline));
        _fixture.Submit("j1");
        await _fixture.Step("p1");
        _fixture.Time.Advance(TimeSpan.FromSeconds(2));
        await _fixture.Step("p1");
        var retention = Retention();
        Assert.Equal(2, _fixture.History("j1").Count);

        // The job finished when the second attempt succeeded, 2 s in; count 30 days from there.
        _fixture.Time.Advance(TimeSpan.FromDays(30) - TimeSpan.FromMilliseconds(1));
        var early = retention.RunOnce();
        Assert.Equal(0, early.RecordsDeleted);
        Assert.NotNull(_fixture.Jobs.Get("j1"));

        _fixture.Time.Advance(TimeSpan.FromMilliseconds(1));
        var onTime = retention.RunOnce();

        Assert.Equal(1, onTime.RecordsDeleted);
        Assert.Null(_fixture.Jobs.Get("j1"));
        using var connection = _fixture.Database.Open();
        Assert.Equal(0, FlexiPOS.PrintAgent.Storage.SqliteExtensions.Scalar(connection, "SELECT COUNT(*) FROM job_attempts;"));
    }

    [Fact]
    public async Task One_sweep_after_a_long_gap_does_both_jobs()
    {
        _fixture.AddPrinter("p1");
        await Print("j1");
        _fixture.Time.Advance(TimeSpan.FromDays(60));

        var sweep = Retention().RunOnce();

        Assert.Null(_fixture.Jobs.Get("j1"));
        Assert.Equal(1, sweep.RecordsDeleted);
    }

    [Fact]
    public void The_two_periods_are_settings()
    {
        using var fixture = new LaneFixture(new PrintAgentOptions { ContentRetentionHours = 1, RecordRetentionDays = 2 });
        fixture.AddPrinter("p1");
        fixture.Submit("j1");
        fixture.Sql($"UPDATE jobs SET status = 'printed', finished_at = {fixture.Time.GetUtcNow().ToUnixTimeMilliseconds()} WHERE id = 'j1';");
        var retention = new RetentionService(fixture.Jobs, fixture.Options, fixture.Time, NullLogger<RetentionService>.Instance);

        fixture.Time.Advance(TimeSpan.FromHours(1));
        retention.RunOnce();
        Assert.False(fixture.JobById("j1").HasContent);

        fixture.Time.Advance(TimeSpan.FromHours(47));
        retention.RunOnce();
        Assert.Null(fixture.Jobs.Get("j1"));
    }

    // through the host

    [Fact]
    public async Task After_the_record_is_gone_the_same_job_id_is_a_new_job_and_is_accepted_with_202()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");
        await Jobs.Submit(client, Jobs.Body("j1"));
        TestDb.Execute(factory, $"UPDATE jobs SET status = 'printed', finished_at = {clock.GetUtcNow().ToUnixTimeMilliseconds()} WHERE id = 'j1';");
        var replayBefore = await Jobs.Submit(client, Jobs.Body("j1"));

        clock.Advance(TimeSpan.FromDays(30));
        // The hosted hourly sweep may get there first when the clock jumps; either way the record is gone.
        factory.Services.GetRequiredService<RetentionService>().RunOnce();
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs;"));
        var again = await Jobs.Submit(client, Jobs.Body("j1"));

        Assert.Equal(HttpStatusCode.OK, replayBefore.StatusCode);   // still idempotent while the record exists
        Assert.Equal(HttpStatusCode.Accepted, again.StatusCode);
        Assert.Equal("queued", (await Jobs.Json(again)).GetProperty("status").GetString());
    }

    [Fact]
    public async Task Retrying_a_failed_job_after_its_content_was_purged_is_409()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");
        await Jobs.Submit(client, Jobs.Body("j1"));
        TestDb.Execute(factory, $"UPDATE jobs SET status = 'failed', attempts = 6, finished_at = {clock.GetUtcNow().ToUnixTimeMilliseconds()} WHERE id = 'j1';");
        clock.Advance(TimeSpan.FromHours(24));

        factory.Services.GetRequiredService<RetentionService>().RunOnce();
        var retry = await client.PostAsync("/v1/jobs/j1/retry", content: null);

        Assert.Equal(HttpStatusCode.Conflict, retry.StatusCode);
        Assert.Equal("invalid_state", await ApiAssert.ErrorCodeAsync(retry));
        Assert.Equal("failed", (await Jobs.GetJob(client, "j1")).GetProperty("status").GetString());   // the record is still there
    }

    [Fact]
    public async Task The_sweep_runs_at_start_and_then_every_hour_on_the_injected_clock()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        await using var factory = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock);
        _ = factory.Services;
        await factory.Services.GetRequiredService<RetentionService>().Ready.WaitAsync(TimeSpan.FromSeconds(10));
        TestDb.SeedPrinter(factory, "p1");
        TestDb.SeedJob(factory, "j1", "p1", "printed");
        TestDb.Execute(factory, $"UPDATE jobs SET finished_at = {clock.GetUtcNow().AddHours(-25).ToUnixTimeMilliseconds()} WHERE id = 'j1';");

        clock.Advance(TimeSpan.FromMinutes(59));
        await Task.Delay(50);   // a negative check: nothing may happen before the hour
        Assert.Equal(1, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs WHERE content IS NOT NULL;"));

        clock.Advance(TimeSpan.FromMinutes(1));
        await Eventually.True(() => TestDb.Count(factory, "SELECT COUNT(*) FROM jobs WHERE content IS NOT NULL;") == 0, "the hourly sweep");
    }

    [Fact]
    public async Task A_sweep_at_start_up_clears_what_expired_while_the_agent_was_off()
    {
        using var directory = new TempDirectory(create: false);
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));

        await using (var before = new AgentFactory(IPAddress.Loopback).UseDataDirectory(directory.FullPath))
        {
            _ = before.Services;
            TestDb.SeedPrinter(before, "p1");
            TestDb.SeedJob(before, "j1", "p1", "printed");
            TestDb.Execute(before, $"UPDATE jobs SET finished_at = {clock.GetUtcNow().AddDays(-40).ToUnixTimeMilliseconds()} WHERE id = 'j1';");
        }

        await using var after = new AgentFactory(IPAddress.Loopback).UseTimeProvider(clock).UseDataDirectory(directory.FullPath);
        _ = after.Services;

        await Eventually.True(() => TestDb.Count(after, "SELECT COUNT(*) FROM jobs;") == 0, "the start-up sweep");
    }
}
