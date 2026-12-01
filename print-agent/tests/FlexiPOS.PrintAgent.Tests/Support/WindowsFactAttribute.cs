namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>A fact that only runs on Windows (directory ACLs); elsewhere it is reported as skipped.</summary>
[AttributeUsage(AttributeTargets.Method)]
internal sealed class WindowsFactAttribute : FactAttribute
{
    public WindowsFactAttribute()
    {
        if (!OperatingSystem.IsWindows())
        {
            Skip = "Windows only.";
        }
    }
}

/// <summary>
/// A fact for the non-Windows branch. No non-Windows runner exists today (plan, M12), so on this
/// machine it is skipped; it is here so the branch is covered the day one does.
/// </summary>
[AttributeUsage(AttributeTargets.Method)]
internal sealed class NonWindowsFactAttribute : FactAttribute
{
    public NonWindowsFactAttribute()
    {
        if (OperatingSystem.IsWindows())
        {
            Skip = "Needs a non-Windows host.";
        }
    }
}
