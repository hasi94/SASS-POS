using System.Text.Json;

namespace FlexiPOS.PrintAgent.Tests.Support;

internal static class ApiAssert
{
    /// <summary>Parses the error envelope of a response, failing if the body is not one.</summary>
    public static async Task<JsonElement> ErrorAsync(HttpResponseMessage response)
    {
        Assert.StartsWith("application/json", response.Content.Headers.ContentType?.MediaType);
        var body = await response.Content.ReadAsStringAsync();
        using var document = JsonDocument.Parse(body);
        var root = document.RootElement;

        Assert.Single(root.EnumerateObject());
        return root.GetProperty("error").Clone();
    }

    public static async Task<string> ErrorCodeAsync(HttpResponseMessage response) =>
        (await ErrorAsync(response)).GetProperty("code").GetString()!;

    /// <summary>The (path, code) pairs of a 422, in order.</summary>
    public static async Task<List<(string Path, string Code)>> DetailsAsync(HttpResponseMessage response)
    {
        var error = await ErrorAsync(response);
        Assert.Equal("validation_failed", error.GetProperty("code").GetString());

        return error.GetProperty("details").EnumerateArray()
            .Select(detail => (detail.GetProperty("path").GetString()!, detail.GetProperty("code").GetString()!))
            .ToList();
    }
}
