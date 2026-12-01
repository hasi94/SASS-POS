using FlexiPOS.PrintAgent.Http;
using Microsoft.AspNetCore.Builder;
using Microsoft.AspNetCore.Hosting;
using Microsoft.AspNetCore.Http;
using Microsoft.AspNetCore.TestHost;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>
/// A throw-away in-memory app that uses the agent's own HTTP plumbing (error envelope, JSON body reader)
/// behind a few test-only routes. It exists so body limits and exception handling can be exercised
/// without adding a route to the real host, which would break the route-set tests (AC-2, AC-44).
/// </summary>
internal sealed class TestPipeline : IAsyncDisposable
{
    private readonly WebApplication _app;

    private TestPipeline(WebApplication app, HttpClient client)
    {
        _app = app;
        Client = client;
    }

    public HttpClient Client { get; }

    /// <summary>
    /// Routes: POST /echo answers 200 {"kind": "..."} for a parsed body; GET /boom throws;
    /// GET /get-only exists for GET only.
    /// </summary>
    public static async Task<TestPipeline> StartAsync(int maxBodyBytes)
    {
        var builder = WebApplication.CreateBuilder();
        builder.WebHost.UseTestServer();
        builder.Logging.ClearProviders();

        var app = builder.Build();
        app.UseAgentErrorEnvelope();
        app.UseRouting();

        app.MapPost("/echo", async (HttpRequest request, CancellationToken ct) =>
        {
            var body = await JsonBody.ReadAsync(request, maxBodyBytes, ct);

            if (body.Failure is not null)
            {
                return body.Failure;
            }

            using (body.Document)
            {
                return Results.Ok(new { kind = body.Document!.RootElement.ValueKind.ToString() });
            }
        });

        app.MapGet("/boom", IResult () => throw new InvalidOperationException("secret detail C:\\Users\\someone\\agent.db"));
        app.MapGet("/get-only", () => Results.Ok());

        // What Kestrel throws for a request it finds unacceptable while the app is reading it.
        app.MapGet("/server-says-400", IResult () => throw new BadHttpRequestException("kestrel-detail-400", StatusCodes.Status400BadRequest));
        app.MapGet("/server-says-413", IResult () => throw new BadHttpRequestException("kestrel-detail-413", StatusCodes.Status413PayloadTooLarge));

        await app.StartAsync();

        return new TestPipeline(app, app.GetTestClient());
    }

    public async ValueTask DisposeAsync()
    {
        Client.Dispose();
        await _app.StopAsync();
        await _app.DisposeAsync();
    }
}
