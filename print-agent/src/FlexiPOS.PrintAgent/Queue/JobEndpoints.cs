using FlexiPOS.PrintAgent.Http;

namespace FlexiPOS.PrintAgent.Queue;

/// <summary>The wire shape of a job (contract section 5). Never carries the document or the raw bytes (D-16).</summary>
internal sealed record JobView(
    string JobId,
    string PrinterId,
    string DocumentType,
    int Copies,
    string Status,
    int Attempts,
    string? LastError,
    string? NextAttemptAt,
    string CreatedAt,
    string? PrintedAt,
    IReadOnlyList<JobAttemptView> History)
{
    public static JobView From(Job job, IReadOnlyList<JobAttempt> history) => new(
        job.Id,
        job.PrinterId,
        job.DocumentType,
        job.Copies,
        job.Status,
        job.Attempts,
        job.LastError,
        AgentJson.FormatTimestamp(job.NextAttemptAt),
        AgentJson.FormatTimestamp(job.CreatedAt),
        AgentJson.FormatTimestamp(job.PrintedAt),
        [.. history.Select(attempt => new JobAttemptView(attempt.N, AgentJson.FormatTimestamp(attempt.At), attempt.Outcome, attempt.Error))]);
}

internal sealed record JobAttemptView(int Attempt, string At, string Outcome, string? Error);

/// <summary>The job routes (contract section 4).</summary>
internal static class JobEndpoints
{
    public const int DefaultListLimit = 50;
    public const int MaxListLimit = 200;

    public static void Map(IEndpointRouteBuilder routes)
    {
        routes.MapPost("/v1/jobs", SubmitAsync);
        routes.MapGet("/v1/jobs", List);
        routes.MapGet("/v1/jobs/{jobId}", (string jobId, JobStore store) =>
            store.Get(jobId) is { } job
                ? Results.Ok(JobView.From(job, store.History(job.Seq)))
                : ApiError.Result(ApiError.JobNotFound));

        // Neither takes a body; anything sent with them is ignored.
        routes.MapPost("/v1/jobs/{jobId}/retry", (string jobId, JobStore store, IJobNotifier scheduler) =>
            Control(store.Retry(jobId), store, scheduler));
        routes.MapPost("/v1/jobs/{jobId}/cancel", (string jobId, JobStore store, IJobNotifier scheduler) =>
            Control(store.Cancel(jobId), store, scheduler));
    }

    private static IResult Control((JobStore.ControlOutcome Outcome, Job? Job) result, JobStore store, IJobNotifier scheduler)
    {
        switch (result.Outcome)
        {
            case JobStore.ControlOutcome.NotFound:
                return ApiError.Result(ApiError.JobNotFound);
            case JobStore.ControlOutcome.InvalidState:
                return ApiError.Result(ApiError.InvalidState);
        }

        // A retried job needs its lane awake; a cancelled head may have been the one the lane was waiting on.
        scheduler.Notify(result.Job!.PrinterId);

        return Results.Ok(JobView.From(result.Job, store.History(result.Job.Seq)));
    }

    /// <summary>
    /// Order: body (415, 413, 422) -> an existing id (200 for the same job, 409 for a different one) -> the printer
    /// (404) -> room (503) -> store -> 202. The answer never waits for the printer.
    /// </summary>
    private static async Task<IResult> SubmitAsync(
        HttpRequest request, JobStore store, IJobNotifier scheduler, PrintAgentOptions options, CancellationToken ct)
    {
        var body = await JsonBody.ReadAsync(request, options.EffectiveMaxRequestBodyBytes, ct);

        if (body.Failure is not null)
        {
            return body.Failure;
        }

        using var document = body.Document!;
        var errors = new List<ValidationError>();
        var submission = JobSubmission.Parse(document.RootElement, errors);

        if (errors.Count > 0 || submission is null)
        {
            return ApiError.Validation(errors);
        }

        var (outcome, job) = store.Insert(submission);

        switch (outcome)
        {
            case InsertOutcome.Conflict:
                return ApiError.Result(ApiError.JobIdConflict);
            case InsertOutcome.PrinterMissing:
                return ApiError.Result(ApiError.PrinterNotFound);
            case InsertOutcome.QueueFull:
                return ApiError.Result(ApiError.QueueFull);
        }

        var view = JobView.From(job!, store.History(job!.Seq));

        if (outcome == InsertOutcome.Created)
        {
            scheduler.Notify(job.PrinterId);
        }

        return outcome == InsertOutcome.Created
            ? Results.Json(view, AgentJson.Options, statusCode: StatusCodes.Status202Accepted)
            : Results.Ok(view);
    }

    private static IResult List(HttpRequest request, JobStore store)
    {
        var errors = new List<ValidationError>();
        var status = Single(request, "status", errors);
        var printerId = Single(request, "printer_id", errors);
        var limitText = Single(request, "limit", errors);
        var limit = DefaultListLimit;

        if (status is not null && !JobStatus.All.Contains(status))
        {
            errors.Add(ValidationError.Invalid("status", $"Must be one of {string.Join(", ", JobStatus.All)}."));
        }

        if (printerId is not null && !Identifiers.IsValid(printerId))
        {
            errors.Add(ValidationError.Invalid("printer_id", "Must be 1 to 64 characters from A-Z, a-z, 0-9, _ and -."));
        }

        if (limitText is not null)
        {
            if (!int.TryParse(limitText, System.Globalization.NumberStyles.None, System.Globalization.CultureInfo.InvariantCulture, out limit))
            {
                errors.Add(ValidationError.Invalid("limit", "Must be a whole number."));
            }
            else if (limit is < 1 or > MaxListLimit)
            {
                errors.Add(ValidationError.OutOfRange("limit", $"Must be between 1 and {MaxListLimit}."));
            }
        }

        if (errors.Count > 0)
        {
            return ApiError.Validation(errors);
        }

        return Results.Ok(new
        {
            jobs = store.List(status, printerId, limit).Select(entry => JobView.From(entry.Job, entry.History)),
        });
    }

    /// <summary>The one value of a query parameter, or null if absent; several values are an error.</summary>
    private static string? Single(HttpRequest request, string name, List<ValidationError> errors)
    {
        var values = request.Query[name];

        if (values.Count > 1)
        {
            errors.Add(ValidationError.Invalid(name, "Give this parameter once."));

            return null;
        }

        return values.Count == 1 ? values[0] : null;
    }
}
