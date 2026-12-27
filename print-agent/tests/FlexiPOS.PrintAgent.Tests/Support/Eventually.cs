namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>
/// The only place a test waits in real time: poll a condition every 10 ms, give up after 5 s.
/// Background work (lanes, probes) is awaited through this, never through a fixed sleep.
/// </summary>
internal static class Eventually
{
    public static readonly TimeSpan DefaultTimeout = TimeSpan.FromSeconds(5);

    public static async Task True(Func<bool> condition, string because, TimeSpan? timeout = null)
    {
        await True(() => Task.FromResult(condition()), because, timeout);
    }

    public static async Task True(Func<Task<bool>> condition, string because, TimeSpan? timeout = null)
    {
        var deadline = DateTime.UtcNow + (timeout ?? DefaultTimeout);

        while (!await condition())
        {
            if (DateTime.UtcNow >= deadline)
            {
                throw new Xunit.Sdk.XunitException($"Timed out waiting for: {because}");
            }

            await Task.Delay(10);
        }
    }
}
