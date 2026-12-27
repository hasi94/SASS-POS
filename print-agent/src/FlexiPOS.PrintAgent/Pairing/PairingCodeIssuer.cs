namespace FlexiPOS.PrintAgent.Pairing;

/// <summary>
/// Mints pairing codes. Constructed only by the local command (<see cref="AdminCli"/>) and by tests; it is
/// deliberately <b>not registered in the web host's container</b>, so no endpoint can reach it (D-3, D-28).
/// A test asserts the host cannot resolve it.
/// </summary>
internal sealed class PairingCodeIssuer(PairingStore store, TimeProvider time, PrintAgentOptions options)
{
    /// <summary>Stores a new code (voiding any earlier one) and returns its eight digits, unformatted.</summary>
    public IssuedCode Issue()
    {
        var code = Secrets.NewCode();
        var salt = Secrets.NewSalt();
        var expiresAt = time.GetUtcNow() + options.PairingCodeLifetime;

        store.SaveCode(Secrets.HashCode(code, salt), salt, expiresAt.ToUnixTimeMilliseconds());

        return new IssuedCode(code, expiresAt, options.PairingCodeLifetime);
    }
}

internal sealed record IssuedCode(string Digits, DateTimeOffset ExpiresAt, TimeSpan Lifetime)
{
    /// <summary>"1234-5678".</summary>
    public string Display => Secrets.FormatCode(Digits);
}
