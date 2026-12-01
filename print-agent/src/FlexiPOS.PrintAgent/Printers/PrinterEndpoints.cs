using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Transports;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>The printer registry routes (contract section 4).</summary>
internal static class PrinterEndpoints
{
    public static void Map(IEndpointRouteBuilder routes)
    {
        // Printers installed in the Windows spooler; empty when there are none and on a host without a spooler.
        routes.MapGet("/v1/discovered-printers", (ISpooler spooler) => Results.Ok(new
        {
            printers = spooler.Enumerate().Select(printer => new
            {
                printer.Name,
                printer.IsDefault,
                printer.DriverName,
            }),
        }));

        routes.MapGet("/v1/printers", (PrinterStore store) =>
            Results.Ok(new { printers = store.List().Select(PrinterView.From) }));

        routes.MapGet("/v1/printers/{printerId}", GetAsync);

        routes.MapPut("/v1/printers/{printerId}", PutAsync);

        routes.MapDelete("/v1/printers/{printerId}", (string printerId, PrinterStore store) =>
            store.Delete(printerId) switch
            {
                DeleteOutcome.Deleted => Results.NoContent(),
                DeleteOutcome.HasPendingJobs => ApiError.Result(ApiError.PrinterHasPendingJobs),
                _ => ApiError.Result(ApiError.PrinterNotFound),
            });
    }

    private static async Task<IResult> GetAsync(
        string printerId, string? refresh, PrinterStore store, PrinterHealthService health, CancellationToken ct)
    {
        if (refresh is not (null or "true" or "false"))
        {
            return ApiError.Validation(ValidationError.Invalid("refresh", "Must be true or false."));
        }

        if (store.Get(printerId) is null)
        {
            return ApiError.Result(ApiError.PrinterNotFound);
        }

        if (refresh == "true")
        {
            // Skipped (and the stored state returned) if a delivery to this printer is in progress.
            await health.ProbeAsync(printerId, ct);
        }

        return store.Get(printerId) is { } printer
            ? Results.Ok(PrinterView.From(printer))
            : ApiError.Result(ApiError.PrinterNotFound);
    }

    private static async Task<IResult> PutAsync(
        string printerId,
        HttpRequest request,
        PrinterStore store,
        PrinterValidator validator,
        PrinterHealthService health,
        PrintAgentOptions options,
        CancellationToken ct)
    {
        var body = await JsonBody.ReadAsync(request, options.EffectiveMaxRequestBodyBytes, ct);

        if (body.Failure is not null)
        {
            return body.Failure;
        }

        using var document = body.Document!;
        var errors = new List<ValidationError>();

        if (!Identifiers.IsValid(printerId))
        {
            errors.Add(ValidationError.Invalid("printerId", "Must be 1 to 64 characters from A-Z, a-z, 0-9, _ and -."));
        }

        var input = validator.Validate(document.RootElement, errors);

        if (errors.Count > 0 || input is null)
        {
            return ApiError.Validation(errors);
        }

        var (printer, created, _) = store.Upsert(printerId, input);
        var view = PrinterView.From(printer);

        // A fresh probe, in the background: the answer to this request is the stored record, not the probe.
        health.RequestProbe(printerId);

        return created ? Results.Created($"/v1/printers/{printerId}", view) : Results.Ok(view);
    }
}

/// <summary>The wire shape of a printer (contract section 5).</summary>
internal sealed record PrinterView(
    string Id,
    string Name,
    string Type,
    string Connection,
    string Address,
    string? Model,
    string Language,
    int PaperWidthMm,
    int CharsPerLine,
    string Status,
    string? LastSeenAt,
    string? LastError,
    string CreatedAt,
    string UpdatedAt)
{
    public static PrinterView From(Printer printer) => new(
        printer.Id,
        printer.Name,
        printer.Type,
        printer.Connection,
        printer.Address,
        printer.Model,
        printer.Language,
        printer.PaperWidthMm,
        printer.CharsPerLine,
        printer.Status,
        AgentJson.FormatTimestamp(printer.LastSeenAt),
        printer.LastError,
        AgentJson.FormatTimestamp(printer.CreatedAt),
        AgentJson.FormatTimestamp(printer.UpdatedAt));
}
