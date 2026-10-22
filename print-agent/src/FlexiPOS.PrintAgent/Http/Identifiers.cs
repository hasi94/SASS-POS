namespace FlexiPOS.PrintAgent.Http;

/// <summary>The rule for <c>printerId</c> and <c>job_id</c>: 1 to 64 characters from <c>A-Za-z0-9_-</c>, chosen by the client (D-6, D-10).</summary>
internal static class Identifiers
{
    public const int MaxLength = 64;

    public static bool IsValid(string? id) =>
        id is { Length: >= 1 and <= MaxLength } && id.All(c => char.IsAsciiLetterOrDigit(c) || c is '_' or '-');
}
