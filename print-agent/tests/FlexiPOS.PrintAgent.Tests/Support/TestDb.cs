using FlexiPOS.PrintAgent.Storage;
using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>Direct access to a test host's database, for seeding state and for asserting what was or was not stored.</summary>
internal static class TestDb
{
    public static SqliteConnection Open(AgentFactory factory)
    {
        _ = factory.Services;   // the database exists once the host has started

        return new AgentDatabase(factory.DataDirectory).Open();
    }

    public static long Count(AgentFactory factory, string sql)
    {
        using var connection = Open(factory);

        return connection.Scalar(sql);
    }

    public static void Execute(AgentFactory factory, string sql, params (string Name, object? Value)[] parameters)
    {
        using var connection = Open(factory);
        connection.Execute(sql, parameters);
    }

    /// <summary>Inserts a job row as if it had been accepted earlier, without going through the endpoint.</summary>
    public static void SeedJob(AgentFactory factory, string id, string printerId, string status, int attempts = 0, long createdAt = 0)
    {
        Execute(
            factory,
            """
            INSERT INTO jobs (id, printer_id, document_type, copies, content_format, content, fingerprint, status, attempts, created_at)
            VALUES ($id, $printer, 'receipt', 1, 'raw', x'00', x'00', $status, $attempts, $created);
            """,
            ("$id", id), ("$printer", printerId), ("$status", status), ("$attempts", attempts), ("$created", createdAt));
    }

    /// <summary>
    /// Inserts a printer row directly, so no registration (and therefore no background probe) happens. Times are
    /// the epoch, so tests see exactly what they set.
    /// </summary>
    public static void SeedPrinter(
        AgentFactory factory,
        string id,
        string connection = "network",
        string address = "192.168.1.50:9100",
        string status = "unknown",
        int charsPerLine = 42)
    {
        Execute(
            factory,
            """
            INSERT INTO printers (id, name, type, connection, address, model, language, paper_width_mm, chars_per_line, status, created_at, updated_at)
            VALUES ($id, 'Seeded', 'receipt', $connection, $address, NULL, 'escpos', $width, $cpl, $status, 0, 0);
            """,
            ("$id", id), ("$connection", connection), ("$address", address), ("$status", status),
            ("$width", charsPerLine == 32 ? 58 : 80), ("$cpl", charsPerLine));
    }
}
