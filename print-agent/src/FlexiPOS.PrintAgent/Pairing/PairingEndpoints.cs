using System.Reflection;
using FlexiPOS.PrintAgent.Http;
using Microsoft.Net.Http.Headers;

namespace FlexiPOS.PrintAgent.Pairing;

/// <summary><c>GET /v1/info</c> and <c>POST /v1/pair</c>: the two public routes beside <c>/health</c>.</summary>
internal static class PairingEndpoints
{
    public const int ApiVersion = 1;
    public const int MaxClientNameLength = 100;

    public static void Map(IEndpointRouteBuilder routes)
    {
        routes.MapGet("/v1/info", (PairingService pairing) => Results.Ok(new
        {
            name = "FlexiPOS Print Agent",
            version = Assembly.GetExecutingAssembly().GetName().Version?.ToString(3),
            api_version = ApiVersion,
            paired = pairing.IsPaired(),
        })).AllowWithoutToken();

        routes.MapPost("/v1/pair", PairAsync).AllowWithoutToken();
    }

    private static async Task<IResult> PairAsync(
        HttpContext context, PairingService pairing, PrintAgentOptions options, CancellationToken ct)
    {
        // The response carries a credential; nothing in between may keep a copy.
        context.Response.Headers[HeaderNames.CacheControl] = "no-store";

        var body = await JsonBody.ReadAsync(context.Request, options.EffectiveMaxRequestBodyBytes, ct);

        if (body.Failure is not null)
        {
            return body.Failure;
        }

        using var document = body.Document!;
        var errors = new List<ValidationError>();
        var fields = FieldReader.ForObject(document.RootElement, "$", errors);
        string? digits = null;
        string? clientName = null;

        if (fields is not null)
        {
            var submitted = fields.ReadString("code", required: true, maxLength: 64);
            clientName = fields.ReadString("client_name", required: false, maxLength: MaxClientNameLength);
            fields.RejectUnknown();

            if (submitted is not null)
            {
                digits = Secrets.NormalizeCode(submitted);

                if (digits is null)
                {
                    errors.Add(ValidationError.Invalid("code", "Must be 8 digits, written 12345678 or 1234-5678."));
                }
            }
        }

        if (errors.Count > 0)
        {
            return ApiError.Validation(errors);
        }

        var outcome = await pairing.PairAsync(digits!, clientName, ct);

        return outcome.Succeeded
            ? Results.Ok(new
            {
                token = outcome.Token,
                paired_at = AgentJson.FormatTimestamp(outcome.PairedAt!.Value),
            })
            : ApiError.Result(outcome.ErrorCode!);
    }
}
