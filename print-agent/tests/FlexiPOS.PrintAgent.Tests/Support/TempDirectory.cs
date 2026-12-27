namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>
/// A unique directory under the system temp path, removed on dispose. Every test that needs a
/// file system goes through this (or <see cref="AgentFactory"/>, which uses it), so no test
/// writes outside the temp path (AC-46).
/// </summary>
internal sealed class TempDirectory : IDisposable
{
    public static string Root { get; } = Path.Combine(Path.GetTempPath(), "flexipos-print-agent-tests");

    public TempDirectory(bool create = true)
    {
        FullPath = Path.Combine(Root, Guid.NewGuid().ToString("N"));

        if (create)
        {
            Directory.CreateDirectory(FullPath);
        }
    }

    public string FullPath { get; }

    public void Dispose() => TryDelete(FullPath);

    /// <summary>
    /// Best effort: a leftover temp directory is clutter, not a failure, and Windows can hold a
    /// handle for a moment after a process or antivirus scan lets go.
    /// </summary>
    public static void TryDelete(string path)
    {
        for (var attempt = 0; attempt < 5; attempt++)
        {
            try
            {
                if (Directory.Exists(path))
                {
                    Directory.Delete(path, recursive: true);
                }

                return;
            }
            catch (IOException)
            {
                Thread.Sleep(20);
            }
            catch (UnauthorizedAccessException)
            {
                Thread.Sleep(20);
            }
        }
    }
}
