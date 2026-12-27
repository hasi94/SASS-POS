namespace FlexiPOS.PrintAgent.Queue;

/// <summary>
/// When to try again and when to give up (D-8). Delays default to 2, 5, 15, 60 and 300 seconds and the last repeats if
/// there are more attempts than delays; six attempts per round. A manual retry starts a new round.
/// </summary>
internal sealed class RetryPolicy(IReadOnlyList<int> delaysSeconds, int maxAttempts)
{
    public static RetryPolicy From(PrintAgentOptions options) =>
        new(options.EffectiveRetryDelaysSeconds, options.EffectiveMaxAttempts);

    public int MaxAttempts { get; } = maxAttempts;

    /// <summary>True once <paramref name="attemptsInRound"/> attempts have been made and none is allowed any more.</summary>
    public bool IsExhausted(int attemptsInRound) => attemptsInRound >= MaxAttempts;

    /// <summary>The wait after the <paramref name="attemptsInRound"/>-th failed attempt of a round (1-based).</summary>
    public TimeSpan DelayAfter(int attemptsInRound)
    {
        var index = Math.Clamp(attemptsInRound - 1, 0, delaysSeconds.Count - 1);

        return TimeSpan.FromSeconds(delaysSeconds[index]);
    }
}
