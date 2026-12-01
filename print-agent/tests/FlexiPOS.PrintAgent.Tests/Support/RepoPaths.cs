namespace FlexiPOS.PrintAgent.Tests.Support;

internal static class RepoPaths
{
    /// <summary>
    /// Finds <paramref name="relativePath"/> by walking up from the test assembly's directory.
    /// Fails (never skips) when it is not there, so a test that depends on a repository file
    /// cannot pass vacuously on a checkout that lacks it.
    /// </summary>
    public static string Find(string relativePath)
    {
        for (var directory = new DirectoryInfo(AppContext.BaseDirectory); directory is not null; directory = directory.Parent)
        {
            var candidate = Path.Combine(directory.FullName, relativePath);

            if (File.Exists(candidate) || Directory.Exists(candidate))
            {
                return candidate;
            }
        }

        throw new Xunit.Sdk.XunitException($"'{relativePath}' not found above {AppContext.BaseDirectory}.");
    }
}
