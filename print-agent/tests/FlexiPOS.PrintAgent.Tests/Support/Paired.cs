using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text.Json;
using FlexiPOS.PrintAgent.Pairing;
using FlexiPOS.PrintAgent.Storage;

namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>An authenticated client plus the credentials it was made from.</summary>
internal sealed record PairedSession(HttpClient Client, string Token, string Code);

internal static class Paired
{
    /// <summary>
    /// Issues a code (on the factory's clock) with a <see cref="PairingCodeIssuer"/> built over the factory's own data directory
    /// (exactly what the local command does), pairs over HTTP, and returns a client that sends the token.
    /// The issuer is built here because the web host cannot resolve one.
    /// </summary>
    public static async Task<PairedSession> PairAsync(AgentFactory factory, string clientName = "tests")
    {
        var client = factory.CreateClient();   // builds the host, which creates the database
        var code = IssueCode(factory);

        var response = await client.PostAsJsonAsync("/v1/pair", new { code, client_name = clientName });
        response.EnsureSuccessStatusCode();
        var body = await response.Content.ReadFromJsonAsync<JsonElement>();
        var token = body.GetProperty("token").GetString()!;

        client.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);

        return new PairedSession(client, token, code);
    }

    /// <summary>Issues a fresh code the way the local command does and returns its eight digits.</summary>
    public static string IssueCode(AgentFactory factory)
    {
        _ = factory.Services;   // starts the host if it is not running: that is what creates the database

        var database = new AgentDatabase(factory.DataDirectory);
        var issuer = new PairingCodeIssuer(new PairingStore(database), factory.Time, new PrintAgentOptions());

        return issuer.Issue().Digits;
    }
}
