using FlexiPOS.PrintAgent.Storage;

namespace FlexiPOS.PrintAgent.Queue;

/// <summary>What recording a failed attempt did to the job.</summary>
internal sealed record FailureRecorded(string Status, long? NextAttemptAt);

/// <summary>
/// The state changes a delivery lane makes. Each is one statement or one short write transaction, guarded by the status
/// it expects, so a lane, a cancel and a recovery can never both win the same job (A-13).
/// </summary>
internal sealed partial class JobStore
{
    public const string InterruptedText =
        "interrupted: the agent stopped while this attempt was in progress; the job was put back in the queue.";

    /// <summary>The job a printer's lane must deal with next: the lowest sequence number still queued or sent.</summary>
    public Job? Head(string printerId)
    {
        using var connection = database.Open();
        using var command = connection.Command(
            $"SELECT {Columns} FROM jobs WHERE printer_id = $printer AND status IN ('queued', 'sent') ORDER BY seq LIMIT 1;",
            ("$printer", printerId));
        using var reader = command.ExecuteReader();

        return reader.Read() ? FromRow(reader) : null;
    }

    /// <summary>Every printer that has a job to deliver, so lanes can be started for them at start-up.</summary>
    public IReadOnlyList<string> PrintersWithPendingJobs()
    {
        using var connection = database.Open();
        using var command = connection.Command("SELECT DISTINCT printer_id FROM jobs WHERE status IN ('queued', 'sent');");
        using var reader = command.ExecuteReader();
        var ids = new List<string>();

        while (reader.Read())
        {
            ids.Add(reader.GetString(0));
        }

        return ids;
    }

    /// <summary>
    /// <c>queued</c> to <c>sent</c> and one more attempt, in a single conditional statement. False if the job is no
    /// longer queued (it was cancelled in the meantime), in which case nothing changed.
    /// </summary>
    public bool Claim(long seq)
    {
        using var connection = database.Open();

        return connection.Execute(
            "UPDATE jobs SET status = 'sent', attempts = attempts + 1, next_attempt_at = NULL WHERE seq = $seq AND status = 'queued';",
            ("$seq", seq)) == 1;
    }

