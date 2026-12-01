using FlexiPOS.PrintAgent.Printers;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Rendering;
using FlexiPOS.PrintAgent.Tests.Support;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>AC-24 to AC-26, AC-28, AC-37, AC-38: what one lane does with a job, driven step by step on a fake clock.</summary>
public sealed class PrinterLaneTests : IDisposable
{
    private static readonly DeliveryFailure Refused = new("connect_refused", "192.168.1.50:9100 refused the connection.", PrinterStatus.Offline);

    private readonly LaneFixture _fixture = new();

    public void Dispose() => _fixture.Dispose();

    private static long Seconds(JobAttempt later, JobAttempt earlier) => (later.At - earlier.At) / 1000;

    // AC-24

    [Fact]
    public async Task A_working_transport_delivers_the_rendered_bytes_and_the_job_ends_printed_after_one_attempt()
    {
        _fixture.AddPrinter("p1");
        var content = Jobs.Doc("Thank you");
        _fixture.Submit("j1", content: content);
        string? statusDuringSend = null;
        _fixture.Transport.Behave("p1", (_, _) =>
        {
            statusDuringSend = _fixture.JobById("j1").Status;
            return Task.CompletedTask;
        });

        var step = await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        Assert.Equal(LaneState.Progressed, step.State);
        Assert.Equal("sent", statusDuringSend);
        Assert.Equal("printed", job.Status);
        Assert.Equal(1, job.Attempts);
        Assert.NotNull(job.PrintedAt);
        Assert.Equal(job.PrintedAt, job.FinishedAt);
        Assert.Null(job.LastError);
        Assert.Null(job.NextAttemptAt);
        var delivery = Assert.Single(_fixture.Transport.Delivered);
        Assert.Equal("j1", delivery.DocumentName);   // the document is named after the job id
        Assert.Equal("p1", delivery.PrinterId);
        Assert.Equal(ExpectedRender(content, 42, 1), delivery.Bytes);
        var attempt = Assert.Single(_fixture.History("j1"));
        Assert.Equal((1, "succeeded", (string?)null), (attempt.N, attempt.Outcome, attempt.Error));
    }

    private static byte[] ExpectedRender(System.Text.Json.Nodes.JsonNode content, int width, int copies)
    {
        using var document = System.Text.Json.JsonDocument.Parse(content.ToJsonString());
        var errors = new List<FlexiPOS.PrintAgent.Http.ValidationError>();
        var parsed = ContentParser.Parse(document.RootElement, "content", errors)!;

        return EscPosRenderer.RenderJob(parsed, width, copies);
    }

    [Fact]
    public async Task With_nothing_queued_the_lane_is_idle_and_touches_nothing()
    {
        _fixture.AddPrinter("p1");

        var step = await _fixture.Step("p1");

        Assert.Equal(LaneState.Idle, step.State);
        Assert.Empty(_fixture.Transport.Attempts);
    }

    [Fact]
    public async Task The_lane_renders_for_the_printers_current_width_at_delivery_time()
    {
        _fixture.AddPrinter("p1", charsPerLine: 42);
        var content = Jobs.Doc("Thank you");
        content["blocks"] = new System.Text.Json.Nodes.JsonArray(new System.Text.Json.Nodes.JsonObject { ["type"] = "rule" });
        _fixture.Submit("j1", content: content);
        // The printer's width is corrected after the job was accepted; the job prints at the corrected width.
        _fixture.Sql("UPDATE printers SET chars_per_line = 32, paper_width_mm = 58 WHERE id = 'p1';");

        await _fixture.Step("p1");

        var bytes = Assert.Single(_fixture.Transport.Delivered).Bytes;
        Assert.Equal(32, bytes.Count(b => b == (byte)'-'));
    }

    [Fact]
    public async Task A_successful_delivery_makes_the_printer_online_and_a_failed_one_offline_with_the_error()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("a");
        _fixture.Submit("b");
        _fixture.Transport.FailsTimes("p1", 1, Refused);

        await _fixture.Step("p1");
        var afterFailure = _fixture.Printers.Get("p1")!;
        _fixture.Time.Advance(TimeSpan.FromSeconds(2));
        await _fixture.Step("p1");
        var afterSuccess = _fixture.Printers.Get("p1")!;

