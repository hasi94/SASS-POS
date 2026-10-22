using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Storage;

/// <summary>
/// The agent's single SQLite file (A-1, A-2). A connection is opened per operation with pooling off, so
/// no file handle outlives the operation: test directories delete cleanly and the pairing commands never
/// contend with a handle the service keeps. Every connection gets the same pragmas.
/// </summary>
internal sealed class AgentDatabase
{
    public const string FileName = "agent.db";
    public const int SchemaVersion = 1;

    private readonly string _connectionString;

    public AgentDatabase(string dataDirectory)
    {
        DataDirectory = dataDirectory;
        FilePath = Path.Combine(dataDirectory, FileName);
        _connectionString = new SqliteConnectionStringBuilder
        {
            DataSource = FilePath,
            Mode = SqliteOpenMode.ReadWriteCreate,
            Pooling = false,
        }.ToString();
    }

    public string DataDirectory { get; }

    public string FilePath { get; }

    /// <summary>Opens a connection with this agent's pragmas applied. The caller disposes it.</summary>
    public SqliteConnection Open()
    {
        var connection = new SqliteConnection(_connectionString);

        try
        {
            connection.Open();
            // journal_mode is persistent in the file but cheap to assert; the others are per connection.
            connection.Execute("""
                PRAGMA journal_mode = WAL;
                PRAGMA synchronous = FULL;
                PRAGMA foreign_keys = ON;
                PRAGMA busy_timeout = 5000;
                PRAGMA secure_delete = ON;
                """);

            return connection;
        }
        catch
        {
            connection.Dispose();
            throw;
        }
    }

    /// <summary>Creates schema version 1 when the file is new. Safe to call from two processes at once.</summary>
    public void EnsureSchema()
    {
        using var connection = Open();

        if (ReadVersion(connection) == SchemaVersion)
        {
            return;
        }

        using var transaction = connection.BeginTransaction(deferred: false);

        // Another process may have created it while this one waited for the write lock.
        if (ReadVersion(connection) == 0)
        {
            connection.Execute(SchemaV1);
            connection.Execute($"PRAGMA user_version = {SchemaVersion};");
        }

        transaction.Commit();
    }

    private static long ReadVersion(SqliteConnection connection)
    {
        var version = connection.Scalar("PRAGMA user_version;");

        if (version > SchemaVersion)
        {
            throw new InvalidOperationException(
                $"The database was written by a newer print agent (schema {version}, this agent knows {SchemaVersion}).");
        }

        return version;
    }

    private const string SchemaV1 = """
        CREATE TABLE pairing (
          id INTEGER PRIMARY KEY CHECK (id = 1),
          token_hash BLOB NULL, client_name TEXT NULL, paired_at INTEGER NULL,
          code_hash BLOB NULL, code_salt BLOB NULL, code_expires_at INTEGER NULL,
          code_state TEXT NULL,
          code_failures INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO pairing (id) VALUES (1);
        CREATE TABLE printers (
          id TEXT PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL, connection TEXT NOT NULL,
          address TEXT NOT NULL, model TEXT NULL, language TEXT NOT NULL,
          paper_width_mm INTEGER NOT NULL, chars_per_line INTEGER NOT NULL,
          status TEXT NOT NULL, last_seen_at INTEGER NULL, last_error TEXT NULL,
          created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
        );
        CREATE TABLE jobs (
          seq INTEGER PRIMARY KEY AUTOINCREMENT,
          id TEXT NOT NULL UNIQUE, printer_id TEXT NOT NULL, document_type TEXT NOT NULL,
          copies INTEGER NOT NULL, content_format TEXT NOT NULL,
          content BLOB NULL,
          fingerprint BLOB NOT NULL,
          status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
          round_start INTEGER NOT NULL DEFAULT 0,
          next_attempt_at INTEGER NULL, last_error TEXT NULL,
          created_at INTEGER NOT NULL, printed_at INTEGER NULL, finished_at INTEGER NULL
        );
        CREATE INDEX jobs_lane ON jobs (printer_id, status, seq);
        CREATE INDEX jobs_finished ON jobs (finished_at);
        CREATE TABLE job_attempts (
          job_seq INTEGER NOT NULL REFERENCES jobs (seq) ON DELETE CASCADE,
          n INTEGER NOT NULL, at INTEGER NOT NULL, outcome TEXT NOT NULL, error TEXT NULL,
          PRIMARY KEY (job_seq, n)
        );
        """;
}

/// <summary>Small helpers so stores read as SQL rather than ADO.NET ceremony.</summary>
internal static class SqliteExtensions
{
    public static SqliteCommand Command(this SqliteConnection connection, string sql, params (string Name, object? Value)[] parameters)
    {
        var command = connection.CreateCommand();
        command.CommandText = sql;

        foreach (var (name, value) in parameters)
        {
            command.Parameters.AddWithValue(name, value ?? DBNull.Value);
        }

        return command;
    }

    public static int Execute(this SqliteConnection connection, string sql, params (string Name, object? Value)[] parameters)
    {
        using var command = connection.Command(sql, parameters);

        return command.ExecuteNonQuery();
    }

    public static long Scalar(this SqliteConnection connection, string sql, params (string Name, object? Value)[] parameters)
    {
        using var command = connection.Command(sql, parameters);

        return Convert.ToInt64(command.ExecuteScalar() ?? 0L);
    }
}
