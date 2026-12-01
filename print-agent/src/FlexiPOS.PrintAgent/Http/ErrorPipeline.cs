using Microsoft.AspNetCore.Diagnostics;

namespace FlexiPOS.PrintAgent.Http;

/// <summary>
/// The two outermost middlewares: an unhandled exception becomes 500 <c>internal_error</c> with fixed
/// text (never the exception's type, message, stack or path), and a bare 400/404/405 that the
/// framework produced with no body gets the error envelope.
/// </summary>
internal static class ErrorPipeline
{
    public static IApplicationBuilder UseAgentErrorEnvelope(this IApplicationBuilder app)
    {
        app.UseExceptionHandler(new ExceptionHandlerOptions
        {
            ExceptionHandler = HandleExceptionAsync,
        });

        app.UseStatusCodePages(context =>
        {
            var code = ApiError.CodeForStatus(context.HttpContext.Response.StatusCode);

            // Every code CodeForStatus returns maps back to the same status, so the framework's choice stands.
            return code is null
                ? Task.CompletedTask
                : ApiError.WriteAsync(context.HttpContext.Response, code);
        });

        return app;
    }

    private static async Task HandleExceptionAsync(HttpContext context)
    {
        var feature = context.Features.Get<IExceptionHandlerFeature>();

        // A request the server itself found unacceptable (malformed framing, body over Kestrel's limit)
        // is the caller's fault, not an agent failure.
        var code = feature?.Error is BadHttpRequestException bad
            ? ApiError.CodeForStatus(bad.StatusCode) ?? ApiError.BadRequest
            : ApiError.InternalError;

        await ApiError.WriteAsync(context.Response, code);
    }
}
