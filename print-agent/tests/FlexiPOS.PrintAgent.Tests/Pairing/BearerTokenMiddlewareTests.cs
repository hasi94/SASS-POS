using System.Net;
using System.Net.Http.Headers;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Storage;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Hosting;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.TestHost;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

/// <summary>
/// The real middleware over two test-only routes, one marked public and one added "without thought". The
/// real host cannot carry such a route (it would break the route-set tests), so this is the control for
/// the default-deny claim: leaving the marker off is what protects a route.
/// </summary>
public sealed class BearerTokenMiddlewareTests : IAsyncLifetime
{
    private readonly TempDirectory _temp = new();
    private WebApplication _app = null!;
    private PairingCodeIssuer _issuer = null!;
    private PairingService _pairing = null!;
    private HttpClient _client = null!;

    public async Task InitializeAsync()
    {
        var database = new AgentDatabase(DataDirectory.Prepare(Path.Combine(_temp.FullPath, "agent")));
        database.EnsureSchema();
        var options = new PrintAgentOptions();
        var store = new PairingStore(database);
        _pairing = new PairingService(store, TimeProvider.System, options);
        _issuer = new PairingCodeIssuer(store, TimeProvider.System, options);

        var builder = WebApplication.CreateBuilder();
        builder.WebHost.UseTestServer();
        builder.Logging.ClearProviders();
        builder.Services.AddSingleton(_pairing);

        _app = builder.Build();
        _app.UseAgentErrorEnvelope();
        _app.UseRouting();
        _app.UseMiddleware<BearerTokenMiddleware>();
        _app.MapGet("/added-without-thought", () => Results.Ok("reached"));
        _app.MapGet("/marked-public", () => Results.Ok("reached")).AllowWithoutToken();
        await _app.StartAsync();
        _client = _app.GetTestClient();
    }

    public async Task DisposeAsync()
    {
        _client.Dispose();
        await _app.StopAsync();
        await _app.DisposeAsync();
        _temp.Dispose();
    }

    private async Task<string> PairAsync() => (await _pairing.PairAsync(_issuer.Issue().Digits, null)).Token!;

    [Fact]
    public async Task A_route_with_no_marker_is_refused_without_a_token_and_served_with_one()
    {
        var token = await PairAsync();
        using var withToken = new HttpRequestMessage(HttpMethod.Get, "/added-without-thought");
        withToken.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);

        var anonymous = await _client.GetAsync("/added-without-thought");
        var authorised = await _client.SendAsync(withToken);

        Assert.Equal(HttpStatusCode.Unauthorized, anonymous.StatusCode);
        Assert.Equal(HttpStatusCode.OK, authorised.StatusCode);
    }

    [Fact]
    public async Task A_route_with_the_marker_is_served_without_a_token()
    {
        var response = await _client.GetAsync("/marked-public");

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Fact]
    public async Task An_unmatched_path_is_refused_without_a_token_before_it_can_be_a_404()
    {
        var response = await _client.GetAsync("/nothing-here");

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
    }

    [Fact]
    public async Task The_token_is_checked_against_the_stored_hash_on_every_request()
    {
        var token = await PairAsync();
        HttpRequestMessage Request()
        {
            var request = new HttpRequestMessage(HttpMethod.Get, "/added-without-thought");
            request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);

            return request;
        }

        var before = await _client.SendAsync(Request());
        _pairing.Unpair();   // what the local command does, from another process
        var after = await _client.SendAsync(Request());

        Assert.Equal(HttpStatusCode.OK, before.StatusCode);
        Assert.Equal(HttpStatusCode.Unauthorized, after.StatusCode);
    }
}
