using System.Reflection;
using System.Runtime.InteropServices;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Storage;

namespace FlexiPOS.PrintAgent.Printers;

/// <summary>
/// <c>GET /v1/status</c>: the object the client relays as the <c>agent_heartbeats</c> row (database.md 6.17).
/// <c>queue_depth</c> counts jobs queued or sent; <c>last_error</c> is the error of the most recent failed attempt
/// still on record.
/// </summary>
internal static class StatusEndpoint
{
    public static void Map(IEndpointRouteBuilder routes)
    {
        routes.MapGet("/v1/status", (PrinterStore printers, AgentDatabase database) =>
        {
            using var connection = database.Open();
            var queueDepth = connection.Scalar("SELECT COUNT(*) FROM jobs WHERE status IN ('queued', 'sent');");
            using var command = connection.Command(
                "SELECT error FROM job_attempts WHERE outcome = 'failed' AND error IS NOT NULL ORDER BY at DESC, rowid DESC LIMIT 1;");
            var lastError = command.ExecuteScalar() as string;

            return Results.Ok(new
            {
                agent_version = Assembly.GetExecutingAssembly().GetName().Version?.ToString(3),
                os = RuntimeInformation.OSDescription,
                queue_depth = queueDepth,
                last_error = lastError,
                printers = printers.List().Select(printer => new
                {
                    printer.Id,
                    printer.Status,
                    LastSeenAt = AgentJson.FormatTimestamp(printer.LastSeenAt),
                    printer.LastError,
                }),
            });
        });
    }
}
