namespace FlexiPOS.PrintAgent.Http;

/// <summary>
/// Endpoint metadata meaning "reachable without a bearer token". Authentication is default-deny
/// (A-7): an endpoint without this marker needs a valid token, so a route added later without
/// thought is protected. Only <c>/health</c>, <c>/v1/info</c> and <c>/v1/pair</c> carry it.
/// </summary>
internal sealed class PublicEndpoint
{
    public static PublicEndpoint Instance { get; } = new();

    private PublicEndpoint()
    {
    }
}

internal static class PublicEndpointExtensions
{
    public static TBuilder AllowWithoutToken<TBuilder>(this TBuilder builder)
        where TBuilder : IEndpointConventionBuilder =>
        builder.WithMetadata(PublicEndpoint.Instance);
}
