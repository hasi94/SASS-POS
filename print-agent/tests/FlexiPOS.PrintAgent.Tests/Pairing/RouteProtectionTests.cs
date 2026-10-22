using System.Net;
using System.Text.RegularExpressions;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.AspNetCore.Routing;
using Microsoft.Extensions.DependencyInjection;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

/// <summary>AC-2: authentication is default-deny, checked against the routes the host really registers.</summary>
public partial class RouteProtectionTests
{
    private static readonly (string Method, string Path)[] ExpectedPublic =
    [
        ("GET", "/health"),
        ("GET", "/v1/info"),
        ("POST", "/v1/pair"),
    ];

    [GeneratedRegex(@"\{(?<name>[A-Za-z]+)(:[^}]*)?\}")]
    private static partial Regex Placeholder();

    private static List<(string Method, string Pattern, bool Public)> Routes(AgentFactory factory) =>
        factory.Services.GetRequiredService<EndpointDataSource>().Endpoints
            .OfType<RouteEndpoint>()
            .SelectMany(endpoint =>
            {
                var methods = endpoint.Metadata.GetMetadata<HttpMethodMetadata>()?.HttpMethods
                    ?? throw new Xunit.Sdk.XunitException($"{endpoint.RoutePattern.RawText} has no HTTP method metadata.");
                var isPublic = endpoint.Metadata.GetMetadata<PublicEndpoint>() is not null;

                return methods.Select(method => (method, endpoint.RoutePattern.RawText!, isPublic));
            })
            .ToList();

    internal static string Concrete(string pattern) =>
        Placeholder().Replace(pattern, match => match.Groups["name"].Value switch
        {
            "printerId" => "p1",
            "jobId" => "j1",
            var other => throw new Xunit.Sdk.XunitException($"No test value for the route placeholder '{other}'."),
        });

    [Fact]
    public async Task Exactly_health_info_and_pair_are_public()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var publicRoutes = Routes(factory).Where(route => route.Public).Select(route => (route.Method, route.Pattern));

        Assert.Equal(
            ExpectedPublic.OrderBy(route => route).ToArray(),
            publicRoutes.OrderBy(route => route).ToArray());
    }

    [Fact]
    public async Task Every_other_registered_route_answers_401_with_a_challenge_and_no_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();
        var protectedRoutes = Routes(factory).Where(route => !route.Public).ToList();

        // The loop below would pass vacuously over an empty list.
        Assert.NotEmpty(protectedRoutes);

        foreach (var (method, pattern, _) in protectedRoutes)
        {
            using var request = new HttpRequestMessage(new HttpMethod(method), Concrete(pattern));
            var response = await client.SendAsync(request);

            Assert.True(
                response.StatusCode == HttpStatusCode.Unauthorized,
                $"{method} {pattern} answered {(int)response.StatusCode} without a token");
            Assert.Equal("Bearer", response.Headers.WwwAuthenticate.Single().Scheme);
            Assert.Equal("unauthorized", await ApiAssert.ErrorCodeAsync(response));
        }
    }

    [Theory]
    [InlineData("GET", "/definitely/not/a/route")]
    [InlineData("POST", "/definitely/not/a/route")]
    [InlineData("DELETE", "/v1/unknown")]
    [InlineData("PUT", "/")]
    [InlineData("GET", "/v1/pair/extra")]
    [InlineData("PATCH", "/v1/printers/p1")]
    public async Task A_path_that_matches_no_route_is_401_without_a_token(string method, string path)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var response = await factory.CreateClient().SendAsync(new HttpRequestMessage(new HttpMethod(method), path));

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal("unauthorized", await ApiAssert.ErrorCodeAsync(response));
    }

    [Fact]
    public async Task The_public_routes_do_answer_without_a_token()
    {
        // The control for the tests above: 401s are not simply what every request gets.
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();

        Assert.Equal(HttpStatusCode.OK, (await client.GetAsync("/health")).StatusCode);
        Assert.Equal(HttpStatusCode.OK, (await client.GetAsync("/v1/info")).StatusCode);
        Assert.Equal(HttpStatusCode.UnprocessableEntity, (await client.PostAsync("/v1/pair", content: null)).StatusCode);
    }

    [Fact]
    public async Task With_a_valid_token_the_protected_routes_are_reachable()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var session = await Paired.PairAsync(factory);

        foreach (var (method, pattern, _) in Routes(factory).Where(route => !route.Public))
        {
            var response = await session.Client.SendAsync(new HttpRequestMessage(new HttpMethod(method), Concrete(pattern)));

            Assert.NotEqual(HttpStatusCode.Unauthorized, response.StatusCode);
        }
    }
}
