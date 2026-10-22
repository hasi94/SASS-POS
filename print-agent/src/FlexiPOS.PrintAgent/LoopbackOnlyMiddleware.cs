using System.Net;
using FlexiPOS.PrintAgent.Http;

namespace FlexiPOS.PrintAgent;

/// <summary>
/// Second line of defence behind the loopback-only listener: a request whose remote
/// address is not loopback, or is unknown, is refused before any endpoint runs.
///
/// It also refuses a request whose Host header does not name the loopback interface. A page that
/// rebinds its own DNS name to 127.0.0.1 reaches this port from the user's browser, and the
/// browser then treats it as same-origin; that page still sends its own name as Host, which this
/// check rejects.
/// </summary>
internal sealed class LoopbackOnlyMiddleware(RequestDelegate next)
{
    private static readonly string[] LoopbackHostNames = ["127.0.0.1", "localhost", "[::1]"];

    public Task InvokeAsync(HttpContext context)
    {
        var remote = context.Connection.RemoteIpAddress;

        if (remote is null || !IPAddress.IsLoopback(remote) || !IsLoopbackHost(context.Request.Host))
        {
            return ApiError.WriteAsync(context.Response, ApiError.Forbidden);
        }

        return next(context);
    }

    /// <summary>True for <c>127.0.0.1</c>, <c>localhost</c> and <c>[::1]</c>, with or without a port.</summary>
    internal static bool IsLoopbackHost(HostString host) =>
        host.HasValue && LoopbackHostNames.Contains(host.Host, StringComparer.OrdinalIgnoreCase);
}
