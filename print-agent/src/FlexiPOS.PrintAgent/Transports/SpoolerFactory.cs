using System.Runtime.Versioning;

namespace FlexiPOS.PrintAgent.Transports;

internal static class SpoolerFactory
{
    /// <summary>The Windows spooler on Windows, an unavailable one anywhere else.</summary>
    public static ISpooler Create() => OperatingSystem.IsWindows() ? CreateWindows() : new UnavailableSpooler();

    [SupportedOSPlatform("windows")]
    private static ISpooler CreateWindows() => new WindowsSpooler();
}
