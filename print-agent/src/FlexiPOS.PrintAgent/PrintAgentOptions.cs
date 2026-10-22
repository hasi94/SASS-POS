namespace FlexiPOS.PrintAgent;

/// <summary>
/// Every <c>PrintAgent:*</c> setting, flat. Defaults live here and nowhere else; the contract
/// (docs/print-agent-contract.md section 7) lists them for readers. Use the <c>Effective*</c>
/// members rather than the raw properties wherever a value is acted on.
/// </summary>
public sealed class PrintAgentOptions
{
    public const string Section = "PrintAgent";

    public const int DefaultPort = 9631;
    public const int DefaultPairingCodeLifetimeMinutes = 10;
    public const int DefaultPairingMaxFailedAttempts = 5;
    public const int DefaultMaxRequestBodyBytes = 1024 * 1024;
    public const int DefaultMaxPendingJobsPerPrinter = 1000;
    public const int DefaultMaxAttempts = 6;
    public const int DefaultProbeIntervalSeconds = 30;
    public const int DefaultConnectTimeoutSeconds = 5;
    public const int DefaultWriteTimeoutSeconds = 10;
    public const int DefaultContentRetentionHours = 24;
    public const int DefaultRecordRetentionDays = 30;

    private static readonly int[] DefaultRetryDelaysSeconds = [2, 5, 15, 60, 300];

    /// <summary>TCP port on the loopback interface. 0 lets the OS choose, which only tests use.</summary>
    public int Port { get; set; } = DefaultPort;

    /// <summary>Browser origins allowed to call the agent. Empty means no browser may.</summary>
    public string[] AllowedOrigins { get; set; } = [];

    /// <summary>Where agent.db and the instance lock live. Null or blank means <see cref="DefaultDataDirectory"/>.</summary>
    public string? DataDirectory { get; set; }

    /// <summary>Lets a network printer address be 127.0.0.0/8. Exists only so tests can aim at a loopback listener.</summary>
    public bool AllowLoopbackPrinterAddresses { get; set; }

    public int PairingCodeLifetimeMinutes { get; set; } = DefaultPairingCodeLifetimeMinutes;

    public int PairingMaxFailedAttempts { get; set; } = DefaultPairingMaxFailedAttempts;

    public int MaxRequestBodyBytes { get; set; } = DefaultMaxRequestBodyBytes;

    public int MaxPendingJobsPerPrinter { get; set; } = DefaultMaxPendingJobsPerPrinter;

    /// <summary>Attempts per round, the first delivery included.</summary>
    public int MaxAttempts { get; set; } = DefaultMaxAttempts;

    /// <summary>
    /// Null until set, and filled by <see cref="EffectiveRetryDelaysSeconds"/> rather than by an
    /// initializer: the configuration binder appends to a pre-filled array instead of replacing
    /// it, so a default of 2, 5, 15, 60, 300 would turn a configured "1" into "2, 5, 15, 60, 300, 1"
    /// (or worse, overwrite index 0 only).
    /// </summary>
    public int[]? RetryDelaysSeconds { get; set; }

    public int ProbeIntervalSeconds { get; set; } = DefaultProbeIntervalSeconds;

    public int ConnectTimeoutSeconds { get; set; } = DefaultConnectTimeoutSeconds;

    public int WriteTimeoutSeconds { get; set; } = DefaultWriteTimeoutSeconds;

    public int ContentRetentionHours { get; set; } = DefaultContentRetentionHours;

    public int RecordRetentionDays { get; set; } = DefaultRecordRetentionDays;

    /// <summary>%ProgramData%\FlexiPOS\PrintAgent.</summary>
    public static string DefaultDataDirectory { get; } = Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "FlexiPOS", "PrintAgent");

    public string EffectiveDataDirectory =>
        string.IsNullOrWhiteSpace(DataDirectory) ? DefaultDataDirectory : Path.GetFullPath(DataDirectory);

    /// <summary>The configured delays, or 2, 5, 15, 60, 300 when none (or an empty list, or only negatives) were given.</summary>
    public IReadOnlyList<int> EffectiveRetryDelaysSeconds
    {
        get
        {
            var configured = RetryDelaysSeconds?.Where(delay => delay >= 0).ToArray();

            return configured is { Length: > 0 } ? configured : DefaultRetryDelaysSeconds;
        }
    }

    public int EffectiveMaxAttempts => MaxAttempts > 0 ? MaxAttempts : DefaultMaxAttempts;

    public int EffectivePairingMaxFailedAttempts =>
        PairingMaxFailedAttempts > 0 ? PairingMaxFailedAttempts : DefaultPairingMaxFailedAttempts;

    public int EffectiveMaxRequestBodyBytes =>
        MaxRequestBodyBytes > 0 ? MaxRequestBodyBytes : DefaultMaxRequestBodyBytes;

    public int EffectiveMaxPendingJobsPerPrinter =>
        MaxPendingJobsPerPrinter > 0 ? MaxPendingJobsPerPrinter : DefaultMaxPendingJobsPerPrinter;

    public TimeSpan PairingCodeLifetime => TimeSpan.FromMinutes(
        PairingCodeLifetimeMinutes > 0 ? PairingCodeLifetimeMinutes : DefaultPairingCodeLifetimeMinutes);

    public TimeSpan ProbeInterval => TimeSpan.FromSeconds(
        ProbeIntervalSeconds > 0 ? ProbeIntervalSeconds : DefaultProbeIntervalSeconds);

    public TimeSpan ConnectTimeout => TimeSpan.FromSeconds(
        ConnectTimeoutSeconds > 0 ? ConnectTimeoutSeconds : DefaultConnectTimeoutSeconds);

    public TimeSpan WriteTimeout => TimeSpan.FromSeconds(
        WriteTimeoutSeconds > 0 ? WriteTimeoutSeconds : DefaultWriteTimeoutSeconds);

    public TimeSpan ContentRetention => TimeSpan.FromHours(
        ContentRetentionHours > 0 ? ContentRetentionHours : DefaultContentRetentionHours);

    public TimeSpan RecordRetention => TimeSpan.FromDays(
        RecordRetentionDays > 0 ? RecordRetentionDays : DefaultRecordRetentionDays);
}
