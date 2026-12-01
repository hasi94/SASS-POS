using FlexiPOS.PrintAgent.Storage;
using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Queue;

internal enum InsertOutcome
{
    Created,
    Replay,
    Conflict,
    PrinterMissing,
    QueueFull,
}

/// <summary>
/// The durable queue (A-1, A-13). A job is committed, with <c>synchronous=FULL</c>, before the caller is answered, and
/// every state change is a single statement or a short write transaction, so the file is always a consistent queue
/// whatever happens to the process.
/// </summary>
internal sealed partial class JobStore
{
    private readonly AgentDatabase database;
    private readonly TimeProvider time;
    private readonly PrintAgentOptions options;

    public JobStore(AgentDatabase database, TimeProvider time, PrintAgentOptions options)
    {
        this.database = database;
        this.time = time;
        this.options = options;
    }

    private const string Columns =
        "seq, id, printer_id, document_type, copies, content_format, status, attempts, round_start, next_attempt_at, last_error, created_at, printed_at, finished_at, content IS NOT NULL";

    /// <summary>
    /// Stores a new job, or recognises a repeat. In one write transaction, in this order: an existing id with the same
    /// fingerprint is a <see cref="InsertOutcome.Replay"/>, with a different one a <see cref="InsertOutcome.Conflict"/>
    /// (both before the printer is even looked at, so a replay still works after the printer was removed); then the
    /// printer must exist; then it must have room.
    /// </summary>
    public (InsertOutcome Outcome, Job? Job) Insert(JobSubmission submission)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        if (ReadById(connection, submission.JobId) is { } existing)
        {
            using var command = connection.Command("SELECT fingerprint FROM jobs WHERE id = $id;", ("$id", submission.JobId));
            var stored = (byte[])command.ExecuteScalar()!;

            return stored.AsSpan().SequenceEqual(submission.Fingerprint)
                ? (InsertOutcome.Replay, existing)
                : (InsertOutcome.Conflict, null);
        }

        if (connection.Scalar("SELECT COUNT(*) FROM printers WHERE id = $id;", ("$id", submission.PrinterId)) == 0)
        {
            return (InsertOutcome.PrinterMissing, null);
        }

        var pending = connection.Scalar(
            "SELECT COUNT(*) FROM jobs WHERE printer_id = $id AND status IN ('queued', 'sent');", ("$id", submission.PrinterId));

        if (pending >= options.EffectiveMaxPendingJobsPerPrinter)
        {
            return (InsertOutcome.QueueFull, null);
        }

        connection.Execute(
            """
            INSERT INTO jobs (id, printer_id, document_type, copies, content_format, content, fingerprint, status, created_at)
            VALUES ($id, $printer, $type, $copies, $format, $content, $fingerprint, 'queued', $now);
            """,
            ("$id", submission.JobId), ("$printer", submission.PrinterId), ("$type", submission.DocumentType),
            ("$copies", submission.Copies), ("$format", submission.Content.Format), ("$content", submission.CanonicalContent),
            ("$fingerprint", submission.Fingerprint), ("$now", now));

        var created = ReadById(connection, submission.JobId)!;
        transaction.Commit();

        return (InsertOutcome.Created, created);
    }

    public Job? Get(string id)
    {
        using var connection = database.Open();

        return ReadById(connection, id);
    }

    public IReadOnlyList<JobAttempt> History(long seq)
    {
        using var connection = database.Open();

        return ReadHistory(connection, seq);
    }

    /// <summary>Newest submission first. <paramref name="status"/> and <paramref name="printerId"/> filter when given.</summary>
    public IReadOnlyList<(Job Job, IReadOnlyList<JobAttempt> History)> List(string? status, string? printerId, int limit)
    {
        using var connection = database.Open();
        using var command = connection.Command(
            $"""
            SELECT {Columns} FROM jobs
            WHERE ($status IS NULL OR status = $status) AND ($printer IS NULL OR printer_id = $printer)
            ORDER BY seq DESC LIMIT $limit;
            """,
            ("$status", status), ("$printer", printerId), ("$limit", limit));
        using var reader = command.ExecuteReader();
        var jobs = new List<Job>();

        while (reader.Read())
        {
            jobs.Add(FromRow(reader));
        }

        return [.. jobs.Select(job => (job, ReadHistory(connection, job.Seq)))];
    }

    public long PendingCount(string printerId)
    {
        using var connection = database.Open();

        return connection.Scalar(
            "SELECT COUNT(*) FROM jobs WHERE printer_id = $id AND status IN ('queued', 'sent');", ("$id", printerId));
    }

    /// <summary>The stored content, or null once retention has purged it.</summary>
    public byte[]? GetContent(long seq)
    {
        using var connection = database.Open();
        using var command = connection.Command("SELECT content FROM jobs WHERE seq = $seq;", ("$seq", seq));

        return command.ExecuteScalar() as byte[];
    }

    private static Job? ReadById(SqliteConnection connection, string id)
    {
        using var command = connection.Command($"SELECT {Columns} FROM jobs WHERE id = $id;", ("$id", id));
        using var reader = command.ExecuteReader();

        return reader.Read() ? FromRow(reader) : null;
    }

    private static List<JobAttempt> ReadHistory(SqliteConnection connection, long seq)
    {
        using var command = connection.Command(
            "SELECT n, at, outcome, error FROM job_attempts WHERE job_seq = $seq ORDER BY n;", ("$seq", seq));
        using var reader = command.ExecuteReader();
        var history = new List<JobAttempt>();

        while (reader.Read())
        {
            history.Add(new JobAttempt(
                reader.GetInt32(0), reader.GetInt64(1), reader.GetString(2), reader.IsDBNull(3) ? null : reader.GetString(3)));
        }

        return history;
    }

    private static Job FromRow(SqliteDataReader reader) => new(
        Seq: reader.GetInt64(0),
        Id: reader.GetString(1),
        PrinterId: reader.GetString(2),
        DocumentType: reader.GetString(3),
        Copies: reader.GetInt32(4),
        ContentFormat: reader.GetString(5),
        Status: reader.GetString(6),
        Attempts: reader.GetInt32(7),
        RoundStart: reader.GetInt32(8),
        NextAttemptAt: reader.IsDBNull(9) ? null : reader.GetInt64(9),
        LastError: reader.IsDBNull(10) ? null : reader.GetString(10),
        CreatedAt: reader.GetInt64(11),
        PrintedAt: reader.IsDBNull(12) ? null : reader.GetInt64(12),
        FinishedAt: reader.IsDBNull(13) ? null : reader.GetInt64(13),
        HasContent: reader.GetInt64(14) != 0);
}