    public void RecordSuccess(long seq, long startedAt)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        InsertAttempt(connection, seq, startedAt, AttemptOutcome.Succeeded, null);
        connection.Execute(
            "UPDATE jobs SET status = 'printed', printed_at = $now, finished_at = $now, last_error = NULL, next_attempt_at = NULL WHERE seq = $seq AND status = 'sent';",
            ("$now", now), ("$seq", seq));
        transaction.Commit();
    }

    /// <summary>
    /// Records a failed attempt. If the round's attempts are used up the job is <c>failed</c> for good; otherwise it goes
    /// back to <c>queued</c> and waits out the retry delay.
    /// </summary>
    public FailureRecorded RecordFailure(long seq, long startedAt, string error, RetryPolicy policy)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        InsertAttempt(connection, seq, startedAt, AttemptOutcome.Failed, error);

        using var command = connection.Command("SELECT attempts, round_start FROM jobs WHERE seq = $seq;", ("$seq", seq));
        using var reader = command.ExecuteReader();
        reader.Read();
        var inRound = reader.GetInt32(0) - reader.GetInt32(1);
        reader.Close();

        FailureRecorded outcome;

        if (policy.IsExhausted(inRound))
        {
            connection.Execute(
                "UPDATE jobs SET status = 'failed', finished_at = $now, last_error = $error, next_attempt_at = NULL WHERE seq = $seq AND status = 'sent';",
                ("$now", now), ("$error", error), ("$seq", seq));
            outcome = new FailureRecorded(JobStatus.Failed, null);
        }
        else
        {
            var next = now + (long)policy.DelayAfter(inRound).TotalMilliseconds;
            connection.Execute(
                "UPDATE jobs SET status = 'queued', last_error = $error, next_attempt_at = $next WHERE seq = $seq AND status = 'sent';",
                ("$error", error), ("$next", next), ("$seq", seq));
            outcome = new FailureRecorded(JobStatus.Queued, next);
        }

        transaction.Commit();

        return outcome;
    }

    /// <summary>
    /// Start-up recovery (A-6, A-14): every job still <c>sent</c> was being delivered when the agent stopped or crashed.
    /// Its attempt is recorded as <c>interrupted</c> and it goes back to <c>queued</c> at once, so it is delivered again
    /// (at-least-once: it may print twice, and is never lost). Runs once, in the DI factory, after the instance lock is
    /// taken and before any lane reads a job. Returns how many jobs it put back.
    /// </summary>
    public int RecoverInterrupted() => RequeueSent(printerId: null);

    /// <summary>The same transformation for one printer's leftover <c>sent</c> job found by a lane.</summary>
    public int RequeueStuck(string printerId) => RequeueSent(printerId);

    public enum ControlOutcome
    {
        Done,
        NotFound,
        InvalidState,
    }

    /// <summary>
    /// Returns a <c>failed</c> job to the queue for a fresh round of attempts, keeping its history. Refused (invalid
    /// state) for any other status, and for a failed job whose content retention has already purged.
    /// </summary>
    public (ControlOutcome Outcome, Job? Job) Retry(string id)
    {
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        if (ReadById(connection, id) is not { } job)
        {
            return (ControlOutcome.NotFound, null);
        }

        if (job.Status != JobStatus.Failed || !job.HasContent)
        {
            return (ControlOutcome.InvalidState, job);
        }

        connection.Execute(
            "UPDATE jobs SET status = 'queued', round_start = attempts, next_attempt_at = NULL, finished_at = NULL WHERE seq = $seq AND status = 'failed';",
            ("$seq", job.Seq));
        var updated = ReadById(connection, id)!;
        transaction.Commit();

        return (ControlOutcome.Done, updated);
    }

    /// <summary>
    /// Cancels a job that is <c>queued</c>, including one waiting out a retry delay. One conditional statement, so a lane
    /// claiming the same job at the same moment and this cancel cannot both win: whichever runs first decides.
    /// </summary>
    public (ControlOutcome Outcome, Job? Job) Cancel(string id)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        var changed = connection.Execute(
            "UPDATE jobs SET status = 'cancelled', finished_at = $now, next_attempt_at = NULL WHERE id = $id AND status = 'queued';",
            ("$now", now), ("$id", id));
        var job = ReadById(connection, id);

        if (job is null)
        {
            return (ControlOutcome.NotFound, null);
        }

        return (changed == 1 ? ControlOutcome.Done : ControlOutcome.InvalidState, job);
    }

    /// <summary>
    /// Deletes the stored content of jobs that finished at or before <paramref name="cutoff"/> (Unix milliseconds). The
    /// record stays. Returns how many jobs lost their content.
    /// </summary>
    public int PurgeContent(long cutoff)
    {
        using var connection = database.Open();

        return connection.Execute(
            "UPDATE jobs SET content = NULL WHERE content IS NOT NULL AND finished_at IS NOT NULL AND finished_at <= $cutoff;",
            ("$cutoff", cutoff));
    }

    /// <summary>Deletes jobs that finished at or before <paramref name="cutoff"/>, their attempt history with them (cascade).</summary>
    public int DeleteRecords(long cutoff)
    {
        using var connection = database.Open();

        return connection.Execute(
            "DELETE FROM jobs WHERE finished_at IS NOT NULL AND finished_at <= $cutoff;", ("$cutoff", cutoff));
    }

    private int RequeueSent(string? printerId)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        connection.Execute(
            """
            INSERT OR IGNORE INTO job_attempts (job_seq, n, at, outcome, error)
            SELECT seq, attempts, $now, 'interrupted', $text FROM jobs
            WHERE status = 'sent' AND ($printer IS NULL OR printer_id = $printer);
            """,
            ("$now", now), ("$text", InterruptedText), ("$printer", printerId));
        var requeued = connection.Execute(
            """
            UPDATE jobs SET status = 'queued', next_attempt_at = NULL, last_error = $text
            WHERE status = 'sent' AND ($printer IS NULL OR printer_id = $printer);
            """,
            ("$text", InterruptedText), ("$printer", printerId));
        transaction.Commit();

        return requeued;
    }

    private static void InsertAttempt(Microsoft.Data.Sqlite.SqliteConnection connection, long seq, long at, string outcome, string? error)
    {
        connection.Execute(
            "INSERT INTO job_attempts (job_seq, n, at, outcome, error) SELECT seq, attempts, $at, $outcome, $error FROM jobs WHERE seq = $seq;",
            ("$at", at), ("$outcome", outcome), ("$error", error), ("$seq", seq));
    }
}
