using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Tests.Storage;

public class AgentDatabaseTests
{
    private static AgentDatabase NewDatabase(TempDirectory temp)
    {
        var database = new AgentDatabase(DataDirectory.Prepare(Path.Combine(temp.FullPath, "agent")));
        database.EnsureSchema();

        return database;
    }

    private static string Text(SqliteConnection connection, string sql) =>
        Convert.ToString(connection.Command(sql).ExecuteScalar())!;

    [Fact]
    public void A_new_database_gets_schema_version_one_with_every_table_and_one_pairing_row()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using var connection = database.Open();

        Assert.Equal(1, connection.Scalar("PRAGMA user_version;"));
        Assert.Equal(
            ["job_attempts", "jobs", "pairing", "printers"],
            Tables(connection));
        Assert.Equal(1, connection.Scalar("SELECT COUNT(*) FROM pairing;"));
        Assert.Equal(0, connection.Scalar("SELECT code_failures FROM pairing WHERE id = 1;"));
        Assert.True(File.Exists(database.FilePath));
    }

    [Fact]
    public void Ensuring_the_schema_again_neither_fails_nor_disturbs_existing_rows()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using (var connection = database.Open())
        {
            connection.Execute("UPDATE pairing SET client_name = 'Till 1' WHERE id = 1;");
        }

        database.EnsureSchema();
        new AgentDatabase(database.DataDirectory).EnsureSchema();

        using var check = database.Open();
        Assert.Equal("Till 1", Text(check, "SELECT client_name FROM pairing WHERE id = 1;"));
        Assert.Equal(1, check.Scalar("SELECT COUNT(*) FROM pairing;"));
    }

    [Fact]
    public async Task Two_processes_creating_the_schema_at_once_leave_one_complete_schema()
    {
        using var temp = new TempDirectory();
        var directory = DataDirectory.Prepare(Path.Combine(temp.FullPath, "agent"));

        await Task.WhenAll(Enumerable.Range(0, 8).Select(_ =>
            Task.Run(() => new AgentDatabase(directory).EnsureSchema())));

        using var connection = new AgentDatabase(directory).Open();
        Assert.Equal(1, connection.Scalar("PRAGMA user_version;"));
        Assert.Equal(1, connection.Scalar("SELECT COUNT(*) FROM pairing;"));
    }

    [Fact]
    public void A_database_written_by_a_newer_agent_is_refused()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using (var connection = database.Open())
        {
            connection.Execute("PRAGMA user_version = 2;");
        }

        var exception = Assert.Throws<InvalidOperationException>(database.EnsureSchema);

        Assert.Contains("newer print agent", exception.Message);
    }

    [Fact]
    public void Every_connection_gets_the_durability_pragmas()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using var connection = database.Open();

        Assert.Equal("wal", Text(connection, "PRAGMA journal_mode;"));
        Assert.Equal(2, connection.Scalar("PRAGMA synchronous;"));   // FULL
        Assert.Equal(1, connection.Scalar("PRAGMA foreign_keys;"));
        Assert.Equal(5000, connection.Scalar("PRAGMA busy_timeout;"));
        Assert.Equal(1, connection.Scalar("PRAGMA secure_delete;"));
    }

    [Fact]
    public void Deleting_a_job_removes_its_attempt_history_because_foreign_keys_are_on()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using var connection = database.Open();
        connection.Execute("""
            INSERT INTO jobs (id, printer_id, document_type, copies, content_format, fingerprint, status, created_at)
            VALUES ('j1', 'p1', 'receipt', 1, 'raw', x'00', 'queued', 0);
            INSERT INTO job_attempts (job_seq, n, at, outcome) VALUES (1, 1, 0, 'failed');
            """);

        connection.Execute("DELETE FROM jobs WHERE id = 'j1';");

        Assert.Equal(0, connection.Scalar("SELECT COUNT(*) FROM job_attempts;"));
    }

    [Fact]
    public void A_job_id_is_unique_and_a_second_row_with_it_is_refused()
    {
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);
        using var connection = database.Open();
        const string Insert = """
            INSERT INTO jobs (id, printer_id, document_type, copies, content_format, fingerprint, status, created_at)
            VALUES ('dup', 'p1', 'receipt', 1, 'raw', x'00', 'queued', 0);
            """;
        connection.Execute(Insert);

        Assert.Throws<SqliteException>(() => connection.Execute(Insert));
    }

    [Fact]
    public void A_non_deferred_transaction_takes_the_write_lock_at_once()
    {
        // BeginTransaction(deferred: false) must be BEGIN IMMEDIATE: pairing and job insertion rely on a
        // read-then-write inside one transaction not being interleaved with another writer.
        using var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using var first = database.Open();
        using var second = database.Open();
        second.Execute("PRAGMA busy_timeout = 0;");

        using (first.BeginTransaction(deferred: false))
        {
            // Short CommandTimeout: the provider otherwise retries a busy statement for 30 s before throwing
            // (and 0 means retry for ever).
            using var write = second.Command("UPDATE pairing SET code_failures = 1 WHERE id = 1;");
            write.CommandTimeout = 1;

            var exception = Assert.Throws<SqliteException>(() => write.ExecuteNonQuery());
            Assert.Equal(5, exception.SqliteErrorCode);   // SQLITE_BUSY
        }
    }

    [Fact]
    public void No_file_handle_survives_an_operation_so_the_directory_can_be_deleted()
    {
        var temp = new TempDirectory();
        var database = NewDatabase(temp);

        using (var connection = database.Open())
        {
            connection.Execute("UPDATE pairing SET client_name = 'x' WHERE id = 1;");
        }

        Directory.Delete(temp.FullPath, recursive: true);

        Assert.False(Directory.Exists(temp.FullPath));
    }

    private static string[] Tables(SqliteConnection connection)
    {
        using var command = connection.Command(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name;");
        using var reader = command.ExecuteReader();
        var names = new List<string>();

        while (reader.Read())
        {
            names.Add(reader.GetString(0));
        }

        return [.. names];
    }
}
