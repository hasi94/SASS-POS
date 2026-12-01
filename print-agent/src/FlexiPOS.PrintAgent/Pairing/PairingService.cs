using FlexiPOS.PrintAgent.Http;

namespace FlexiPOS.PrintAgent.Pairing;

/// <summary>The result of a pairing attempt: a token, or the top-level error code to answer with.</summary>
internal sealed record PairOutcome(string? Token, DateTimeOffset? PairedAt, string? ErrorCode)
{
    public bool Succeeded => Token is not null;
}

/// <summary>Why a bearer credential was or was not accepted. Only the reason is ever logged, never the value.</summary>
public enum TokenCheck
{
    Valid,
    Missing,
    Malformed,
    Unpaired,
    Mismatch,
}

/// <summary>
/// Pairs a browser with the agent and checks the credential it presents afterwards. All state is in the
/// database and is re-read on every call, so the local commands (a separate process) take effect at once.
/// </summary>
internal sealed class PairingService(PairingStore store, TimeProvider time, PrintAgentOptions options)
{
    // Parallel guesses must not be able to overshoot the attempt limit: one attempt at a time here,
    // and a write transaction around each one for the sake of the other process.
    private readonly SemaphoreSlim _attempts = new(1, 1);

    public bool IsPaired() => store.ReadTokenHash() is not null;

    /// <summary>
    /// <paramref name="digits"/> must already be normalised to eight digits (<see cref="Secrets.NormalizeCode"/>).
    /// Rules, in order: locked -> 429; no code, or already used -> <c>invalid_code</c>; expired ->
    /// <c>code_expired</c> if it matches, else <c>invalid_code</c> (neither counts as a failure); active and
    /// matching -> a new token replaces any old one and the code is used; active and wrong -> one more
    /// failure, and at the configured maximum the code is locked and the answer is 429.
    /// </summary>
    public async Task<PairOutcome> PairAsync(string digits, string? clientName, CancellationToken ct = default)
    {
        await _attempts.WaitAsync(ct);

        try
        {
            return store.InTransaction(transaction => Pair(transaction, digits, clientName));
        }
        finally
        {
            _attempts.Release();
        }
    }

    private PairOutcome Pair(PairingStore.PairingTransaction transaction, string digits, string? clientName)
    {
        var row = transaction.Read();

        if (row.CodeState == CodeStates.Locked)
        {
            return Fail(ApiError.TooManyAttempts);
        }

        if (row.CodeHash is null || row.CodeSalt is null || row.CodeState != CodeStates.Active)
        {
            return Fail(ApiError.InvalidCode);
        }

        var matches = Secrets.SameBytes(Secrets.HashCode(digits, row.CodeSalt), row.CodeHash);
        var now = time.GetUtcNow();
        var expired = now.ToUnixTimeMilliseconds() >= (row.CodeExpiresAt ?? 0);

        if (expired)
        {
            return Fail(matches ? ApiError.CodeExpired : ApiError.InvalidCode);
        }

        if (matches)
        {
            var token = Secrets.NewToken();
            transaction.CompletePairing(Secrets.HashToken(token), clientName, now.ToUnixTimeMilliseconds());

            return new PairOutcome(token, now, null);
        }

        var failures = row.CodeFailures + 1;
        var locked = failures >= options.EffectivePairingMaxFailedAttempts;
        transaction.RecordFailure(failures, locked);

        return Fail(locked ? ApiError.TooManyAttempts : ApiError.InvalidCode);
    }

    /// <summary>Checks an <c>Authorization</c> header value. Reads the stored hash fresh each time.</summary>
    public TokenCheck ValidateToken(string? authorizationHeader)
    {
        if (string.IsNullOrWhiteSpace(authorizationHeader))
        {
            return TokenCheck.Missing;
        }

        const string Scheme = "Bearer ";

        if (!authorizationHeader.StartsWith(Scheme, StringComparison.OrdinalIgnoreCase)
            || !Secrets.HasTokenShape(authorizationHeader.AsSpan(Scheme.Length)))
        {
            return TokenCheck.Malformed;
        }

        var stored = store.ReadTokenHash();

        if (stored is null)
        {
            return TokenCheck.Unpaired;
        }

        var presented = Secrets.HashToken(authorizationHeader[Scheme.Length..]);

        return Secrets.SameBytes(presented, stored) ? TokenCheck.Valid : TokenCheck.Mismatch;
    }

    /// <summary>Revokes the token and voids any unused code.</summary>
    public void Unpair() => store.Clear();

    private static PairOutcome Fail(string code) => new(null, null, code);
}
