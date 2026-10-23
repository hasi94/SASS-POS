using System.Net;
using System.Text.Json;
using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>AC-26 (manual retry) and AC-27 (cancel).</summary>
public class JobControlTests
{
    private static readonly DeliveryFailure Refused = new("connect_refused", "192.168.1.50:9100 refused the connection.", PrinterStatus.Offline);

    private static async Task<(AgentFactory Factory, HttpClient Client)> Host(bool delivery = false, Action<AgentFactory>? configure = null)
    {
        var factory = new AgentFactory(IPAddress.Loopback);

        if (delivery)
        {
            factory.WithDelivery();
        }

        configure?.Invoke(factory);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");

        return (factory, client);
    }

    private static string StatusOf(AgentFactory factory, string id)
    {
        using var connection = TestDb.Open(factory);
        using var command = connection.Command("SELECT status FROM jobs WHERE id = $id;", ("$id", id));

        return (string)command.ExecuteScalar()!;
    }

    // Retry (AC-26)

    [Fact]
    public async Task Retrying_a_failed_job_queues_it_again_keeping_its_attempts_and_history()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", "failed", attempts: 6);
        TestDb.Execute(
            factory,
            """
            UPDATE jobs SET last_error = 'connect_refused: x', finished_at = 5000 WHERE id = 'j1';
            INSERT INTO job_attempts (job_seq, n, at, outcome, error) VALUES (1, 6, 4000, 'failed', 'connect_refused: x');
            """);

