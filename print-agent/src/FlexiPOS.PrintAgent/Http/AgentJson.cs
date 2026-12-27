using System.Globalization;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace FlexiPOS.PrintAgent.Http;

/// <summary>The one JSON convention of the wire: snake_case names, enums as lower-case words, null written.</summary>
internal static class AgentJson
{
    public static JsonSerializerOptions Options { get; } = Create();

    /// <summary>Applies the wire convention to options that already exist (the HTTP JSON options).</summary>
    public static void Apply(JsonSerializerOptions options)
    {
        options.PropertyNamingPolicy = JsonNamingPolicy.SnakeCaseLower;
        options.DictionaryKeyPolicy = JsonNamingPolicy.SnakeCaseLower;
        options.DefaultIgnoreCondition = JsonIgnoreCondition.Never;
        options.Converters.Add(new JsonStringEnumConverter(JsonNamingPolicy.SnakeCaseLower));
    }

    /// <summary>UTC, ISO 8601 with milliseconds and a Z, e.g. 2026-10-22T08:15:30.123Z.</summary>
    public static string FormatTimestamp(DateTimeOffset value) =>
        value.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss.fff'Z'", CultureInfo.InvariantCulture);

    public static string FormatTimestamp(long unixMilliseconds) =>
        FormatTimestamp(DateTimeOffset.FromUnixTimeMilliseconds(unixMilliseconds));

    public static string? FormatTimestamp(long? unixMilliseconds) =>
        unixMilliseconds is { } value ? FormatTimestamp(value) : null;

    private static JsonSerializerOptions Create()
    {
        var options = new JsonSerializerOptions();
        Apply(options);

        return options;
    }
}
