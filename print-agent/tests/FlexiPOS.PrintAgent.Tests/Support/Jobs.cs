using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace FlexiPOS.PrintAgent.Tests.Support;

/// <summary>Builders and helpers for job tests.</summary>
internal static class Jobs
{
    public static JsonObject Doc(string text = "Thank you") => new()
    {
        ["format"] = "document",
        ["blocks"] = new JsonArray(
            new JsonObject { ["type"] = "text", ["text"] = text },
            new JsonObject { ["type"] = "cut" }),
    };

    public static JsonObject Raw(params byte[] bytes) => new()
    {
        ["format"] = "raw",
        ["data_base64"] = Convert.ToBase64String(bytes),
    };

    public static JsonObject Body(
        string jobId = "j1",
        string printerId = "p1",
        string documentType = "receipt",
        int? copies = null,
        JsonNode? content = null)
    {
        var body = new JsonObject
        {
            ["job_id"] = jobId,
            ["printer_id"] = printerId,
            ["document_type"] = documentType,
            ["content"] = content ?? Doc(),
        };

        if (copies is { } count)
        {
            body["copies"] = count;
        }

        return body;
    }

    public static Task<HttpResponseMessage> Submit(HttpClient client, JsonNode body) =>
        client.PostAsJsonAsync("/v1/jobs", body);

    public static async Task<HttpResponseMessage> SubmitRaw(HttpClient client, string json, string mediaType = "application/json")
    {
        using var content = new StringContent(json, Encoding.UTF8, mediaType);

        return await client.PostAsync("/v1/jobs", content);
    }

    public static async Task<JsonElement> Json(HttpResponseMessage response)
    {
        using var document = JsonDocument.Parse(await response.Content.ReadAsStringAsync());

        return document.RootElement.Clone();
    }

    public static async Task<JsonElement> GetJob(HttpClient client, string id)
    {
        var response = await client.GetAsync($"/v1/jobs/{id}");
        response.EnsureSuccessStatusCode();

        return await Json(response);
    }
}