        var response = await client.PostAsync("/v1/jobs/j1/retry", content: null);
        var job = await Jobs.Json(response);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Equal("queued", job.GetProperty("status").GetString());
        Assert.Equal(6, job.GetProperty("attempts").GetInt32());
        Assert.Equal(JsonValueKind.Null, job.GetProperty("next_attempt_at").ValueKind);
        Assert.Single(job.GetProperty("history").EnumerateArray());
        Assert.Equal(0, TestDb.Count(factory, "SELECT COUNT(*) FROM jobs WHERE finished_at IS NOT NULL;"));
        Assert.Equal(6, TestDb.Count(factory, "SELECT round_start FROM jobs WHERE id = 'j1';"));
    }

    [Fact]
    public async Task A_retried_job_gets_six_more_attempts_with_the_delays_starting_again_and_all_history_kept()
    {
        using var fixture = new LaneFixture();
        fixture.AddPrinter("p1");
        fixture.Submit("j1");
        fixture.Transport.AlwaysFails("p1", Refused);

        async Task RunRound()
        {
            for (var i = 0; i < 6; i++)
            {
                await fixture.Step("p1");
                fixture.Time.Advance(TimeSpan.FromSeconds(300));
            }
        }

        await RunRound();
        Assert.Equal("failed", fixture.JobById("j1").Status);

        var (outcome, _) = fixture.Jobs.Retry("j1");
        Assert.Equal(JobStore.ControlOutcome.Done, outcome);
        var firstAfterRetry = await fixture.Step("p1");
        var waiting = await fixture.Step("p1");

        Assert.Equal(LaneState.Progressed, firstAfterRetry.State);
        Assert.Equal(TimeSpan.FromSeconds(2), waiting.Wait);   // the delays start again, not at 300 s
        fixture.Time.Advance(TimeSpan.FromSeconds(2));

        for (var i = 0; i < 4; i++)
        {
            await fixture.Step("p1");
            fixture.Time.Advance(TimeSpan.FromSeconds(300));
        }

        await fixture.Step("p1");
        var job = fixture.JobById("j1");
        Assert.Equal("failed", job.Status);
        Assert.Equal(12, job.Attempts);
        Assert.Equal(12, fixture.History("j1").Count);
        Assert.Equal(12, fixture.Transport.AttemptsFor("p1"));
        Assert.Equal(LaneState.Idle, (await fixture.Step("p1")).State);   // and no thirteenth
    }

    [Fact]
    public async Task A_retried_job_that_then_succeeds_prints_and_records_the_success_after_the_old_failures()
    {
        using var fixture = new LaneFixture(new PrintAgentOptions { MaxAttempts = 1 });
        fixture.AddPrinter("p1");
        fixture.Submit("j1");
        fixture.Transport.Behave("p1", (n, _) => n == 1 ? Task.FromException(Refused) : Task.CompletedTask);
        await fixture.Step("p1");

        fixture.Jobs.Retry("j1");
        await fixture.Step("p1");

        Assert.Equal("printed", fixture.JobById("j1").Status);
        Assert.Equal(["failed", "succeeded"], fixture.History("j1").Select(a => a.Outcome));
        Assert.Equal(2, fixture.JobById("j1").Attempts);
    }

    [Theory]
    [InlineData("queued")]
    [InlineData("sent")]
    [InlineData("printed")]
    [InlineData("cancelled")]
    public async Task Retrying_a_job_that_is_not_failed_is_409_invalid_state_and_changes_nothing(string status)
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", status, attempts: 1);
        var before = await Jobs.GetJob(client, "j1");

        var response = await client.PostAsync("/v1/jobs/j1/retry", content: null);

        Assert.Equal(HttpStatusCode.Conflict, response.StatusCode);
        Assert.Equal("invalid_state", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(before.ToString(), (await Jobs.GetJob(client, "j1")).ToString());
    }

    [Fact]
    public async Task Retrying_a_failed_job_whose_content_was_purged_is_409_because_there_is_nothing_to_print()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", "failed", attempts: 6);
        TestDb.Execute(factory, "UPDATE jobs SET content = NULL WHERE id = 'j1';");

        var response = await client.PostAsync("/v1/jobs/j1/retry", content: null);

        Assert.Equal(HttpStatusCode.Conflict, response.StatusCode);
        Assert.Equal("failed", StatusOf(factory, "j1"));
    }

    [Fact]
    public async Task Retrying_goes_through_to_the_lane_and_the_job_prints_without_anything_else()
    {
        var (factory, client) = await Host(delivery: true);
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", "failed", attempts: 6);

        var response = await client.PostAsync("/v1/jobs/j1/retry", content: null);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        await Eventually.True(() => StatusOf(factory, "j1") == "printed", "the retried job to print");
    }

    // Cancel (AC-27)

    [Fact]
    public async Task Cancelling_a_queued_job_is_200_cancelled_and_it_is_never_delivered()
    {
        var (factory, client) = await Host(delivery: true);
        await using var host = factory;
        factory.Transports.Hangs("p1");
        await Jobs.Submit(client, Jobs.Body("head"));
        await Eventually.True(() => factory.Transports.AttemptsFor("p1") == 1, "the head to be in flight");
        await Jobs.Submit(client, Jobs.Body("behind"));

        var response = await client.PostAsync("/v1/jobs/behind/cancel", content: null);
        var job = await Jobs.Json(response);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Equal("cancelled", job.GetProperty("status").GetString());
        Assert.Equal(0, job.GetProperty("attempts").GetInt32());
        Assert.NotEqual(0, TestDb.Count(factory, "SELECT finished_at FROM jobs WHERE id = 'behind';"));
        // The head is still in flight and the cancelled job behind it was never offered to the transport.
        Assert.Equal(["head"], factory.Transports.Attempts.Select(a => a.DocumentName));
    }

    [Fact]
    public async Task A_job_waiting_out_a_retry_delay_can_be_cancelled_and_is_then_never_tried_again()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        var (factory, client) = await Host(delivery: true, f => f.UseTimeProvider(clock));
        await using var host = factory;
        factory.Transports.AlwaysFails("p1", Refused);
        await Jobs.Submit(client, Jobs.Body("j1"));
        await Eventually.True(() => TestDb.Count(factory, "SELECT COUNT(*) FROM job_attempts;") == 1 && StatusOf(factory, "j1") == "queued", "the first attempt to fail and the job to wait");

        var response = await client.PostAsync("/v1/jobs/j1/cancel", content: null);
        for (var i = 0; i < 20; i++)
        {
            clock.Advance(TimeSpan.FromSeconds(300));
            await Task.Delay(10);   // give a lane that wrongly woke a moment to act; there is nothing to wait for
        }

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Equal("cancelled", StatusOf(factory, "j1"));
        Assert.Equal(1, factory.Transports.AttemptsFor("p1"));
    }

    [Fact]
    public async Task Cancelling_the_job_a_lane_is_waiting_on_lets_the_next_job_through_at_once()
    {
        var clock = new FakeTimeProvider(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));
        var (factory, client) = await Host(delivery: true, f => f.UseTimeProvider(clock));
        await using var host = factory;
        factory.Transports.FailsTimes("p1", 1, Refused);
        await Jobs.Submit(client, Jobs.Body("first"));
        await Eventually.True(() => TestDb.Count(factory, "SELECT COUNT(*) FROM job_attempts;") == 1 && StatusOf(factory, "first") == "queued", "the first job to fail and wait");
        await Jobs.Submit(client, Jobs.Body("second"));

        await client.PostAsync("/v1/jobs/first/cancel", content: null);

        // No clock advance: the lane is woken by the cancel, not by the delay running out.
        await Eventually.True(() => StatusOf(factory, "second") == "printed", "the second job to print without the delay elapsing");
        Assert.Equal("cancelled", StatusOf(factory, "first"));
    }

    [Theory]
    [InlineData("sent")]
    [InlineData("printed")]
    [InlineData("failed")]
    [InlineData("cancelled")]
    public async Task Cancelling_a_job_that_is_not_queued_is_409_invalid_state_and_changes_nothing(string status)
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", status, attempts: 1);
        var before = await Jobs.GetJob(client, "j1");

        var response = await client.PostAsync("/v1/jobs/j1/cancel", content: null);

        Assert.Equal(HttpStatusCode.Conflict, response.StatusCode);
        Assert.Equal("invalid_state", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(before.ToString(), (await Jobs.GetJob(client, "j1")).ToString());
    }

    [Fact]
    public async Task Cancelling_twice_is_200_then_409()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));

        var first = await client.PostAsync("/v1/jobs/j1/cancel", content: null);
        var second = await client.PostAsync("/v1/jobs/j1/cancel", content: null);

        Assert.Equal(HttpStatusCode.OK, first.StatusCode);
        Assert.Equal(HttpStatusCode.Conflict, second.StatusCode);
    }

    [Fact]
    public async Task A_cancelled_job_frees_its_place_in_the_printers_limit_and_no_longer_blocks_deleting_the_printer()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        Assert.Equal(HttpStatusCode.Conflict, (await client.DeleteAsync("/v1/printers/p1")).StatusCode);

        await client.PostAsync("/v1/jobs/j1/cancel", content: null);

        Assert.Equal(HttpStatusCode.NoContent, (await client.DeleteAsync("/v1/printers/p1")).StatusCode);
    }

    // Both

    [Theory]
    [InlineData("retry")]
    [InlineData("cancel")]
    public async Task An_unknown_or_malformed_job_id_is_404_job_not_found(string action)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var unknown = await client.PostAsync($"/v1/jobs/nope/{action}", content: null);
        var malformed = await client.PostAsync($"/v1/jobs/a.b/{action}", content: null);

        Assert.Equal(HttpStatusCode.NotFound, unknown.StatusCode);
        Assert.Equal("job_not_found", await ApiAssert.ErrorCodeAsync(unknown));
        Assert.Equal("job_not_found", await ApiAssert.ErrorCodeAsync(malformed));
    }

    [Theory]
    [InlineData("retry")]
    [InlineData("cancel")]
    public async Task The_control_routes_need_the_token_and_use_post_only(string action)
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedJob(factory, "j1", "p1", "queued");

        var anonymous = await factory.CreateClient().PostAsync($"/v1/jobs/j1/{action}", content: null);
        var wrongMethod = await client.GetAsync($"/v1/jobs/j1/{action}");

        Assert.Equal(HttpStatusCode.Unauthorized, anonymous.StatusCode);
        Assert.Equal(HttpStatusCode.MethodNotAllowed, wrongMethod.StatusCode);
        Assert.Equal("queued", StatusOf(factory, "j1"));
    }

    [Fact]
    public async Task A_body_sent_with_retry_or_cancel_is_ignored()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        using var content = new StringContent("anything at all", System.Text.Encoding.UTF8, "text/plain");

        var response = await client.PostAsync("/v1/jobs/j1/cancel", content);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }
}
