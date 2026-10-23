using FlexiPOS.PrintAgent.Storage;
using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Printers;

internal enum DeleteOutcome
{
    Deleted,
    NotFound,
    HasPendingJobs,
}

/// <summary>The registered printers. Updates keep the health fields; deleting refuses while jobs are pending.</summary>
internal sealed class PrinterStore(AgentDatabase database, TimeProvider time)
{
    private const string Columns =
        "id, name, type, connection, address, model, language, paper_width_mm, chars_per_line, status, last_seen_at, last_error, created_at, updated_at";

    public Printer? Get(string id)
    {
        using var connection = database.Open();

        return Read(connection, id);
    }

    /// <summary>Ordered by creation time, then id (contract).</summary>
    public IReadOnlyList<Printer> List()
    {
        using var connection = database.Open();
        using var command = connection.Command($"SELECT {Columns} FROM printers ORDER BY created_at, id;");
        using var reader = command.ExecuteReader();
        var printers = new List<Printer>();

        while (reader.Read())
        {
            printers.Add(FromRow(reader));
        }

        return printers;
    }

    /// <summary>
    /// Idempotent upsert. A new printer starts <c>unknown</c>; an existing one keeps its status, last_seen_at and
    /// last_error, and (because jobs are not touched) its queued jobs. Returns whether the row was created, and
    /// whether the connection or address changed (which is when a fresh probe is wanted).
    /// </summary>
    public (Printer Printer, bool Created, bool EndpointChanged) Upsert(string id, PrinterInput input)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);
        var existing = Read(connection, id);

        if (existing is null)
        {
            connection.Execute(
                $"""
                INSERT INTO printers ({Columns})
                VALUES ($id, $name, $type, $connection, $address, $model, $language, $width, $cpl, 'unknown', NULL, NULL, $now, $now);
                """,
                Parameters(id, input, now));
        }
        else
        {
            connection.Execute(
                """
                UPDATE printers SET name = $name, type = $type, connection = $connection, address = $address, model = $model,
                                    language = $language, paper_width_mm = $width, chars_per_line = $cpl, updated_at = $now
                WHERE id = $id;
                """,
                Parameters(id, input, now));
        }

        var stored = Read(connection, id)!;
        transaction.Commit();

        var changed = existing is null
            || existing.Connection != input.Connection
            || existing.Address != input.Address;

        return (stored, existing is null, changed);
    }

    public DeleteOutcome Delete(string id)
    {
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);

        if (Read(connection, id) is null)
        {
            return DeleteOutcome.NotFound;
        }

        if (PendingJobs(connection, id) > 0)
        {
            return DeleteOutcome.HasPendingJobs;
        }

        connection.Execute("DELETE FROM printers WHERE id = $id;", ("$id", id));
        transaction.Commit();

        return DeleteOutcome.Deleted;
    }

    /// <summary>
    /// Records what a probe or a delivery learned. <c>online</c> sets last_seen_at; any other status keeps it. The
    /// error text is stored as given (null clears it), so a healthy spooler can still carry a refusal. Does nothing for a printer that was
    /// deleted in the meantime.
    /// </summary>
    public void UpdateHealth(string id, string status, string? error)
    {
        var now = time.GetUtcNow().ToUnixTimeMilliseconds();
        using var connection = database.Open();

        if (status == PrinterStatus.Online)
        {
            connection.Execute(
                "UPDATE printers SET status = 'online', last_seen_at = $now, last_error = $error WHERE id = $id;",
                ("$now", now), ("$error", error), ("$id", id));
        }
        else
        {
            connection.Execute(
                "UPDATE printers SET status = $status, last_error = $error WHERE id = $id;",
                ("$status", status), ("$error", error), ("$id", id));
        }
    }

    /// <summary>Jobs for this printer that are <c>queued</c> or <c>sent</c>.</summary>
    public long PendingJobs(string id)
    {
        using var connection = database.Open();

        return PendingJobs(connection, id);
    }

    private static long PendingJobs(SqliteConnection connection, string id) =>
        connection.Scalar(
            "SELECT COUNT(*) FROM jobs WHERE printer_id = $id AND status IN ('queued', 'sent');", ("$id", id));

    private static (string, object?)[] Parameters(string id, PrinterInput input, long now) =>
    [
        ("$id", id), ("$name", input.Name), ("$type", input.Type), ("$connection", input.Connection),
        ("$address", input.Address), ("$model", input.Model), ("$language", input.Language),
        ("$width", input.PaperWidthMm), ("$cpl", input.CharsPerLine), ("$now", now),
    ];

    private static Printer? Read(SqliteConnection connection, string id)
    {
        using var command = connection.Command($"SELECT {Columns} FROM printers WHERE id = $id;", ("$id", id));
        using var reader = command.ExecuteReader();

        return reader.Read() ? FromRow(reader) : null;
    }

    private static Printer FromRow(SqliteDataReader reader) => new(
        Id: reader.GetString(0),
        Name: reader.GetString(1),
        Type: reader.GetString(2),
        Connection: reader.GetString(3),
        Address: reader.GetString(4),
        Model: reader.IsDBNull(5) ? null : reader.GetString(5),
        Language: reader.GetString(6),
        PaperWidthMm: reader.GetInt32(7),
        CharsPerLine: reader.GetInt32(8),
        Status: reader.GetString(9),
        LastSeenAt: reader.IsDBNull(10) ? null : reader.GetInt64(10),
        LastError: reader.IsDBNull(11) ? null : reader.GetString(11),
        CreatedAt: reader.GetInt64(12),
        UpdatedAt: reader.GetInt64(13));
}
