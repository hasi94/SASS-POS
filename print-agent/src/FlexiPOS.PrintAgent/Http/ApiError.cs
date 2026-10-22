using System.Text.Json;
using System.Text.Json.Serialization;

namespace FlexiPOS.PrintAgent.Http;

/// <summary>
/// The error envelope of contract section 3 and the table of top-level error codes. Every error the
/// agent produces goes through here, guards included, so there is exactly one body shape.
/// </summary>
internal static class ApiError
{
    public const string BadRequest = "bad_request";
    public const string Unauthorized = "unauthorized";
    public const string InvalidCode = "invalid_code";
    public const string CodeExpired = "code_expired";
    public const string Forbidden = "forbidden";
    public const string NotFound = "not_found";
    public const string PrinterNotFound = "printer_not_found";
    public const string JobNotFound = "job_not_found";
    public const string MethodNotAllowed = "method_not_allowed";
    public const string PrinterHasPendingJobs = "printer_has_pending_jobs";
    public const string JobIdConflict = "job_id_conflict";
    public const string InvalidState = "invalid_state";
    public const string PayloadTooLarge = "payload_too_large";
    public const string UnsupportedMediaType = "unsupported_media_type";
    public const string ValidationFailed = "validation_failed";
    public const string TooManyAttempts = "too_many_attempts";
    public const string InternalError = "internal_error";
    public const string QueueFull = "queue_full";

    /// <summary>Code, HTTP status and the fixed message. Messages never repeat a submitted value.</summary>
    private static readonly IReadOnlyDictionary<string, (int Status, string Message)> Table =
        new Dictionary<string, (int, string)>
        {
            [BadRequest] = (StatusCodes.Status400BadRequest, "The request is malformed."),
            [Unauthorized] = (StatusCodes.Status401Unauthorized, "A valid bearer token is required."),
            [InvalidCode] = (StatusCodes.Status401Unauthorized, "The pairing code is not valid."),
            [CodeExpired] = (StatusCodes.Status401Unauthorized, "The pairing code has expired."),
            [Forbidden] = (StatusCodes.Status403Forbidden, "The request is not allowed."),
            [NotFound] = (StatusCodes.Status404NotFound, "No such route."),
            [PrinterNotFound] = (StatusCodes.Status404NotFound, "No printer with that id."),
            [JobNotFound] = (StatusCodes.Status404NotFound, "No job with that id."),
            [MethodNotAllowed] = (StatusCodes.Status405MethodNotAllowed, "The method is not allowed for this route."),
            [PrinterHasPendingJobs] = (StatusCodes.Status409Conflict, "The printer still has queued or sent jobs."),
            [JobIdConflict] = (StatusCodes.Status409Conflict, "The job id was already used with different content."),
            [InvalidState] = (StatusCodes.Status409Conflict, "The job is not in a state that allows this."),
            [PayloadTooLarge] = (StatusCodes.Status413PayloadTooLarge, "The request body is too large."),
            [UnsupportedMediaType] = (StatusCodes.Status415UnsupportedMediaType, "A request body must be sent as application/json."),
            [ValidationFailed] = (StatusCodes.Status422UnprocessableEntity, "The request is invalid."),
            [TooManyAttempts] = (StatusCodes.Status429TooManyRequests, "Too many wrong pairing codes. Generate a new code."),
            [InternalError] = (StatusCodes.Status500InternalServerError, "The agent could not handle the request."),
            [QueueFull] = (StatusCodes.Status503ServiceUnavailable, "The printer's queue is full."),
        };

    /// <summary>Every top-level code, for the contract test.</summary>
    public static IReadOnlyCollection<string> Codes => Table.Keys.ToArray();

    public static int StatusOf(string code) => Table[code].Status;

    /// <summary>
    /// The code to use for a bare status the framework produced without a body (404 from routing,
    /// 405 from a method mismatch, ...). Null when the agent has no code for it.
    /// </summary>
    public static string? CodeForStatus(int status) => status switch
    {
        StatusCodes.Status400BadRequest => BadRequest,
        StatusCodes.Status401Unauthorized => Unauthorized,
        StatusCodes.Status403Forbidden => Forbidden,
        StatusCodes.Status404NotFound => NotFound,
        StatusCodes.Status405MethodNotAllowed => MethodNotAllowed,
        StatusCodes.Status413PayloadTooLarge => PayloadTooLarge,
        StatusCodes.Status415UnsupportedMediaType => UnsupportedMediaType,
        StatusCodes.Status500InternalServerError => InternalError,
        _ => null,
    };

    public static IResult Result(string code, IReadOnlyList<ValidationError>? details = null) =>
        new ErrorResult(code, details);

    public static IResult Validation(IReadOnlyList<ValidationError> details) => Result(ValidationFailed, details);

    public static IResult Validation(ValidationError detail) => Result(ValidationFailed, [detail]);

    public static async Task WriteAsync(HttpResponse response, string code, IReadOnlyList<ValidationError>? details = null)
    {
        var (status, message) = Table[code];
        var envelope = new ErrorEnvelope(new ErrorBody(code, message, details is { Count: > 0 } ? details : null));

        response.StatusCode = status;
        response.ContentType = "application/json; charset=utf-8";
        await response.Body.WriteAsync(JsonSerializer.SerializeToUtf8Bytes(envelope, AgentJson.Options));
    }

    internal sealed record ErrorEnvelope(ErrorBody Error);

    internal sealed record ErrorBody(
        string Code,
        string Message,
        [property: JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] IReadOnlyList<ValidationError>? Details);

    private sealed class ErrorResult(string code, IReadOnlyList<ValidationError>? details) : IResult
    {
        public Task ExecuteAsync(HttpContext httpContext) => WriteAsync(httpContext.Response, code, details);
    }
}
