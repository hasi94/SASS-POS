using FlexiPOS.PrintAgent.Storage;
using Microsoft.Data.Sqlite;
using Microsoft.Extensions.Configuration;

namespace FlexiPOS.PrintAgent.Pairing;

/// <summary>
/// The local administrative verbs of the agent executable: <c>pair-code</c> and <c>unpair</c> (D-3, D-28).
///
/// They do not talk to the running service. They open the same database the service reads, which lives in a
/// data directory only SYSTEM, administrators and the service account can open, so "run from an elevated
/// prompt" is enforced by the file system and by nothing else. The service reads the pairing row on every
/// request, so a new code or an unpair takes effect at once. No HTTP route can mint a code.
///
/// The code goes to standard output only, never to a logger. The verbs take no part in start-up recovery or the
/// instance lock; those belong to the service alone.
/// </summary>
internal static class AdminCli
{
    public const string PairCode = "pair-code";
    public const string Unpair = "unpair";

    public const int Ok = 0;
    public const int Failed = 1;
    public const int Usage = 2;

    /// <summary>True when the first argument is a word, not an option: the agent was asked for a verb, not to serve.</summary>
    public static bool IsCommand(string[] args) => args.Length > 0 && !args[0].StartsWith('-');

    /// <summary>
    /// Entry point used by Program.cs: reads configuration the way the service does (appsettings.json next to the
    /// executable, the environment-specific file, environment variables, then the remaining command-line
    /// arguments), then runs the verb.
    /// </summary>
    public static int RunMain(string[] args, TextWriter stdout, TextWriter stderr, TimeProvider time)
    {
        var environment = Environment.GetEnvironmentVariable("DOTNET_ENVIRONMENT")
            ?? Environment.GetEnvironmentVariable("ASPNETCORE_ENVIRONMENT")
            ?? "Production";

        var configuration = new ConfigurationBuilder()
            .SetBasePath(AppContext.BaseDirectory)
            .AddJsonFile("appsettings.json", optional: true)
            .AddJsonFile($"appsettings.{environment}.json", optional: true)
            .AddEnvironmentVariables()
            .AddCommandLine(args.Skip(1).ToArray())
            .Build();

        var options = configuration.GetSection(PrintAgentOptions.Section).Get<PrintAgentOptions>() ?? new PrintAgentOptions();

        return Run(args, options, stdout, stderr, time);
    }

    public static int Run(string[] args, PrintAgentOptions options, TextWriter stdout, TextWriter stderr, TimeProvider time)
    {
        switch (args.FirstOrDefault())
        {
            case PairCode:
                return Guarded(options, stderr, store =>
                {
                    var issued = new PairingCodeIssuer(store, time, options).Issue();
                    var minutes = (int)issued.Lifetime.TotalMinutes;

                    stdout.WriteLine($"Pairing code: {issued.Display}");
                    stdout.WriteLine($"Valid for {minutes} minutes and for one use. Any earlier unused code is now void.");
                    stdout.WriteLine("Enter it in FlexiPOS when it asks to pair this till.");

                    return Ok;
                });

            case Unpair:
                return Guarded(options, stderr, store =>
                {
                    var wasPaired = store.ReadTokenHash() is not null;
                    store.Clear();

                    stdout.WriteLine(wasPaired
                        ? "Unpaired. The browser's token no longer works, and any unused pairing code is void."
                        : "No browser was paired. Any unused pairing code is now void.");

                    return Ok;
                });

            default:
                stderr.WriteLine($"Usage: FlexiPOS.PrintAgent.exe [{PairCode}|{Unpair}] [--Setting=value ...]");
                stderr.WriteLine();
                stderr.WriteLine($"  {PairCode}   print a one-time code (valid 10 minutes, one use) for pairing a browser with this agent");
                stderr.WriteLine($"  {Unpair}      revoke the paired browser's token and void any unused code");
                stderr.WriteLine();
                stderr.WriteLine("Run both from an elevated (administrator) prompt. With no verb the agent runs as a service.");

                return Usage;
        }
    }

    private static int Guarded(PrintAgentOptions options, TextWriter stderr, Func<PairingStore, int> work)
    {
        var directory = options.EffectiveDataDirectory;

        try
        {
            var database = new AgentDatabase(DataDirectory.Prepare(directory));
            database.EnsureSchema();

            return work(new PairingStore(database));
        }
        catch (Exception exception) when (IsAccessProblem(exception))
        {
            stderr.WriteLine($"Cannot open the agent's data at '{directory}'.");
            stderr.WriteLine("Run from an elevated (administrator) prompt.");

            return Failed;
        }
        catch (DataDirectoryException exception)
        {
            stderr.WriteLine(exception.Message);

            return Failed;
        }
        catch (Exception exception) when (exception is IOException or SqliteException or InvalidOperationException)
        {
            stderr.WriteLine($"Failed: {exception.Message}");

            return Failed;
        }
    }

    // A file the caller may not open surfaces as UnauthorizedAccessException, or as SQLite "unable to open
    // database file" (14) / "attempt to write a readonly database" (8) / "access permission denied" (3).
    private static bool IsAccessProblem(Exception exception) =>
        exception is UnauthorizedAccessException
        || exception is SqliteException { SqliteErrorCode: 14 or 8 or 3 };
}
