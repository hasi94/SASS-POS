using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Time.Testing;

namespace FlexiPOS.PrintAgent.Tests.Pairing;

public class PairingEndpointsTests
{
    private const string Till = "https://pos.example.test";

    private static AgentFactory NewFactory(FakeTimeProvider? time = null, params string[] origins)
    {
        var factory = new AgentFactory(IPAddress.Loopback, origins);

        return time is null ? factory : factory.UseTimeProvider(time);
    }

    private static FakeTimeProvider NewClock() => new(new DateTimeOffset(2026, 10, 22, 8, 0, 0, TimeSpan.Zero));

    private static Task<HttpResponseMessage> PairWith(HttpClient client, string code) =>
        client.PostAsJsonAsync("/v1/pair", new { code });

    private static HttpRequestMessage Authorized(string path, string token)
    {
        var request = new HttpRequestMessage(HttpMethod.Get, path);
        request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);

        return request;
    }

    // AC-1

    [Fact]
    public async Task An_unpaired_agent_reports_itself_and_paired_false_without_a_credential()
    {
        await using var factory = NewFactory();

        var info = await factory.CreateClient().GetFromJsonAsync<JsonElement>("/v1/info");
        var health = await factory.CreateClient().GetFromJsonAsync<JsonElement>("/health");

        Assert.Equal("FlexiPOS Print Agent", info.GetProperty("name").GetString());
        Assert.Equal("0.1.0", info.GetProperty("version").GetString());
        Assert.Equal(1, info.GetProperty("api_version").GetInt32());
        Assert.False(info.GetProperty("paired").GetBoolean());
        Assert.Equal("ok", health.GetProperty("status").GetString());
        Assert.Single(health.EnumerateObject());
    }

    // AC-4

    [Fact]
    public async Task A_valid_code_returns_a_token_once_and_the_agent_then_reports_paired()
    {
        await using var factory = NewFactory();
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);

        var response = await PairWith(client, code);
        var body = await response.Content.ReadFromJsonAsync<JsonElement>();

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Contains("no-store", response.Headers.CacheControl?.ToString());
        Assert.Matches(@"^[A-Za-z0-9_-]{43}$", body.GetProperty("token").GetString());
        Assert.Matches(@"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$", body.GetProperty("paired_at").GetString());
        Assert.Equal(2, body.EnumerateObject().Count());
        Assert.True((await client.GetFromJsonAsync<JsonElement>("/v1/info")).GetProperty("paired").GetBoolean());
    }

    [Fact]
    public async Task The_token_is_then_accepted_on_a_protected_path()
    {
        await using var factory = NewFactory();
        var session = await Paired.PairAsync(factory);

        var withToken = await session.Client.GetAsync("/no/such/route");
        var withoutToken = await factory.CreateClient().GetAsync("/no/such/route");

        // A valid credential gets past authentication and meets the 404; none gets a 401.
        Assert.Equal(HttpStatusCode.NotFound, withToken.StatusCode);
        Assert.Equal("not_found", await ApiAssert.ErrorCodeAsync(withToken));
        Assert.Equal(HttpStatusCode.Unauthorized, withoutToken.StatusCode);
    }

    // AC-5

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public async Task The_code_is_accepted_with_or_without_its_hyphen(bool hyphen)
    {
        await using var factory = NewFactory();
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);

        var response = await PairWith(client, hyphen ? code.Insert(4, "-") : code);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Fact]
    public async Task A_code_that_was_already_used_is_invalid_code_and_issues_no_token()
    {
        await using var factory = NewFactory();
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);
        await PairWith(client, code);

        var second = await PairWith(client, code);

        Assert.Equal(HttpStatusCode.Unauthorized, second.StatusCode);
        Assert.Equal("invalid_code", await ApiAssert.ErrorCodeAsync(second));
        Assert.DoesNotContain("token", await second.Content.ReadAsStringAsync());
    }

    [Fact]
    public async Task A_code_never_issued_is_invalid_code()
    {
        await using var factory = NewFactory();

        var response = await PairWith(factory.CreateClient(), "12345678");

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal("invalid_code", await ApiAssert.ErrorCodeAsync(response));
    }

    [Fact]
    public async Task A_code_past_its_ten_minutes_is_code_expired()
    {
        var clock = NewClock();
        await using var factory = NewFactory(clock);
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);

        clock.Advance(TimeSpan.FromMinutes(10));
        var response = await PairWith(client, code);

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal("code_expired", await ApiAssert.ErrorCodeAsync(response));
    }

    [Theory]
    [InlineData("1234567")]
    [InlineData("123456789")]
    [InlineData("abcdefgh")]
    [InlineData("1234-56789")]
    [InlineData("12-345678")]
    [InlineData(" 12345678")]
    [InlineData("")]
    public async Task A_malformed_code_is_422_at_the_code_field(string code)
    {
        await using var factory = NewFactory();

        var response = await PairWith(factory.CreateClient(), code);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        var detail = Assert.Single(await ApiAssert.DetailsAsync(response));
        Assert.Equal("code", detail.Path);
        Assert.Contains(detail.Code, new[] { "invalid", "required" });
    }

    [Fact]
    public async Task A_code_longer_than_the_field_limit_is_422_and_not_echoed()
    {
        await using var factory = NewFactory();
        var long_ = new string('9', 500);

        var response = await PairWith(factory.CreateClient(), long_);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.DoesNotContain(long_, await response.Content.ReadAsStringAsync());
    }

    // AC-6

    [Fact]
    public async Task Five_wrong_codes_lock_the_code_and_the_correct_one_is_refused_with_429()
    {
        await using var factory = NewFactory();
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);
        var wrong = code == "00000000" ? "00000001" : "00000000";

        for (var i = 0; i < 4; i++)
        {
            Assert.Equal("invalid_code", await ApiAssert.ErrorCodeAsync(await PairWith(client, wrong)));
        }

        var fifth = await PairWith(client, wrong);
        var correct = await PairWith(client, code);

        Assert.Equal(HttpStatusCode.TooManyRequests, fifth.StatusCode);
        Assert.Equal("too_many_attempts", await ApiAssert.ErrorCodeAsync(fifth));
        Assert.Equal(HttpStatusCode.TooManyRequests, correct.StatusCode);
        Assert.False((await client.GetFromJsonAsync<JsonElement>("/v1/info")).GetProperty("paired").GetBoolean());

        // A new code unlocks.
        Assert.Equal(HttpStatusCode.OK, (await PairWith(client, Paired.IssueCode(factory))).StatusCode);
    }

    // AC-7

    public static TheoryData<string?> BadCredentials => new()
    {
        null,
        "Bearer",
        "Basic dXNlcjpwYXNz",
        "Bearer not-a-token",
        "Bearer " + new string('A', 43),
    };

    [Theory]
    [MemberData(nameof(BadCredentials))]
    public async Task A_missing_malformed_or_wrong_token_is_401_with_a_challenge_and_the_value_is_not_echoed_or_logged(string? header)
    {
        await using var factory = NewFactory();
        await Paired.PairAsync(factory);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/no/such/route");

        if (header is not null)
        {
            request.Headers.TryAddWithoutValidation("Authorization", header);
        }

        var response = await factory.CreateClient().SendAsync(request);
        var body = await response.Content.ReadAsStringAsync();

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal("Bearer", response.Headers.WwwAuthenticate.Single().Scheme);
        Assert.Equal("unauthorized", await ApiAssert.ErrorCodeAsync(response));

        if (header?.Contains(' ') == true)
        {
            var presented = header[(header.IndexOf(' ') + 1)..];
            Assert.DoesNotContain(presented, body);
            Assert.DoesNotContain(factory.Logs.Entries, entry => entry.AllText.Contains(presented));
        }
    }

    [Fact]
    public async Task A_revoked_token_is_401_and_the_value_is_not_echoed()
    {
        await using var factory = NewFactory();
        var old = await Paired.PairAsync(factory);
        await Paired.PairAsync(factory);   // pairing again revokes the first token

        var response = await factory.CreateClient().SendAsync(Authorized("/no/such/route", old.Token));
        var body = await response.Content.ReadAsStringAsync();

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.DoesNotContain(old.Token, body);
        Assert.DoesNotContain(factory.Logs.Entries, entry => entry.AllText.Contains(old.Token));
    }

    [Fact]
    public async Task The_scheme_name_is_case_insensitive()
    {
        await using var factory = NewFactory();
        var session = await Paired.PairAsync(factory);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/no/such/route");
        request.Headers.TryAddWithoutValidation("Authorization", "bearer " + session.Token);

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.NotFound, response.StatusCode);
    }

    // AC-8

    [Fact]
    public async Task The_token_survives_a_restart_and_no_file_in_the_data_directory_holds_the_token_or_the_code()
    {
        using var directory = new TempDirectory(create: false);
        string token;
        string code;

        await using (var first = NewFactory().UseDataDirectory(directory.FullPath))
        {
            var session = await Paired.PairAsync(first);
            token = session.Token;
            code = session.Code;

            AssertNoFileHolds(directory.FullPath, token, code);   // while the host is up
        }

        AssertNoFileHolds(directory.FullPath, token, code);       // and after it has stopped

        await using var second = NewFactory().UseDataDirectory(directory.FullPath);
        var client = second.CreateClient();
        var after = await client.SendAsync(Authorized("/no/such/route", token));

        Assert.Equal(HttpStatusCode.NotFound, after.StatusCode);   // authenticated, then no such route
        Assert.True((await client.GetFromJsonAsync<JsonElement>("/v1/info")).GetProperty("paired").GetBoolean());
    }

    [Fact]
    public void The_file_scan_really_finds_a_secret_in_a_file_in_either_encoding()
    {
        // The control for the test above: a scanner that cannot find anything would pass it vacuously.
        using var directory = new TempDirectory();
        File.WriteAllBytes(Path.Combine(directory.FullPath, "ascii.bin"), [0, 1, .. Encoding.ASCII.GetBytes("secret-value-1"), 2]);
        File.WriteAllBytes(Path.Combine(directory.FullPath, "utf16.bin"), [.. Encoding.Unicode.GetBytes("secret-value-2")]);

        Assert.True(AnyFileHolds(directory.FullPath, "secret-value-1"));
        Assert.True(AnyFileHolds(directory.FullPath, "secret-value-2"));
        Assert.False(AnyFileHolds(directory.FullPath, "secret-value-3"));
    }

    // AC-9

    [Fact]
    public async Task Pairing_again_revokes_the_previous_token()
    {
        await using var factory = NewFactory();
        var first = await Paired.PairAsync(factory);
        var second = await Paired.PairAsync(factory);

        var oldToken = await factory.CreateClient().SendAsync(Authorized("/no/such/route", first.Token));
        var newToken = await factory.CreateClient().SendAsync(Authorized("/no/such/route", second.Token));

        Assert.NotEqual(first.Token, second.Token);
        Assert.Equal(HttpStatusCode.Unauthorized, oldToken.StatusCode);
        Assert.Equal(HttpStatusCode.NotFound, newToken.StatusCode);
    }

    [Theory]
    [InlineData("{}")]
    [InlineData("""{"code":null}""")]
    [InlineData("""{"client_name":"Till 1"}""")]
    [InlineData("[]")]
    [InlineData("null")]
    public async Task Pairing_without_a_code_never_succeeds_even_when_unpaired(string body)
    {
        await using var factory = NewFactory();
        using var content = new StringContent(body, Encoding.UTF8, "application/json");

        var response = await factory.CreateClient().PostAsync("/v1/pair", content);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.False((await factory.CreateClient().GetFromJsonAsync<JsonElement>("/v1/info")).GetProperty("paired").GetBoolean());
    }

    [Fact]
    public async Task No_request_at_all_to_pair_is_422_not_a_pairing()
    {
        await using var factory = NewFactory();

        var response = await factory.CreateClient().PostAsync("/v1/pair", content: null);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
    }

    [Fact]
    public async Task A_field_the_route_does_not_define_is_rejected_with_its_path()
    {
        await using var factory = NewFactory();
        var code = Paired.IssueCode(factory);

        var response = await factory.CreateClient().PostAsJsonAsync("/v1/pair", new { code, clientName = "x" });

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.Contains(("clientName", "unknown_field"), await ApiAssert.DetailsAsync(response));
    }

    [Fact]
    public async Task An_empty_client_name_is_required_and_an_over_long_one_is_too_long()
    {
        await using var factory = NewFactory();
        var code = Paired.IssueCode(factory);

        var emptyResponse = await factory.CreateClient().PostAsJsonAsync("/v1/pair", new { code, client_name = string.Empty });
        var longResponse = await factory.CreateClient().PostAsJsonAsync("/v1/pair", new { code, client_name = new string('x', 101) });

        Assert.Contains(("client_name", "required"), await ApiAssert.DetailsAsync(emptyResponse));
        Assert.Contains(("client_name", "too_long"), await ApiAssert.DetailsAsync(longResponse));
    }

    [Fact]
    public async Task A_body_not_sent_as_json_is_415_and_does_not_count_as_a_wrong_attempt()
    {
        // A cross-origin "simple" POST (text/plain) skips the CORS preflight. Refusing it before it
        // reaches the pairing logic means a web page cannot burn the five attempts.
        await using var factory = NewFactory();
        var client = factory.CreateClient();
        var code = Paired.IssueCode(factory);
        var wrong = code == "00000000" ? "00000001" : "00000000";

        for (var i = 0; i < 10; i++)
        {
            using var content = new StringContent($$"""{"code":"{{wrong}}"}""", Encoding.UTF8, "text/plain");
            var response = await client.PostAsync("/v1/pair", content);
            Assert.Equal(HttpStatusCode.UnsupportedMediaType, response.StatusCode);
        }

        Assert.Equal(HttpStatusCode.OK, (await PairWith(client, code)).StatusCode);
    }

    [Fact]
    public async Task The_pairing_code_issuer_is_not_something_the_web_host_can_resolve()
    {
        await using var factory = NewFactory();
        _ = factory.CreateClient();
        var services = factory.Services;

        Assert.Null(services.GetService<PairingCodeIssuer>());
        Assert.False(services.GetRequiredService<IServiceProviderIsService>().IsService(typeof(PairingCodeIssuer)));
    }

    // AC-12

    [Fact]
    public async Task A_cors_preflight_with_authorization_from_a_listed_origin_succeeds_without_a_token()
    {
        await using var factory = NewFactory(null, Till);
        using var request = new HttpRequestMessage(HttpMethod.Options, "/v1/pair");
        request.Headers.Add("Origin", Till);
        request.Headers.Add("Access-Control-Request-Method", "POST");
        request.Headers.Add("Access-Control-Request-Headers", "authorization,content-type");

        var response = await factory.CreateClient().SendAsync(request);

        Assert.True(response.IsSuccessStatusCode, $"preflight answered {(int)response.StatusCode}");
        Assert.Equal(Till, response.Headers.GetValues("Access-Control-Allow-Origin").Single());
        Assert.Contains("authorization", string.Join(",", response.Headers.GetValues("Access-Control-Allow-Headers")), StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public async Task A_preflight_to_a_protected_path_from_a_listed_origin_also_needs_no_token()
    {
        await using var factory = NewFactory(null, Till);
        using var request = new HttpRequestMessage(HttpMethod.Options, "/v1/printers");
        request.Headers.Add("Origin", Till);
        request.Headers.Add("Access-Control-Request-Method", "GET");
        request.Headers.Add("Access-Control-Request-Headers", "authorization");

        var response = await factory.CreateClient().SendAsync(request);

        Assert.True(response.IsSuccessStatusCode, $"preflight answered {(int)response.StatusCode}");
    }

    [Fact]
    public async Task An_origin_that_is_not_listed_gets_a_401_with_no_cors_headers()
    {
        await using var factory = NewFactory(null, Till);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/no/such/route");
        request.Headers.Add("Origin", "https://evil.example.test");

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.False(response.Headers.Contains("Access-Control-Allow-Origin"));
    }

    [Fact]
    public async Task A_listed_origin_can_read_a_401_because_the_cors_headers_are_on_it()
    {
        await using var factory = NewFactory(null, Till);
        using var request = new HttpRequestMessage(HttpMethod.Get, "/no/such/route");
        request.Headers.Add("Origin", Till);

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        Assert.Equal(Till, response.Headers.GetValues("Access-Control-Allow-Origin").Single());
    }

    [Fact]
    public async Task A_non_loopback_caller_is_refused_even_with_a_valid_token()
    {
        await using var factory = NewFactory();
        var session = await Paired.PairAsync(factory);
        factory.RemoteAddress = IPAddress.Parse("192.168.1.20");

        var response = await session.Client.GetAsync("/no/such/route");

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
        Assert.Equal("forbidden", await ApiAssert.ErrorCodeAsync(response));
    }

    [Fact]
    public async Task A_foreign_host_header_is_refused_even_with_a_valid_token()
    {
        await using var factory = NewFactory();
        var session = await Paired.PairAsync(factory);
        using var request = Authorized("/no/such/route", session.Token);
        request.Headers.Host = "rebind.evil.example";

        var response = await factory.CreateClient().SendAsync(request);

        Assert.Equal(HttpStatusCode.Forbidden, response.StatusCode);
    }

    private static void AssertNoFileHolds(string directory, string token, string code)
    {
        foreach (var secret in new[] { token, code, code.Insert(4, "-") })
        {
            Assert.False(AnyFileHolds(directory, secret), $"a file in the data directory holds a {secret.Length}-character secret");
        }
    }

    private static bool AnyFileHolds(string directory, string secret)
    {
        var ascii = Encoding.ASCII.GetBytes(secret);
        var utf16 = Encoding.Unicode.GetBytes(secret);

        // agent.lock is held open exclusively by the running host and is always empty: it holds no data to scan.
        foreach (var file in Directory.EnumerateFiles(directory, "*", SearchOption.AllDirectories)
                     .Where(path => Path.GetFileName(path) != "agent.lock"))
        {
            // Share everything: the SQLite files may be open in the host being scanned.
            using var stream = new FileStream(file, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
            using var buffer = new MemoryStream();
            stream.CopyTo(buffer);
            var bytes = buffer.ToArray();

            if (bytes.AsSpan().IndexOf(ascii) >= 0 || bytes.AsSpan().IndexOf(utf16) >= 0)
            {
                return true;
            }
        }

        return false;
    }
}
