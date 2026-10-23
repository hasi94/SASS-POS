using System.Net;
using System.Reflection;
using System.Text.RegularExpressions;
using FlexiPOS.PrintAgent.Http;
using FlexiPOS.PrintAgent.Tests.Support;
using Microsoft.AspNetCore.Routing;
using Microsoft.Extensions.DependencyInjection;

namespace FlexiPOS.PrintAgent.Tests.Contract;

/// <summary>
/// AC-44: the published contract and the running agent must say the same thing. The test reads the real
/// <c>docs/print-agent-contract.md</c> (found by walking up from the test assembly, and failing, never skipping, if it is
/// not there) and the real route table of the in-memory host. Each comparison has negative controls on that real data,
/// so a parser that finds nothing cannot produce a pass.
/// </summary>
public partial class ContractDocumentTests
{
    private const int ExpectedRoutes = 14;

    private static readonly string Markdown = File.ReadAllText(RepoPaths.Find(Path.Combine("docs", "print-agent-contract.md")));

    internal sealed record RouteRow(string Method, string Path, string Credential)
    {
        public override string ToString() => $"{Method} {Path} [{Credential}]";
    }

    // Parsing

    [GeneratedRegex(@"^\s*\|\s*[-: ]+(\|\s*[-: ]+)+\|\s*$")]
    private static partial Regex SeparatorRow();

    /// <summary>The cell lists of the first Markdown table under the first heading that starts with <paramref name="heading"/>.</summary>
    internal static List<string[]> Table(string markdown, string heading)
    {
        var lines = markdown.Replace("\r\n", "\n").Split('\n');
        var start = Array.FindIndex(lines, line => line.StartsWith(heading, StringComparison.Ordinal));
        Assert.True(start >= 0, $"heading '{heading}' not found in the contract");

        var rows = new List<string[]>();
        var inTable = false;

        for (var i = start + 1; i < lines.Length; i++)
        {
            var line = lines[i];

            if (line.StartsWith('|'))
            {
                inTable = true;

                if (SeparatorRow().IsMatch(line))
                {
                    continue;
                }

                rows.Add(line.Trim().Trim('|').Split('|').Select(cell => cell.Trim()).ToArray());
            }
            else if (inTable)
            {
                break;
            }
            else if (line.StartsWith('#'))
            {
                break;   // reached the next heading without finding a table
            }
        }

        Assert.NotEmpty(rows);

        return rows.Skip(1).ToList();   // drop the header row
    }

    internal static List<RouteRow> DocumentedRoutes(string markdown) =>
        Table(markdown, "## 4. Routes")
            .Select(cells => new RouteRow(cells[0], cells[1].Trim('`'), cells[2]))
            .ToList();

    internal static List<RouteRow> RegisteredRoutes(AgentFactory factory) =>
        factory.Services.GetRequiredService<EndpointDataSource>().Endpoints
            .OfType<RouteEndpoint>()
            .SelectMany(endpoint =>
            {
                var credential = endpoint.Metadata.GetMetadata<PublicEndpoint>() is not null ? "none" : "bearer";
                var methods = endpoint.Metadata.GetMetadata<HttpMethodMetadata>()!.HttpMethods;

                return methods.Select(method => new RouteRow(method, endpoint.RoutePattern.RawText!, credential));
            })
            .ToList();

    /// <summary>Everything that differs, in words that name the route and the side it is missing from.</summary>
    internal static List<string> Diff(IReadOnlyCollection<RouteRow> documented, IReadOnlyCollection<RouteRow> registered)
    {
        var problems = new List<string>();

        foreach (var row in documented.Except(registered))
        {
            problems.Add(registered.Any(r => r.Method == row.Method && r.Path == row.Path)
                ? $"credential differs for {row.Method} {row.Path}: the contract says '{row.Credential}'"
                : $"documented but not registered: {row.Method} {row.Path}");
        }

        foreach (var row in registered.Except(documented))
        {
            if (!documented.Any(r => r.Method == row.Method && r.Path == row.Path))
            {
                problems.Add($"registered but not documented: {row.Method} {row.Path}");
            }
        }

        return problems;
    }

    // The agreement

    [Fact]
    public void The_contract_routes_table_parses_to_exactly_the_fourteen_routes_so_the_comparison_cannot_be_vacuous()
    {
        var documented = DocumentedRoutes(Markdown);

        Assert.Equal(ExpectedRoutes, documented.Count);
        Assert.Equal(ExpectedRoutes, documented.Distinct().Count());
        Assert.Equal(3, documented.Count(row => row.Credential == "none"));
        Assert.Equal(11, documented.Count(row => row.Credential == "bearer"));
        Assert.All(documented, row => Assert.Contains(row.Method, new[] { "GET", "POST", "PUT", "DELETE" }));
        Assert.All(documented, row => Assert.StartsWith("/", row.Path));
    }

