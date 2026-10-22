using System.Net;
using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;
using FlexiPOS.PrintAgent.Tests.Support;

namespace FlexiPOS.PrintAgent.Tests.Http;

public class JsonBodyTests
{
    private const int Limit = 1024;

    private static ByteArrayContent WithContentType(string body, string contentType)
    {
        var content = new ByteArrayContent(Encoding.UTF8.GetBytes(body));
        content.Headers.ContentType = MediaTypeHeaderValue.Parse(contentType);

        return content;
    }

    private static StringContent Json(string body, string mediaType = "application/json") =>
        new(body, Encoding.UTF8, mediaType);

    internal static async Task<JsonElement> ErrorOf(HttpResponseMessage response)
    {
        var body = await response.Content.ReadAsStringAsync();
        using var document = JsonDocument.Parse(body);

        return document.RootElement.GetProperty("error").Clone();
    }

    [Fact]
    public async Task A_json_body_within_the_limit_is_parsed()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", Json("""{"a":1}"""));

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Contains("Object", await response.Content.ReadAsStringAsync());
    }

    [Theory]
    [InlineData("application/json; charset=utf-8")]
    [InlineData("APPLICATION/JSON")]
    public async Task The_media_type_is_matched_without_regard_to_case_or_parameters(string mediaType)
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", WithContentType("{}", mediaType));

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Theory]
    [InlineData("text/plain")]
    [InlineData("application/x-www-form-urlencoded")]
    [InlineData("application/jsonx")]
    [InlineData("application/json-patch+json")]
    [InlineData("multipart/form-data; boundary=x")]
    public async Task A_body_that_is_not_application_json_is_415(string mediaType)
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", WithContentType("{}", mediaType));

        Assert.Equal(HttpStatusCode.UnsupportedMediaType, response.StatusCode);
        Assert.Equal("unsupported_media_type", (await ErrorOf(response)).GetProperty("code").GetString());
    }

    [Fact]
    public async Task A_body_with_no_content_type_at_all_is_415()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);
        using var content = new ByteArrayContent(Encoding.UTF8.GetBytes("{}"));
        content.Headers.ContentType = null;

        var response = await pipeline.Client.PostAsync("/echo", content);

        Assert.Equal(HttpStatusCode.UnsupportedMediaType, response.StatusCode);
    }

    [Fact]
    public async Task No_body_is_a_required_error_at_the_root_not_a_415()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", content: null);
        var error = await ErrorOf(response);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.Equal("validation_failed", error.GetProperty("code").GetString());
        var detail = Assert.Single(error.GetProperty("details").EnumerateArray());
        Assert.Equal("$", detail.GetProperty("path").GetString());
        Assert.Equal("required", detail.GetProperty("code").GetString());
    }

    [Fact]
    public async Task A_body_over_the_limit_declared_by_content_length_is_413()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", Json("\"" + new string('x', Limit) + "\""));

        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, response.StatusCode);
        Assert.Equal("payload_too_large", (await ErrorOf(response)).GetProperty("code").GetString());
    }

    [Fact]
    public async Task A_body_of_exactly_the_limit_is_accepted_and_one_byte_more_is_not()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);
        var exact = "\"" + new string('x', Limit - 2) + "\"";
        Assert.Equal(Limit, Encoding.UTF8.GetByteCount(exact));

        var accepted = await pipeline.Client.PostAsync("/echo", Json(exact));
        var rejected = await pipeline.Client.PostAsync("/echo", Json(exact + " "));

        Assert.Equal(HttpStatusCode.OK, accepted.StatusCode);
        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, rejected.StatusCode);
    }

    [Fact]
    public async Task A_chunked_body_over_the_limit_is_413_even_though_it_declares_no_length()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);
        using var request = new HttpRequestMessage(HttpMethod.Post, "/echo")
        {
            Content = new UnknownLengthContent(Limit * 4),
        };
        request.Headers.TransferEncodingChunked = true;

        var response = await pipeline.Client.SendAsync(request);

        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, response.StatusCode);
    }

    [Fact]
    public async Task A_chunked_body_within_the_limit_is_read()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);
        using var request = new HttpRequestMessage(HttpMethod.Post, "/echo")
        {
            Content = new UnknownLengthContent(8, '1'),
        };
        request.Headers.TransferEncodingChunked = true;

        var response = await pipeline.Client.SendAsync(request);

        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
    }

    [Theory]
    [InlineData("{not json")]
    [InlineData("")]
    [InlineData("{\"a\":1} trailing")]
    [InlineData("{\"a\":1,}")]
    [InlineData("// comment\n{}")]
    public async Task A_body_that_does_not_parse_is_422_at_the_root(string body)
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", Json(body));
        var error = await ErrorOf(response);

        Assert.Equal(HttpStatusCode.UnprocessableEntity, response.StatusCode);
        Assert.Equal("validation_failed", error.GetProperty("code").GetString());
        var detail = Assert.Single(error.GetProperty("details").EnumerateArray());
        Assert.Equal("$", detail.GetProperty("path").GetString());
        Assert.Contains(detail.GetProperty("code").GetString(), new[] { "invalid", "required" });
    }

    [Fact]
    public async Task The_message_for_unparseable_json_does_not_quote_the_input()
    {
        await using var pipeline = await TestPipeline.StartAsync(Limit);

        var response = await pipeline.Client.PostAsync("/echo", Json("{\"marker-9f3a\": oops}"));

        Assert.DoesNotContain("marker-9f3a", await response.Content.ReadAsStringAsync());
        Assert.DoesNotContain("oops", await response.Content.ReadAsStringAsync());
    }

    [Fact]
    public async Task Nesting_deeper_than_the_depth_limit_is_422()
    {
        await using var pipeline = await TestPipeline.StartAsync(10_000);
        var ok = new string('[', 32) + new string(']', 32);
        var tooDeep = new string('[', 33) + new string(']', 33);

        Assert.Equal(HttpStatusCode.OK, (await pipeline.Client.PostAsync("/echo", Json(ok))).StatusCode);
        Assert.Equal(HttpStatusCode.UnprocessableEntity, (await pipeline.Client.PostAsync("/echo", Json(tooDeep))).StatusCode);
    }

    private sealed class UnknownLengthContent : HttpContent
    {
        private readonly int _size;
        private readonly char _fill;

        public UnknownLengthContent(int size, char fill = 'x')
        {
            _size = size;
            _fill = fill;
            Headers.ContentType = new MediaTypeHeaderValue("application/json");
        }

        protected override async Task SerializeToStreamAsync(Stream stream, TransportContext? context)
        {
            // A JSON string literal of _size bytes in total, written in small pieces.
            await stream.WriteAsync("\""u8.ToArray());
            var remaining = _size - 2;

            while (remaining > 0)
            {
                var piece = Math.Min(remaining, 100);
                await stream.WriteAsync(Encoding.ASCII.GetBytes(new string(_fill, piece)));
                remaining -= piece;
            }

            await stream.WriteAsync("\""u8.ToArray());
        }

        protected override bool TryComputeLength(out long length)
        {
            length = 0;
            return false;
        }
    }
}