        Assert.Equal("offline", afterFailure.Status);
        Assert.StartsWith("connect_refused: ", afterFailure.LastError);
        Assert.Equal("online", afterSuccess.Status);
        Assert.Null(afterSuccess.LastError);
        Assert.NotNull(afterSuccess.LastSeenAt);
    }

    // AC-37, AC-38

    [Theory]
    [InlineData(1)]
    [InlineData(3)]
    [InlineData(10)]
    public async Task Copies_are_one_write_of_the_document_repeated_each_with_its_own_cut(int copies)
    {
        _fixture.AddPrinter("p1");
        var content = Jobs.Doc("Thank you");
        _fixture.Submit("j1", copies: copies, content: content);

        await _fixture.Step("p1");

        var single = ExpectedRender(content, 42, 1);
        var write = Assert.Single(_fixture.Transport.Attempts);   // one transport write, not one per copy
        Assert.Equal(single.Length * copies, write.Bytes.Length);
        Assert.Equal(ExpectedRender(content, 42, copies), write.Bytes);
        Assert.Equal(copies, CountCuts(write.Bytes));
    }

    private static int CountCuts(byte[] bytes)
    {
        var count = 0;

        for (var i = 0; i + 3 < bytes.Length; i++)
        {
            if (bytes[i] == 0x1D && bytes[i + 1] == 0x56 && bytes[i + 2] == 0x42 && bytes[i + 3] == 0x00)
            {
                count++;
            }
        }

        return count;
    }

    [Theory]
    [InlineData(1)]
    [InlineData(4)]
    public async Task Raw_content_reaches_the_transport_exactly_with_nothing_added(int copies)
    {
        _fixture.AddPrinter("p1");
        byte[] raw = [0x1B, 0x40, 0x00, 0xFF, 0x0A, 0x1D, 0x56, 0x00, 0x80];
        _fixture.Submit("j1", copies: copies, content: Jobs.Raw(raw));

        await _fixture.Step("p1");

        var write = Assert.Single(_fixture.Transport.Attempts);
        Assert.Equal(Enumerable.Repeat(raw, copies).SelectMany(part => part).ToArray(), write.Bytes);
    }

    // AC-25

    [Fact]
    public async Task A_transport_that_fails_four_times_is_retried_after_2_5_15_and_60_seconds_and_then_prints_on_the_fifth_attempt()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.FailsTimes("p1", 4, Refused);
        var expectedWaits = new[] { 2, 5, 15, 60 };

        foreach (var wait in expectedWaits)
        {
            var step = await _fixture.Step("p1");
            Assert.Equal(LaneState.Progressed, step.State);

            var waiting = await _fixture.Step("p1");
            Assert.Equal(LaneState.Waiting, waiting.State);
            Assert.Equal(TimeSpan.FromSeconds(wait), waiting.Wait);
            Assert.Equal("queued", _fixture.JobById("j1").Status);

            _fixture.Time.Advance(TimeSpan.FromSeconds(wait));
        }

        await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        var history = _fixture.History("j1");
        Assert.Equal("printed", job.Status);
        Assert.Equal(5, job.Attempts);
        Assert.Equal(5, history.Count);
        Assert.Equal(["failed", "failed", "failed", "failed", "succeeded"], history.Select(a => a.Outcome));
        Assert.Equal([2L, 5L, 15L, 60L], history.Zip(history.Skip(1), (earlier, later) => Seconds(later, earlier)));
        Assert.All(history.Take(4), attempt => Assert.StartsWith("connect_refused: ", attempt.Error));
        Assert.Null(history[4].Error);
        Assert.Equal(5, _fixture.Transport.AttemptsFor("p1"));
    }

    [Fact]
    public async Task The_lane_does_not_try_again_before_the_delay_has_passed()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.AlwaysFails("p1", Refused);
        await _fixture.Step("p1");

        _fixture.Time.Advance(TimeSpan.FromMilliseconds(1999));
        var early = await _fixture.Step("p1");
        Assert.Equal(LaneState.Waiting, early.State);
        Assert.Equal(TimeSpan.FromMilliseconds(1), early.Wait);
        Assert.Equal(1, _fixture.Transport.AttemptsFor("p1"));

        _fixture.Time.Advance(TimeSpan.FromMilliseconds(1));
        await _fixture.Step("p1");
        Assert.Equal(2, _fixture.Transport.AttemptsFor("p1"));
    }

    [Fact]
    public async Task A_waiting_job_shows_its_next_attempt_time_and_last_error()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.AlwaysFails("p1", Refused);

        await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        Assert.Equal("queued", job.Status);
        Assert.Equal(_fixture.Time.GetUtcNow().ToUnixTimeMilliseconds() + 2000, job.NextAttemptAt);
        Assert.StartsWith("connect_refused: ", job.LastError);
        Assert.Null(job.FinishedAt);
    }

    // AC-26 (automatic part)

    [Fact]
    public async Task A_transport_that_always_fails_ends_failed_after_six_attempts_with_no_seventh_ever()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.AlwaysFails("p1", Refused);

        for (var attempt = 1; attempt <= 6; attempt++)
        {
            await _fixture.Step("p1");
            _fixture.Time.Advance(TimeSpan.FromSeconds(300));
        }

        var job = _fixture.JobById("j1");
        Assert.Equal("failed", job.Status);
        Assert.Equal(6, job.Attempts);
        Assert.StartsWith("connect_refused: ", job.LastError);
        Assert.NotNull(job.FinishedAt);
        Assert.Null(job.NextAttemptAt);
        Assert.Null(job.PrintedAt);

        _fixture.Time.Advance(TimeSpan.FromHours(1));
        var after = await _fixture.Step("p1");

        Assert.Equal(LaneState.Idle, after.State);
        Assert.Equal(6, _fixture.Transport.AttemptsFor("p1"));
        Assert.Equal(6, _fixture.History("j1").Count);
    }

    [Fact]
    public async Task The_waits_between_the_six_attempts_are_2_5_15_60_and_300_seconds()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.AlwaysFails("p1", Refused);
        var waits = new List<TimeSpan>();

        for (var attempt = 1; attempt <= 5; attempt++)
        {
            await _fixture.Step("p1");
            var waiting = await _fixture.Step("p1");
            waits.Add(waiting.Wait);
            _fixture.Time.Advance(waiting.Wait);
        }

        Assert.Equal([2, 5, 15, 60, 300], waits.Select(wait => (int)wait.TotalSeconds));
    }

    [Fact]
    public async Task The_delays_and_the_attempt_limit_are_settings_and_the_last_delay_repeats()
    {
        using var fixture = new LaneFixture(new PrintAgentOptions { RetryDelaysSeconds = [2, 5], MaxAttempts = 4 });
        fixture.AddPrinter("p1");
        fixture.Submit("j1");
        fixture.Transport.AlwaysFails("p1", Refused);
        var waits = new List<int>();

        for (var attempt = 1; attempt <= 3; attempt++)
        {
            await fixture.Step("p1");
            var waiting = await fixture.Step("p1");
            waits.Add((int)waiting.Wait.TotalSeconds);
            fixture.Time.Advance(waiting.Wait);
        }

        await fixture.Step("p1");

        Assert.Equal([2, 5, 5], waits);
        Assert.Equal("failed", fixture.JobById("j1").Status);
        Assert.Equal(4, fixture.JobById("j1").Attempts);
    }

    // AC-28

    [Fact]
    public async Task Three_jobs_to_one_printer_are_delivered_in_submission_order()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("first");
        _fixture.Submit("second");
        _fixture.Submit("third");

        for (var i = 0; i < 3; i++)
        {
            await _fixture.Step("p1");
        }

        Assert.Equal(["first", "second", "third"], _fixture.Transport.Delivered.Select(d => d.DocumentName));
        Assert.Equal(LaneState.Idle, (await _fixture.Step("p1")).State);
    }

    [Fact]
    public async Task A_job_waiting_out_a_retry_delay_holds_back_later_jobs_for_the_same_printer()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("first");
        _fixture.Submit("second");
        _fixture.Transport.FailsTimes("p1", 1, Refused);

        await _fixture.Step("p1");                       // first fails
        var blocked = await _fixture.Step("p1");         // first is waiting; second must not overtake it

        Assert.Equal(LaneState.Waiting, blocked.State);
        Assert.Equal(["first"], _fixture.Transport.Attempts.Select(a => a.DocumentName));

        _fixture.Time.Advance(TimeSpan.FromSeconds(2));
        await _fixture.Step("p1");
        await _fixture.Step("p1");

        Assert.Equal(["first", "second"], _fixture.Transport.Delivered.Select(d => d.DocumentName));
    }

    [Fact]
    public async Task A_printer_in_backoff_never_delays_another_printer()
    {
        _fixture.AddPrinter("a");
        _fixture.AddPrinter("b");
        _fixture.Submit("a1", "a");
        _fixture.Submit("b1", "b");
        _fixture.Submit("b2", "b");
        _fixture.Transport.AlwaysFails("a", Refused);

        await _fixture.Step("a");
        var aWaiting = await _fixture.Step("a");
        await _fixture.Step("b");
        await _fixture.Step("b");

        Assert.Equal(LaneState.Waiting, aWaiting.State);
        Assert.Equal(["b1", "b2"], _fixture.Transport.DeliveredTo("b").Select(d => d.DocumentName));
        Assert.Equal("queued", _fixture.JobById("a1").Status);
    }

    [Fact]
    public async Task A_failed_head_no_longer_holds_back_the_next_job_for_its_own_printer()
    {
        using var fixture = new LaneFixture(new PrintAgentOptions { MaxAttempts = 1 });
        fixture.AddPrinter("p1");
        fixture.Submit("doomed");
        fixture.Submit("next");
        fixture.Transport.Behave("p1", (_, _) => Task.FromException(Refused));

        await fixture.Step("p1");
        Assert.Equal("failed", fixture.JobById("doomed").Status);
        fixture.Transport.Succeeds("p1");

        var step = await fixture.Step("p1");

        Assert.Equal(LaneState.Progressed, step.State);
        Assert.Equal("printed", fixture.JobById("next").Status);
    }

    [Fact]
    public async Task A_cancelled_head_is_skipped_not_waited_for()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("cancelled");
        _fixture.Submit("next");
        _fixture.Sql("UPDATE jobs SET status = 'cancelled' WHERE id = 'cancelled';");

        await _fixture.Step("p1");

        Assert.Equal(["next"], _fixture.Transport.Delivered.Select(d => d.DocumentName));
        Assert.Equal("cancelled", _fixture.JobById("cancelled").Status);
        Assert.Equal(0, _fixture.JobById("cancelled").Attempts);
    }

    [Fact]
    public void A_job_cancelled_between_being_looked_at_and_being_claimed_is_never_delivered()
    {
        _fixture.AddPrinter("p1");
        var job = _fixture.Submit("j1");
        _fixture.Sql("UPDATE jobs SET status = 'cancelled' WHERE id = 'j1';");

        var claimed = _fixture.Jobs.Claim(job.Seq);

        Assert.False(claimed);
        Assert.Equal("cancelled", _fixture.JobById("j1").Status);
        Assert.Equal(0, _fixture.JobById("j1").Attempts);
    }

    [Fact]
    public void Only_one_claim_can_win_a_job()
    {
        _fixture.AddPrinter("p1");
        var job = _fixture.Submit("j1");

        var first = _fixture.Jobs.Claim(job.Seq);
        var second = _fixture.Jobs.Claim(job.Seq);

        Assert.True(first);
        Assert.False(second);
        Assert.Equal(1, _fixture.JobById("j1").Attempts);
    }

    // Robustness

    [Fact]
    public async Task A_job_left_sent_by_an_earlier_error_is_put_back_by_the_lane_and_then_delivered()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Sql("UPDATE jobs SET status = 'sent', attempts = 1 WHERE id = 'j1';");

        var first = await _fixture.Step("p1");
        Assert.Equal(LaneState.Progressed, first.State);
        Assert.Equal("queued", _fixture.JobById("j1").Status);

        await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        Assert.Equal("printed", job.Status);
        Assert.Equal(2, job.Attempts);
        Assert.Equal(["interrupted", "succeeded"], _fixture.History("j1").Select(a => a.Outcome));
    }

    [Fact]
    public async Task A_transport_that_throws_something_unexpected_fails_the_attempt_and_the_message_is_not_kept()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1", content: Jobs.Doc("Receipt text"));
        _fixture.Transport.Behave("p1", (_, _) => throw new InvalidOperationException("SECRET-MARKER-91 Receipt text"));

        await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        Assert.Equal("queued", job.Status);
        Assert.StartsWith("io_error: ", job.LastError);
        Assert.DoesNotContain("SECRET-MARKER", job.LastError);
        Assert.DoesNotContain("SECRET-MARKER", _fixture.History("j1").Single().Error);
    }

    [Fact]
    public async Task A_job_whose_printer_was_removed_fails_its_attempt_instead_of_hanging()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Sql("DELETE FROM printers WHERE id = 'p1';");

        await _fixture.Step("p1");

        var job = _fixture.JobById("j1");
        Assert.Equal("queued", job.Status);
        Assert.Contains("no longer registered", job.LastError);
        Assert.Empty(_fixture.Transport.Attempts);
    }

    [Fact]
    public async Task A_job_whose_content_has_gone_fails_its_attempt_instead_of_printing_nothing()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Sql("UPDATE jobs SET content = NULL WHERE id = 'j1';");

        await _fixture.Step("p1");

        Assert.Contains("content is no longer stored", _fixture.JobById("j1").LastError);
        Assert.Empty(_fixture.Transport.Attempts);
    }

    [Fact]
    public async Task The_lane_holds_the_printers_gate_while_it_sends_so_a_probe_cannot_open_a_second_connection()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        bool? probed = null;
        _fixture.Transport.Behave("p1", async (_, ct) =>
        {
            probed = await _fixture.Health.ProbeAsync("p1", ct);
        });

        await _fixture.Step("p1");

        Assert.False(probed);   // the gate was held
        Assert.Equal(0, _fixture.Transport.ProbesFor("p1"));
        Assert.True(await _fixture.Health.ProbeAsync("p1", CancellationToken.None));   // and released afterwards
    }

    [Fact]
    public async Task Cancelling_the_lane_mid_delivery_leaves_the_job_sent_with_no_outcome()
    {
        _fixture.AddPrinter("p1");
        _fixture.Submit("j1");
        _fixture.Transport.Hangs("p1");
        using var stop = new CancellationTokenSource();
        var running = _fixture.Lane("p1").RunAsync(stop.Token);
        await Eventually.True(() => _fixture.Transport.AttemptsFor("p1") == 1, "the delivery to start");

        await stop.CancelAsync();
        await running.WaitAsync(TimeSpan.FromSeconds(5));

        var job = _fixture.JobById("j1");
        Assert.Equal("sent", job.Status);
        Assert.Equal(1, job.Attempts);
        Assert.Empty(_fixture.History("j1"));
    }

    [Fact]
    public async Task A_running_lane_wakes_for_a_new_job_and_for_a_due_retry_without_any_polling()
    {
        _fixture.AddPrinter("p1");
        _fixture.Transport.FailsTimes("p1", 1, Refused);
        using var stop = new CancellationTokenSource();
        var lane = _fixture.Lane("p1");
        var running = lane.RunAsync(stop.Token);

        _fixture.Submit("j1");
        lane.Notify();
        await Eventually.True(() => _fixture.Transport.AttemptsFor("p1") == 1, "the first attempt after Notify");

        await Eventually.True(() => _fixture.JobById("j1").NextAttemptAt is not null, "the failure to be recorded");

        // Advance until it prints: a jump made before the lane has set its timer is simply missed, the next one is not.
        await Eventually.True(
            () =>
            {
                _fixture.Time.Advance(TimeSpan.FromSeconds(2));
                return _fixture.JobById("j1").Status == "printed";
            },
            "the retry once the clock reaches it");

        await stop.CancelAsync();
        await running.WaitAsync(TimeSpan.FromSeconds(5));
        Assert.Equal(2, _fixture.Transport.AttemptsFor("p1"));
    }
}
