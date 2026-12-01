using System.Collections.Concurrent;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests.Support;

internal sealed record CapturedLog(string Category, LogLevel Level, string Message, string? Exception, IReadOnlyList<string> Scopes)
{
    /// <summary>Everything the entry carries, as one string, for "does this value appear anywhere" searches.</summary>
    public string AllText => string.Join('\n', new[] { Category, Message, Exception }.Concat(Scopes).Where(part => part is not null));
}

/// <summary>Keeps every log entry, with its scopes and exception, so a test can search all of it.</summary>
[ProviderAlias("TestCapture")]
internal sealed class CapturingLoggerProvider : ILoggerProvider, ISupportExternalScope
{
    private readonly ConcurrentQueue<CapturedLog> _entries = new();
    private IExternalScopeProvider _scopes = new LoggerExternalScopeProvider();

    public IReadOnlyList<CapturedLog> Entries => _entries.ToArray();

    public ILogger CreateLogger(string categoryName) => new CapturingLogger(categoryName, this);

    public void SetScopeProvider(IExternalScopeProvider scopeProvider) => _scopes = scopeProvider;

    public void Dispose()
    {
    }

    private sealed class CapturingLogger(string category, CapturingLoggerProvider provider) : ILogger
    {
        public IDisposable? BeginScope<TState>(TState state) where TState : notnull =>
            provider._scopes.Push(state);

        public bool IsEnabled(LogLevel logLevel) => logLevel != LogLevel.None;

        public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter)
        {
            var scopes = new List<string>();
            provider._scopes.ForEachScope((scope, list) => list.Add(Describe(scope)), scopes);

            if (state is IEnumerable<KeyValuePair<string, object?>> pairs)
            {
                scopes.Add(string.Join(' ', pairs.Select(pair => $"{pair.Key}={pair.Value}")));
            }

            provider._entries.Enqueue(new CapturedLog(category, logLevel, formatter(state, exception), exception?.ToString(), scopes));
        }

        private static string Describe(object? scope) => scope switch
        {
            IEnumerable<KeyValuePair<string, object?>> pairs => string.Join(' ', pairs.Select(pair => $"{pair.Key}={pair.Value}")),
            _ => scope?.ToString() ?? string.Empty,
        };
    }
}
