using System.Net;
using Microsoft.AspNetCore.Server.Kestrel.Core;

namespace FlexiPOS.PrintAgent;

internal static class KestrelBinding
{
    /// <summary>
    /// Listen on the loopback interface only. A configured URL cannot widen this: the endpoint
    /// is built from the port alone, so no setting binds a public address.
    ///
    /// The body limit is defence in depth: <c>JsonBody</c> enforces the same limit itself, because
    /// the in-memory test server does not apply Kestrel's.
    /// </summary>
    public static void Configure(KestrelServerOptions kestrel, PrintAgentOptions options)
    {
        kestrel.Listen(IPAddress.Loopback, options.Port);
        kestrel.Limits.MaxRequestBodySize = options.EffectiveMaxRequestBodyBytes;
    }
}
