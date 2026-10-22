using FlexiPOS.PrintAgent.Storage;
using Microsoft.Data.Sqlite;

namespace FlexiPOS.PrintAgent.Pairing;

internal static class CodeStates
{
    public const string Active = "active";
    public const string Used = "used";
    public const string Locked = "locked";
}

internal sealed record PairingRow(
    byte[]? TokenHash,
    string? ClientName,
    long? PairedAt,
    byte[]? CodeHash,
    byte[]? CodeSalt,
    long? CodeExpiresAt,
    string? CodeState,
    int CodeFailures);

/// <summary>
/// The single <c>pairing</c> row. Both the service and the local commands write it, in separate processes,
/// so every multi-step change runs in one write transaction. The service reads it on every request, which
/// is why a new code or an unpair takes effect at once.
/// </summary>
internal sealed class PairingStore(AgentDatabase database)
{
    private const string Columns =
        "token_hash, client_name, paired_at, code_hash, code_salt, code_expires_at, code_state, code_failures";

    public PairingRow Read()
    {
        using var connection = database.Open();

        return PairingTransaction.ReadRow(connection);
    }

    public byte[]? ReadTokenHash()
    {
        using var connection = database.Open();
        using var command = connection.Command("SELECT token_hash FROM pairing WHERE id = 1;");

        return command.ExecuteScalar() as byte[];
    }

    /// <summary>Stores a new active code, voiding any earlier one, and clears the failure count.</summary>
    public void SaveCode(byte[] codeHash, byte[] salt, long expiresAt)
    {
        using var connection = database.Open();
        connection.Execute(
            """
            UPDATE pairing SET code_hash = $hash, code_salt = $salt, code_expires_at = $expires,
                               code_state = 'active', code_failures = 0
            WHERE id = 1;
            """,
            ("$hash", codeHash), ("$salt", salt), ("$expires", expiresAt));
    }

    /// <summary>Revokes the token and voids any unused code.</summary>
    public void Clear()
    {
        using var connection = database.Open();
        connection.Execute(
            """
            UPDATE pairing SET token_hash = NULL, client_name = NULL, paired_at = NULL,
                               code_hash = NULL, code_salt = NULL, code_expires_at = NULL,
                               code_state = NULL, code_failures = 0
            WHERE id = 1;
            """);
    }

    /// <summary>Runs <paramref name="work"/> in one write transaction (BEGIN IMMEDIATE), committed if it returns.</summary>
    public T InTransaction<T>(Func<PairingTransaction, T> work)
    {
        using var connection = database.Open();
        using var transaction = connection.BeginTransaction(deferred: false);
        var result = work(new PairingTransaction(connection));
        transaction.Commit();

        return result;
    }

    internal sealed class PairingTransaction(SqliteConnection connection)
    {
        public PairingRow Read() => ReadRow(connection);

        public void RecordFailure(int failures, bool lockCode) =>
            connection.Execute(
                "UPDATE pairing SET code_failures = $failures, code_state = $state WHERE id = 1;",
                ("$failures", failures), ("$state", lockCode ? CodeStates.Locked : CodeStates.Active));

        /// <summary>Replaces any earlier token, records who paired, and marks the code used.</summary>
        public void CompletePairing(byte[] tokenHash, string? clientName, long pairedAt) =>
            connection.Execute(
                """
                UPDATE pairing SET token_hash = $token, client_name = $client, paired_at = $paired,
                                   code_state = 'used', code_failures = 0
                WHERE id = 1;
                """,
                ("$token", tokenHash), ("$client", clientName), ("$paired", pairedAt));

        internal static PairingRow ReadRow(SqliteConnection connection)
        {
            using var command = connection.Command($"SELECT {Columns} FROM pairing WHERE id = 1;");
            using var reader = command.ExecuteReader();

            if (!reader.Read())
            {
                throw new InvalidOperationException("The pairing row is missing from the database.");
            }

            return new PairingRow(
                TokenHash: reader.IsDBNull(0) ? null : (byte[])reader["token_hash"],
                ClientName: reader.IsDBNull(1) ? null : reader.GetString(1),
                PairedAt: reader.IsDBNull(2) ? null : reader.GetInt64(2),
                CodeHash: reader.IsDBNull(3) ? null : (byte[])reader["code_hash"],
                CodeSalt: reader.IsDBNull(4) ? null : (byte[])reader["code_salt"],
                CodeExpiresAt: reader.IsDBNull(5) ? null : reader.GetInt64(5),
                CodeState: reader.IsDBNull(6) ? null : reader.GetString(6),
                CodeFailures: reader.GetInt32(7));
        }
    }
}
