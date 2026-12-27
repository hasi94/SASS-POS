namespace FlexiPOS.PrintAgent.Queue;

/// <summary>The values of <c>print_jobs.status</c> (database.md section 6.17).</summary>
internal static class JobStatus
{
    public const string Queued = "queued";
    public const string Sent = "sent";
    public const string Printed = "printed";
    public const string Failed = "failed";
    public const string Cancelled = "cancelled";

    public static readonly string[] All = [Queued, Sent, Printed, Failed, Cancelled];

    /// <summary>Jobs that still count against a printer's limit and block deleting it.</summary>
    public static bool IsPending(string status) => status is Queued or Sent;
}

internal static class AttemptOutcome
{
    public const string Succeeded = "succeeded";
    public const string Failed = "failed";
    public const string Interrupted = "interrupted";
}

internal static class DocumentTypes
{
    public const string Receipt = "receipt";
    public const string Kot = "kot";
    public const string Bot = "bot";
    public const string Drawer = "drawer";

    public static readonly string[] All = [Receipt, Kot, Bot, Drawer];
}

/// <summary>A job as stored, without its content. Times are Unix milliseconds.</summary>
internal sealed record Job(
    long Seq,
    string Id,
    string PrinterId,
    string DocumentType,
    int Copies,
    string ContentFormat,
    string Status,
    int Attempts,
    int RoundStart,
    long? NextAttemptAt,
    string? LastError,
    long CreatedAt,
    long? PrintedAt,
    long? FinishedAt,
    bool HasContent);

internal sealed record JobAttempt(int N, long At, string Outcome, string? Error);
