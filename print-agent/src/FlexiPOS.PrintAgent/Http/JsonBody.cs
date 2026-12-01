using System.Text.Json;
using Microsoft.Net.Http.Headers;

namespace FlexiPOS.PrintAgent.Http;

/// <summary>The outcome of reading a request body: a parsed document, or the error to return.</summary>
internal readonly record struct JsonBodyResult(JsonDocument? Document, IResult? Failure)
{
    public bool Succeeded => Document is not null;
}

/// <summary>
/// Reads a request body as JSON under the rules of contract section 1: 415 unless it is
/// <c>application/json</c>, 413 beyond the size limit (checked from Content-Length first, and again
/// while reading, because a chunked body has no length), 422 at path <c>$</c> when it does not parse.
/// The limit is also set on Kestrel; this reader enforces it too because the in-memory test server does not.
/// </summary>
internal static class JsonBody
{
    public const int MaxDepth = 32;

    public static async Task<JsonBodyResult> ReadAsync(HttpRequest request, int maxBytes, CancellationToken ct = default)
    {
        var declared = request.ContentLength;
        var hasBody = declared is > 0 || request.Headers.ContainsKey(HeaderNames.TransferEncoding);

        if (hasBody && !IsJson(request.ContentType))
        {
            return Fail(ApiError.UnsupportedMediaType);
        }

        if (declared > maxBytes)
        {
            return Fail(ApiError.PayloadTooLarge);
        }

        byte[] bytes;

        try
        {
            bytes = hasBody ? await ReadBoundedAsync(request.Body, maxBytes, ct) : [];
        }
        catch (BodyTooLargeException)
        {
            return Fail(ApiError.PayloadTooLarge);
        }
        catch (BadHttpRequestException exception) when (exception.StatusCode == StatusCodes.Status413PayloadTooLarge)
        {
            return Fail(ApiError.PayloadTooLarge);
        }

        if (bytes.Length == 0)
        {
            return new JsonBodyResult(null, ApiError.Validation(ValidationError.Required("$")));
        }

        try
        {
            var document = JsonDocument.Parse(bytes, new JsonDocumentOptions { MaxDepth = MaxDepth });

            return new JsonBodyResult(document, null);
        }
        catch (JsonException)
        {
            // The parser's message can quote the offending input; the response says only that it did not parse.
            return new JsonBodyResult(null, ApiError.Validation(ValidationError.Invalid("$", "The body is not valid JSON.")));
        }
    }

    public static bool IsJson(string? contentType) =>
        MediaTypeHeaderValue.TryParse(contentType, out var parsed)
        && string.Equals(parsed.MediaType.Value, "application/json", StringComparison.OrdinalIgnoreCase);

    private static JsonBodyResult Fail(string code) => new(null, ApiError.Result(code));

    private static async Task<byte[]> ReadBoundedAsync(Stream body, int maxBytes, CancellationToken ct)
    {
        using var buffer = new MemoryStream();
        var chunk = new byte[16 * 1024];
        int read;

        while ((read = await body.ReadAsync(chunk, ct)) > 0)
        {
            if (buffer.Length + read > maxBytes)
            {
                throw new BodyTooLargeException();
            }

            buffer.Write(chunk, 0, read);
        }

        return buffer.ToArray();
    }

    private sealed class BodyTooLargeException : Exception;
}