    [Fact]
    public async Task The_registered_routes_are_exactly_the_documented_routes_with_the_same_credentials()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);

        var registered = RegisteredRoutes(factory);
        var documented = DocumentedRoutes(Markdown);

        Assert.Equal(ExpectedRoutes, registered.Count);
        Assert.Empty(Diff(documented, registered));
    }

    // Negative controls, on the real data

    [Fact]
    public async Task Control_a_route_missing_from_the_document_is_named()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var registered = RegisteredRoutes(factory);
        var documented = DocumentedRoutes(Markdown);
        var removed = documented.First(row => row.Path == "/v1/jobs/{jobId}/retry");

        var problems = Diff(documented.Where(row => row != removed).ToList(), registered);

        Assert.Equal(["registered but not documented: POST /v1/jobs/{jobId}/retry"], problems);
    }

    [Fact]
    public async Task Control_a_route_missing_from_the_host_is_named()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var registered = RegisteredRoutes(factory);
        var documented = DocumentedRoutes(Markdown);
        var removed = registered.First(row => row is { Method: "DELETE", Path: "/v1/printers/{printerId}" });

        var problems = Diff(documented, registered.Where(row => row != removed).ToList());

        Assert.Equal(["documented but not registered: DELETE /v1/printers/{printerId}"], problems);
    }

    [Fact]
    public async Task Control_a_flipped_credential_cell_is_named_in_either_direction()
    {
        await using var factory = new AgentFactory(IPAddress.Loopback);
        var registered = RegisteredRoutes(factory);
        var documented = DocumentedRoutes(Markdown);
        var status = documented.First(row => row.Path == "/v1/status");
        var info = documented.First(row => row.Path == "/v1/info");

        var asPublic = Diff(documented.Select(row => row == status ? row with { Credential = "none" } : row).ToList(), registered);
        var asProtected = Diff(documented.Select(row => row == info ? row with { Credential = "bearer" } : row).ToList(), registered);

        Assert.Equal(["credential differs for GET /v1/status: the contract says 'none'"], asPublic);
        Assert.Equal(["credential differs for GET /v1/info: the contract says 'bearer'"], asProtected);
    }

    [Fact]
    public void Control_the_parser_sees_a_changed_document()
    {
        var edited = Markdown.Replace("| GET | `/v1/status` | bearer |", "| GET | `/v1/status` | none |", StringComparison.Ordinal);
        var withoutRow = string.Join('\n', Markdown.Replace("\r\n", "\n").Split('\n').Where(line => !line.StartsWith("| POST | `/v1/jobs/{jobId}/cancel`", StringComparison.Ordinal)));

        Assert.NotEqual(Markdown, edited);
        Assert.Equal("none", DocumentedRoutes(edited).Single(row => row.Path == "/v1/status").Credential);
        Assert.Equal(ExpectedRoutes - 1, DocumentedRoutes(withoutRow).Count);
    }

    // The other tables the code must agree with

    [Fact]
    public void The_documented_error_codes_are_exactly_the_codes_the_agent_can_return_with_the_documented_statuses()
    {
        var rows = Table(Markdown, "### Error codes").Select(cells => (Status: int.Parse(cells[0]), Code: cells[1].Trim('`'))).ToList();

        Assert.Equal(18, rows.Count);
        Assert.Equal(ApiError.Codes.Order(), rows.Select(row => row.Code).Order());
        Assert.All(rows, row => Assert.Equal(row.Status, ApiError.StatusOf(row.Code)));
    }

    [Fact]
    public void The_documented_detail_codes_are_exactly_the_ones_the_agent_uses()
    {
        var documented = Table(Markdown, "### Detail codes").Select(cells => cells[0].Trim('`')).Order().ToList();
        var inCode = typeof(DetailCodes).GetFields(BindingFlags.Public | BindingFlags.Static)
            .Select(field => (string)field.GetRawConstantValue()!)
            .Order()
            .ToList();

        Assert.Equal(7, documented.Count);
        Assert.Equal(inCode, documented);
    }

    [Fact]
    public void The_documented_configuration_keys_are_exactly_the_settings_the_agent_reads()
    {
        var keys = Table(Markdown, "## 7. Defaults and limits")
            .Select(cells => Regex.Match(cells[2], @"`PrintAgent:(\w+)`"))
            .Where(match => match.Success)
            .Select(match => match.Groups[1].Value)
            .Order()
            .ToList();
        var properties = typeof(PrintAgentOptions).GetProperties(BindingFlags.Public | BindingFlags.Instance)
            .Where(property => property.SetMethod is { IsPublic: true })
            .Select(property => property.Name)
            .Order()
            .ToList();

        Assert.Equal(15, keys.Count);
        Assert.Equal(properties, keys);
    }
}
