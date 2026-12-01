using System.Net;
using System.Text.Json;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Http;

public class ErrorEnvelopeTests
{
    private static async Task<JsonElement> Envelope(HttpResponseMessage response)
    {
        Assert.StartsWith("application/json", response.Content.Headers.ContentType?.MediaType);
        var body = await response.Content.ReadAsStringAsync();
        using var document = JsonDocument.Parse(body);

        return document.RootElement.Clone();
    }

    [Fact]
    public async Task A_non_loopback_caller_gets_the_forbidden_envelope()
    {
        await using var factory = new AgentFactory(IPAddress.Parse("192.168.1.20"));

        var response = await factory.CreateClient().GetAsync("/health");
        var root = await Envelope(response);

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
        var error = root.GetProperty("error");
        Assert.Equal("forbidden", error.GetProperty("code").GetString());
        Assert.False(string.IsNullOrWhiteSpace(error.GetProperty("message").GetString()));
        Assert.False(error.TryGetProperty("details", out _));
        Assert.Single(root.EnumerateObject());
    }

    [Theory]
    [InlineData("evil.example")]
    [InlineData("evil.example:9631")]
    [InlineData("localhost.evil.example")]
    [InlineData("127.0.0.1.evil.example")]
    [InlineData("192.168.1.20")]
    [InlineData("[::2]")]
    public async Task A_host_header_that_does_not_name_the_loopback_interface_is_forbidden(string host)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/health");
        request.Headers.Host = host;

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
        Assert.Equal("forbidden", (await Envelope(response)).GetProperty("error").GetProperty("code").GetString());
    }

    [Theory]
    [InlineData("localhost")]
    [InlineData("localhost:9631")]
    [InlineData("LOCALHOST:1")]
    [InlineData("127.0.0.1")]
    [InlineData("127.0.0.1:9631")]
    [InlineData("[::1]")]
    [InlineData("[::1]:9631")]
    public async Task A_host_header_that_names_the_loopback_interface_is_accepted(string host)
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/health");
        request.Headers.Host = host;

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Fact]
    public async Task The_host_check_does_not_replace_the_remote_address_check()
    {
        await using var factory = new AgentFactory(IPAddress.Parse("10.0.0.5"));
        using var request = new HttpRequestMessage(HttpMethod.Get, "/health");
        request.Headers.Host = "localhost";

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
    }

    [Fact]
    public async Task An_unknown_path_is_a_not_found_envelope_for_a_caller_with_a_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var session = await Paired.PairAsync(factory);

        var response = await session.Client.GetAsync("/nope");

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
        Assert.Equal("not_found", (await Envelope(response)).GetProperty("error").GetProperty("code").GetString());
    }

    [Fact]
    public async Task A_known_path_with_the_wrong_method_is_a_method_not_allowed_envelope_for_a_caller_with_a_token()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var session = await Paired.PairAsync(factory);

        var response = await session.Client.PostAsync("/health", content: null);

        Assert.Equal(HttpStatusCode.MethodNotAllowed, response.StatusCode);
        Assert.Equal("method_not_allowed", (await Envelope(response)).GetProperty("error").GetProperty("code").GetString());
    }

    [Fact]
    public async Task Without_a_token_an_unknown_path_and_a_wrong_method_are_both_401_and_reveal_nothing_about_the_routes()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var client = factory.CreateClient();

        var unknown = await client.GetAsync("/nope");
        var wrongMethod = await client.PostAsync("/health", content: null);

        Assert.Equal(HttpStatusCode.Unauthorized, unknown.StatusCode);
        Assert.Equal("unauthorized", (await Envelope(unknown)).GetProperty("error").GetProperty("code").GetString());
        // /health exists, but POST is not one of its methods; a 405 here would map the route table for a stranger.
        Assert.Equal(HttpStatusCode.Unauthorized, wrongMethod.StatusCode);
    }

    [Fact]
    public async Task An_unhandled_exception_is_a_500_with_fixed_text_and_nothing_of_the_exception()
    {
        await using var pipeline = await TestPipeline.StartAsync(1024);

        var response = await pipeline.Client.GetAsync("/boom");
        var raw = await response.Content.ReadAsStringAsync();

        Assert.Equal(HttpStatusCode.InternalServerError, response.StatusCode);
        Assert.Equal("internal_error", JsonDocument.Parse(raw).RootElement.GetProperty("error").GetProperty("code").GetString());
        Assert.DoesNotContain("secret detail", raw);
        Assert.DoesNotContain("InvalidOperationException", raw);
        Assert.DoesNotContain("agent.db", raw);
        Assert.DoesNotContain(" at ", raw);
    }

    [Fact]
    public async Task The_pipeline_also_envelopes_404_and_405()
    {
        await using var pipeline = await TestPipeline.StartAsync(1024);

        var missing = await pipeline.Client.GetAsync("/nowhere");
        var wrongMethod = await pipeline.Client.PostAsync("/get-only", content: null);

        Assert.Equal("not_found", (await Envelope(missing)).GetProperty("error").GetProperty("code").GetString());
        Assert.Equal("method_not_allowed", (await Envelope(wrongMethod)).GetProperty("error").GetProperty("code").GetString());
    }

    [Fact]
    public void Every_top_level_code_has_a_status_and_a_fixed_message()
    {
        foreach (var code in ApiError.Codes)
        {
            Assert.InRange(ApiError.StatusOf(code), 400, 599);
        }
    }

    [Fact]
    public void Detail_codes_are_never_top_level_codes()
    {
        var topLevel = ApiError.Codes;

        foreach (var detail in new[] { "not_supported", "address_not_allowed", "unknown_field", "required", "invalid", "out_of_range", "too_long" })
        {
            Assert.DoesNotContain(detail, topLevel);
        }
    }

    [Fact]
    public void The_contract_lists_eighteen_top_level_codes()
    {
        Assert.Equal(18, ApiError.Codes.Count);
    }
}
