using System.Net;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using FlexiPOS.PrintAgent.Queue;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Queue;

/// <summary>AC-21, AC-23, AC-30: accepting a job, repeats of it, and the limits.</summary>
public class JobSubmissionTests
{
    private static async Task<(AgentFactory Factory, HttpClient Client)> Host(Action<AgentFactory>? configure = null)
    {
        var factory = new AgentFactory(IPAddress.Loopback);
        configure?.Invoke(factory);
        var client = (await Paired.PairAsync(factory)).Client;
        TestDb.SeedPrinter(factory, "p1");

        return (factory, client);
    }

    private static long JobCount(AgentFactory factory) => TestDb.Count(factory, "SELECT COUNT(*) FROM jobs;");

    // AC-21

    [Fact]
    public async Task A_valid_job_is_accepted_with_202_status_queued_and_nothing_printed_yet()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.Submit(client, Jobs.Body("01JB8Z7Q4M2R5T9V0W1X2Y3Z4A"));
        var job = await Jobs.Json(response);

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
        Assert.Equal("01JB8Z7Q4M2R5T9V0W1X2Y3Z4A", job.GetProperty("job_id").GetString());
        Assert.Equal("p1", job.GetProperty("printer_id").GetString());
        Assert.Equal("receipt", job.GetProperty("document_type").GetString());
        Assert.Equal(1, job.GetProperty("copies").GetInt32());
        Assert.Equal("queued", job.GetProperty("status").GetString());
        Assert.Equal(0, job.GetProperty("attempts").GetInt32());
        Assert.Equal(JsonValueKind.Null, job.GetProperty("printed_at").ValueKind);
        Assert.Empty(job.GetProperty("history").EnumerateArray());
    }

    [Fact]
    public async Task The_job_is_committed_before_the_response_a_fresh_store_over_the_same_directory_sees_it()
    {
        // Proves: written and visible to another connection with no graceful shutdown. It cannot prove the operating
        // system flushed to the medium; that rests on synchronous=FULL (the pragma test in AgentDatabaseTests).
        var (factory, client) = await Host();
        await using var host = factory;
        var response = await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Doc("Remember me")));
        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);

        var fresh = new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions());
        var job = fresh.Get("j1");

        Assert.NotNull(job);
        Assert.Equal("queued", job.Status);
        Assert.True(job.HasContent);
        Assert.Contains("Remember me", Encoding.UTF8.GetString(fresh.GetContent(job.Seq)!));
    }

    [Fact]
    public async Task Raw_content_is_stored_as_the_decoded_bytes()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        byte[] bytes = [0x1B, 0x40, 0x00, 0xFF, 0x0A];

        await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Raw(bytes)));

        var store = new JobStore(new AgentDatabase(factory.DataDirectory), TimeProvider.System, new PrintAgentOptions());
        var job = store.Get("j1")!;
        Assert.Equal("raw", job.ContentFormat);
        Assert.Equal(bytes, store.GetContent(job.Seq));
    }

    [Fact]
    public async Task Copies_default_to_one_and_are_kept_when_given()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        await Jobs.Submit(client, Jobs.Body("a"));
        await Jobs.Submit(client, Jobs.Body("b", copies: 10));

        Assert.Equal(1, (await Jobs.GetJob(client, "a")).GetProperty("copies").GetInt32());
        Assert.Equal(10, (await Jobs.GetJob(client, "b")).GetProperty("copies").GetInt32());
    }

    [Theory]
    [InlineData("receipt")]
    [InlineData("kot")]
    [InlineData("bot")]
    [InlineData("drawer")]
    public async Task Each_document_type_is_accepted(string type)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.Submit(client, Jobs.Body("j1", documentType: type));

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
    }

    [Fact]
    public async Task A_drawer_job_made_of_only_a_drawer_block_is_accepted()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var content = new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray(new JsonObject { ["type"] = "drawer" }) };

        var response = await Jobs.Submit(client, Jobs.Body("j1", documentType: "drawer", content: content));

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
    }

    [Fact]
    public async Task Jobs_for_different_printers_are_independent_and_numbered_in_submission_order()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p2");

        await Jobs.Submit(client, Jobs.Body("a", "p1"));
        await Jobs.Submit(client, Jobs.Body("b", "p2"));
        await Jobs.Submit(client, Jobs.Body("c", "p1"));

        Assert.Equal(["a", "b", "c"], TestDbIds(factory));
    }

    private static List<string> TestDbIds(AgentFactory factory)
    {
        using var connection = TestDb.Open(factory);
        using var command = connection.Command("SELECT id FROM jobs ORDER BY seq;");
        using var reader = command.ExecuteReader();
        var ids = new List<string>();

        while (reader.Read())
        {
            ids.Add(reader.GetString(0));
        }

        return ids;
    }

    // AC-23

    [Fact]
    public async Task The_same_job_again_is_200_with_the_existing_job_and_stores_nothing_more()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var first = await Jobs.Submit(client, Jobs.Body("j1"));
        var seq = TestDb.Count(factory, "SELECT seq FROM jobs WHERE id = 'j1';");

        var again = await Jobs.Submit(client, Jobs.Body("j1"));

        Assert.Equal(HttpStatusCode.Accepted, first.StatusCode);
        Assert.Equal(HttpStatusCode.OK, again.StatusCode);
        Assert.Equal("j1", (await Jobs.Json(again)).GetProperty("job_id").GetString());
        Assert.Equal(1, JobCount(factory));
        Assert.Equal(seq, TestDb.Count(factory, "SELECT seq FROM jobs WHERE id = 'j1';"));
    }

    [Fact]
    public async Task A_replay_shows_the_job_as_it_is_now_not_as_it_was_submitted()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        TestDb.Execute(factory, "UPDATE jobs SET status = 'printed', attempts = 1, printed_at = 5000 WHERE id = 'j1';");

        var again = await Jobs.Json(await Jobs.Submit(client, Jobs.Body("j1")));

        Assert.Equal("printed", again.GetProperty("status").GetString());
        Assert.Equal(1, again.GetProperty("attempts").GetInt32());
    }

    public static TheoryData<string, string> Differences => new()
    {
        { "printer", """{"job_id":"j1","printer_id":"p2","document_type":"receipt","content":{"format":"document","blocks":[{"type":"text","text":"Thank you"},{"type":"cut"}]}}""" },
        { "document type", """{"job_id":"j1","printer_id":"p1","document_type":"kot","content":{"format":"document","blocks":[{"type":"text","text":"Thank you"},{"type":"cut"}]}}""" },
        { "copies", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","copies":2,"content":{"format":"document","blocks":[{"type":"text","text":"Thank you"},{"type":"cut"}]}}""" },
        { "text", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"document","blocks":[{"type":"text","text":"Thank You"},{"type":"cut"}]}}""" },
        { "bold", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"document","blocks":[{"type":"text","text":"Thank you","bold":true},{"type":"cut"}]}}""" },
        { "block order", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"document","blocks":[{"type":"cut"},{"type":"text","text":"Thank you"}]}}""" },
        { "extra block", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"document","blocks":[{"type":"text","text":"Thank you"},{"type":"cut"},{"type":"feed","lines":1}]}}""" },
        { "format", """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"raw","data_base64":"VGhhbmsgeW91"}}""" },
    };

    [Theory]
    [MemberData(nameof(Differences))]
    public async Task The_same_id_with_anything_different_is_409_and_the_original_is_untouched(string what, string json)
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p2");
        await Jobs.Submit(client, Jobs.Body("j1"));
        var before = await Jobs.GetJob(client, "j1");

        var conflict = await Jobs.SubmitRaw(client, json);
        var after = await Jobs.GetJob(client, "j1");

        Assert.True(conflict.StatusCode == HttpStatusCode.Conflict, $"{what} was not a conflict");
        Assert.Equal("job_id_conflict", await ApiAssert.ErrorCodeAsync(conflict));
        Assert.Equal(before.ToString(), after.ToString());
        Assert.Equal(1, JobCount(factory));
    }

    [Fact]
    public async Task Key_order_whitespace_and_defaults_written_out_do_not_make_a_difference()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.SubmitRaw(client, """{"job_id":"j1","printer_id":"p1","document_type":"receipt","content":{"format":"document","blocks":[{"type":"text","text":"Thank you"},{"type":"cut"}]}}""");

        var reordered = await Jobs.SubmitRaw(client, """
            {
              "content": { "blocks": [ { "text": "Thank you", "type": "text", "align": "left", "bold": false },
                                         { "mode": "partial", "type": "cut" } ],
                           "format": "document" },
              "document_type": "receipt",
              "copies": 1,
              "printer_id": "p1",
              "job_id": "j1"
            }
            """);

        Assert.Equal(HttpStatusCode.OK, reordered.StatusCode);
        Assert.Equal(1, JobCount(factory));
    }

    [Fact]
    public async Task A_raw_job_repeated_is_a_replay_and_with_one_byte_changed_is_a_conflict()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Raw(1, 2, 3)));

        var same = await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Raw(1, 2, 3)));
        var different = await Jobs.Submit(client, Jobs.Body("j1", content: Jobs.Raw(1, 2, 4)));

        Assert.Equal(HttpStatusCode.OK, same.StatusCode);
        Assert.Equal(HttpStatusCode.Conflict, different.StatusCode);
    }

    [Fact]
    public async Task A_repeat_is_recognised_before_the_printer_is_looked_up_so_it_still_works_after_the_printer_was_removed()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        TestDb.Execute(factory, "UPDATE jobs SET status = 'printed' WHERE id = 'j1';");
        Assert.Equal(HttpStatusCode.NoContent, (await client.DeleteAsync("/v1/printers/p1")).StatusCode);

        var again = await Jobs.Submit(client, Jobs.Body("j1"));
        var different = await Jobs.Submit(client, Jobs.Body("j1", copies: 3));
        var fresh = await Jobs.Submit(client, Jobs.Body("j2"));

        Assert.Equal(HttpStatusCode.OK, again.StatusCode);
        Assert.Equal(HttpStatusCode.Conflict, different.StatusCode);
        Assert.Equal(HttpStatusCode.NotFound, fresh.StatusCode);
    }

    [Fact]
    public void The_fingerprint_separates_fields_so_two_different_jobs_cannot_collide()
    {
        var one = JobSubmission.ComputeFingerprint("ab", "c", 1, "raw", [1]);
        var two = JobSubmission.ComputeFingerprint("a", "bc", 1, "raw", [1]);
        var same = JobSubmission.ComputeFingerprint("ab", "c", 1, "raw", [1]);

        Assert.NotEqual(one, two);
        Assert.Equal(one, same);
        Assert.Equal(32, one.Length);
    }

    // AC-30

    [Fact]
    public async Task A_body_over_one_mebibyte_is_413_and_stores_nothing()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var json = Jobs.Body("j1").ToJsonString() + new string(' ', 1024 * 1024);

        var response = await Jobs.SubmitRaw(client, json);

        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, response.StatusCode);
        Assert.Equal("payload_too_large", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(0, JobCount(factory));
    }

    [Fact]
    public async Task A_body_of_exactly_one_mebibyte_is_accepted()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var json = Jobs.Body("j1").ToJsonString();
        json += new string(' ', 1024 * 1024 - Encoding.UTF8.GetByteCount(json));
        Assert.Equal(1024 * 1024, Encoding.UTF8.GetByteCount(json));

        var response = await Jobs.SubmitRaw(client, json);

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
    }

    [Fact]
    public async Task A_body_not_sent_as_json_is_415_and_stores_nothing()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.SubmitRaw(client, Jobs.Body("j1").ToJsonString(), "text/plain");

        Assert.Equal(HttpStatusCode.UnsupportedMediaType, response.StatusCode);
        Assert.Equal(0, JobCount(factory));
    }

    [Fact]
    public async Task An_unknown_printer_is_404_printer_not_found_and_stores_nothing()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.Submit(client, Jobs.Body("j1", "nope"));

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
        Assert.Equal("printer_not_found", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(0, JobCount(factory));
    }

    public static TheoryData<string, string, string, string> BadBodies()
    {
        var data = new TheoryData<string, string, string, string>();

        void Add(string label, Func<JsonObject> body, string path, string code) =>
            data.Add(label, body().ToJsonString(), path, code);

        Add("copies 0", () => Jobs.Body(copies: 0), "copies", "out_of_range");
        Add("copies 11", () => Jobs.Body(copies: 11), "copies", "out_of_range");
        Add("copies negative", () => Jobs.Body(copies: -1), "copies", "out_of_range");
        Add("copies fraction", () => { var b = Jobs.Body(); b["copies"] = 1.5; return b; }, "copies", "invalid");
        Add("copies text", () => { var b = Jobs.Body(); b["copies"] = "2"; return b; }, "copies", "invalid");
        Add("document type unsupported", () => Jobs.Body(documentType: "invoice"), "document_type", "invalid");
        Add("document type case", () => Jobs.Body(documentType: "Receipt"), "document_type", "invalid");
        Add("document type number", () => { var b = Jobs.Body(); b["document_type"] = 5; return b; }, "document_type", "invalid");
        Add("job id missing", () => { var b = Jobs.Body(); b.Remove("job_id"); return b; }, "job_id", "required");
        Add("printer id missing", () => { var b = Jobs.Body(); b.Remove("printer_id"); return b; }, "printer_id", "required");
        Add("document type missing", () => { var b = Jobs.Body(); b.Remove("document_type"); return b; }, "document_type", "required");
        Add("content missing", () => { var b = Jobs.Body(); b.Remove("content"); return b; }, "content", "required");
        Add("content null", () => { var b = Jobs.Body(); b["content"] = null; return b; }, "content", "required");
        Add("job id empty", () => Jobs.Body(jobId: ""), "job_id", "required");
        Add("job id punctuation", () => Jobs.Body(jobId: "a.b"), "job_id", "invalid");
        Add("job id space", () => Jobs.Body(jobId: "a b"), "job_id", "invalid");
        Add("job id 65 chars", () => Jobs.Body(jobId: new string('a', 65)), "job_id", "invalid");
        Add("printer id punctuation", () => Jobs.Body(printerId: "a/b"), "printer_id", "invalid");
        Add("misspelt copies", () => { var b = Jobs.Body(); b["copeis"] = 2; return b; }, "copeis", "unknown_field");
        Add("unknown field", () => { var b = Jobs.Body(); b["priority"] = 1; return b; }, "priority", "unknown_field");
        Add("camelCase job id", () => { var b = Jobs.Body(); b["jobId"] = "x"; return b; }, "jobId", "unknown_field");
        Add("content not an object", () => { var b = Jobs.Body(); b["content"] = "text"; return b; }, "content", "invalid");
        Add("document without blocks", () => Jobs.Body(content: new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray() }), "content.blocks", "required");
        Add("unknown block type", () => Jobs.Body(content: new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray(new JsonObject { ["type"] = "text", ["text"] = "a" }, new JsonObject { ["type"] = "qr" }) }), "content.blocks[1].type", "invalid");
        Add("text without text", () => Jobs.Body(content: new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray(new JsonObject { ["type"] = "text" }) }), "content.blocks[0].text", "required");
        Add("bad alignment", () => Jobs.Body(content: new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray(new JsonObject { ["type"] = "text", ["text"] = "a", ["align"] = "justify" }) }), "content.blocks[0].align", "invalid");
        Add("feed too long", () => Jobs.Body(content: new JsonObject { ["format"] = "document", ["blocks"] = new JsonArray(new JsonObject { ["type"] = "feed", ["lines"] = 21 }) }), "content.blocks[0].lines", "out_of_range");
        Add("raw invalid base64", () => Jobs.Body(content: new JsonObject { ["format"] = "raw", ["data_base64"] = "not base64!" }), "content.data_base64", "invalid");
        Add("raw empty", () => Jobs.Body(content: new JsonObject { ["format"] = "raw", ["data_base64"] = "" }), "content.data_base64", "required");

        return data;
    }

    [Theory]
    [MemberData(nameof(BadBodies))]
    public async Task A_bad_job_is_422_names_the_field_and_stores_nothing(string label, string json, string path, string code)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.SubmitRaw(client, json);
        var details = await ApiAssert.DetailsAsync(response);

        Assert.True(response.StatusCode == HttpStatusCode.UnprocessableEntity, label);
        Assert.Contains((path, code), details);
        Assert.Equal(0, JobCount(factory));
    }

    [Theory]
    [InlineData("{not json")]
    [InlineData("[]")]
    [InlineData("\"job\"")]
    [InlineData("null")]
    [InlineData("")]
    public async Task A_body_that_is_not_a_json_object_is_422_at_the_root(string json)
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var details = await ApiAssert.DetailsAsync(await Jobs.SubmitRaw(client, json));

        Assert.Single(details);
        Assert.Equal("$", details[0].Path);
        Assert.Equal(0, JobCount(factory));
    }

    [Fact]
    public async Task Several_problems_are_reported_together()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        var body = Jobs.Body(jobId: "a.b", documentType: "invoice", copies: 99);

        var details = await ApiAssert.DetailsAsync(await Jobs.Submit(client, body));

        Assert.Contains(("job_id", "invalid"), details);
        Assert.Contains(("document_type", "invalid"), details);
        Assert.Contains(("copies", "out_of_range"), details);
    }

    [Fact]
    public async Task Validation_comes_before_the_printer_lookup_so_a_bad_body_for_a_missing_printer_is_422_not_404()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.Submit(client, Jobs.Body("j1", "nope", copies: 0));

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
    }

    [Fact]
    public async Task A_printer_already_holding_a_thousand_pending_jobs_refuses_the_next_with_503_queue_full()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        SeedMany(factory, "p1", "queued", 1000);

        var response = await Jobs.Submit(client, Jobs.Body("one-too-many"));

        Assert.Equal(HttpStatusCode.ServiceUnavailable, response.StatusCode);
        Assert.Equal("queue_full", await ApiAssert.ErrorCodeAsync(response));
        Assert.Equal(1000, JobCount(factory));
    }

    [Fact]
    public async Task The_limit_counts_queued_and_sent_jobs_only_and_the_thousandth_is_still_accepted()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        SeedMany(factory, "p1", "queued", 500);
        SeedMany(factory, "p1", "sent", 498);
        SeedMany(factory, "p1", "printed", 400, "done");
        SeedMany(factory, "p1", "failed", 400, "failed");
        SeedMany(factory, "p1", "cancelled", 400, "cancelled");

        var thousandth = await Jobs.Submit(client, Jobs.Body("thousandth-minus-one"));
        var next = await Jobs.Submit(client, Jobs.Body("thousand"));
        var refused = await Jobs.Submit(client, Jobs.Body("too-many"));

        Assert.Equal(HttpStatusCode.Accepted, thousandth.StatusCode);   // 998 + 1 = 999
        Assert.Equal(HttpStatusCode.Accepted, next.StatusCode);         // the 1000th
        Assert.Equal(HttpStatusCode.ServiceUnavailable, refused.StatusCode);
    }

    [Fact]
    public async Task One_full_printer_does_not_stop_another_from_taking_jobs()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        TestDb.SeedPrinter(factory, "p2");
        SeedMany(factory, "p1", "queued", 1000);

        var response = await Jobs.Submit(client, Jobs.Body("j1", "p2"));

        Assert.Equal(HttpStatusCode.Accepted, response.StatusCode);
    }

    [Fact]
    public async Task The_limit_is_a_setting()
    {
        var (factory, client) = await Host(f => f.With("PrintAgent:MaxPendingJobsPerPrinter", "2"));
        await using var host = factory;

        Assert.Equal(HttpStatusCode.Accepted, (await Jobs.Submit(client, Jobs.Body("a"))).StatusCode);
        Assert.Equal(HttpStatusCode.Accepted, (await Jobs.Submit(client, Jobs.Body("b"))).StatusCode);
        Assert.Equal(HttpStatusCode.ServiceUnavailable, (await Jobs.Submit(client, Jobs.Body("c"))).StatusCode);
    }

    [Fact]
    public async Task A_replay_of_an_existing_job_is_not_refused_just_because_the_printer_is_full()
    {
        var (factory, client) = await Host();
        await using var host = factory;
        await Jobs.Submit(client, Jobs.Body("j1"));
        SeedMany(factory, "p1", "queued", 999);

        var again = await Jobs.Submit(client, Jobs.Body("j1"));

        Assert.Equal(HttpStatusCode.OK, again.StatusCode);
    }

    [Fact]
    public async Task Submitting_needs_the_token_and_stores_nothing_without_it()
    {
        var (factory, client) = await Host();
        await using var host = factory;

        var response = await Jobs.Submit(factory.CreateClient(), Jobs.Body("j1"));

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal(0, JobCount(factory));
    }

    private static void SeedMany(AgentFactory factory, string printerId, string status, int count, string prefix = "seed")
    {
        using var connection = TestDb.Open(factory);
        using var transaction = connection.BeginTransaction();

        for (var i = 0; i < count; i++)
        {
            connection.Execute(
                """
                INSERT INTO jobs (id, printer_id, document_type, copies, content_format, content, fingerprint, status, created_at)
                VALUES ($id, $printer, 'receipt', 1, 'raw', x'00', x'00', $status, 0);
                """,
                ("$id", $"{prefix}-{status}-{i}"), ("$printer", printerId), ("$status", status));
        }

        transaction.Commit();
    }
}
