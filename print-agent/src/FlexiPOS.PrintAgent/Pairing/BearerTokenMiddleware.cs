using FlexiPOS.PrintAgent.Http;
using Microsoft.Net.Http.Headers;

namespace FlexiPOS.PrintAgent.Pairing;

/// <summary>
/// Default-deny authentication (A-7). Runs after routing: an endpoint carrying <see cref="PublicEndpoint"/> is
/// let through; anything else, including a path that matched no endpoint at all, needs a valid bearer token.
/// So a route added later without a thought is protected, and an unmatched path reveals nothing without a
/// credential. The stored hash is read on every request, so a re-pair or unpair is effective immediately.
/// Only the reason a credential was refused is logged, never the value presented.
/// </summary>
internal sealed class BearerTokenMiddleware(RequestDelegate next, PairingService pairing, ILogger<BearerTokenMiddleware> logger)
{
    public Task InvokeAsync(HttpContext context)
    {
        if (context.GetEndpoint()?.Metadata.GetMetadata<PublicEndpoint>() is not null)
        {
            return next(context);
        }

        var check = pairing.ValidateToken(context.Request.Headers.Authorization.ToString());

        if (check == TokenCheck.Valid)
        {
            return next(context);
        }

        logger.LogInformation("Request refused: credential {Reason}.", check.ToString().ToLowerInvariant());
        context.Response.Headers[HeaderNames.WWWAuthenticate] = "Bearer";

        return ApiError.WriteAsync(context.Response, ApiError.Unauthorized);
    }
}
